<?php

namespace Tests\Feature;

use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskHistoryAndBulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function registerUser(string $email): array
    {
        $res = $this->postJson('/api/auth/register', [
            'full_name' => 'Test User',
            'nim' => 'NIM' . abs(crc32($email)),
            'email' => $email,
            'password' => 'StrongPass123',
        ]);
        $res->assertCreated();
        return [$res->json('data.access_token'), $res->json('data.user.id')];
    }

    private function createTask(string $token, array $overrides = []): array
    {
        $this->app['auth']->forgetGuards();
        $res = $this->withToken($token)->postJson('/api/tasks', array_merge([
            'title' => 'Tugas Uji',
            'description' => 'Deskripsi tugas uji',
            'due_date' => now()->addDays(2)->toISOString(),
            'priority' => 'medium',
            'status' => 'todo',
        ], $overrides));
        $res->assertCreated();
        return $res->json('data');
    }

    public function test_soft_delete_moves_task_to_trash_and_restore_returns_without_duplicate(): void
    {
        [$token, $uid] = $this->registerUser('a@example.com');
        $task = $this->createTask($token, [
            'title' => 'Laporan Basis Data',
            'description' => 'Normalisasi 3NF',
            'priority' => 'high',
            'status' => 'in_progress',
        ]);

        $this->withToken($token)->deleteJson("/api/tasks/{$task['id']}")->assertOk();

        // Tidak muncul di daftar aktif, muncul di trashed
        $this->withToken($token)->getJson('/api/tasks')->assertOk()->assertJsonCount(0, 'data');
        $trashed = $this->withToken($token)->getJson('/api/tasks/trashed')->assertOk();
        $trashed->assertJsonCount(1, 'data');
        $trashed->assertJsonPath('data.0.id', $task['id']);
        $this->assertNotNull($trashed->json('data.0.deleted_at'));

        // Restore mengembalikan tugas dengan data utuh tanpa duplikat
        $restored = $this->withToken($token)->postJson("/api/tasks/{$task['id']}/restore")->assertOk();
        $restored->assertJsonPath('data.id', $task['id']);
        $restored->assertJsonPath('data.title', 'Laporan Basis Data');
        $restored->assertJsonPath('data.description', 'Normalisasi 3NF');
        $restored->assertJsonPath('data.priority', 'high');
        $restored->assertJsonPath('data.status', 'in_progress');

        $this->assertSame(1, Task::withTrashed()->where('user_id', $uid)->count());
        $this->withToken($token)->getJson('/api/tasks')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson('/api/tasks/trashed')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_bulk_delete_and_owner_isolation(): void
    {
        [$tokenA, $uidA] = $this->registerUser('owner@example.com');
        [$tokenB] = $this->registerUser('other@example.com');

        $t1 = $this->createTask($tokenA, ['title' => 'Tugas 1']);
        $t2 = $this->createTask($tokenA, ['title' => 'Tugas 2']);
        $t3 = $this->createTask($tokenA, ['title' => 'Tugas 3']);
        $otherTask = $this->createTask($tokenB, ['title' => 'Tugas Orang Lain']);

        // User A tidak boleh bulk-delete milik User B
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->postJson('/api/tasks/bulk-delete', [
            'ids' => [$t1['id'], $otherTask['id']],
        ])->assertNotFound();

        // Pastikan t1 tidak ikut terhapus saat request ditolak
        $this->assertSame(3, Task::where('user_id', $uidA)->count());

        // User A bulk-delete 2 tugas miliknya
        $bulk = $this->withToken($tokenA)->postJson('/api/tasks/bulk-delete', [
            'ids' => [$t1['id'], $t2['id']],
        ])->assertOk();
        $bulk->assertJsonPath('data.deleted_count', 2);

        $this->withToken($tokenA)->getJson('/api/tasks')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($tokenA)->getJson('/api/tasks/trashed')->assertOk()->assertJsonCount(2, 'data');

        // User B tidak boleh lihat, restore, atau force-delete sampah User A
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenB)->getJson('/api/tasks/trashed')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($tokenB)->postJson("/api/tasks/{$t1['id']}/restore")->assertNotFound();
        $this->withToken($tokenB)->deleteJson("/api/tasks/{$t1['id']}/force")->assertNotFound();

        // User A bisa force delete dari sampah
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)->deleteJson("/api/tasks/{$t1['id']}/force")->assertOk();
        $this->withToken($tokenA)->getJson('/api/tasks/trashed')->assertOk()->assertJsonCount(1, 'data');
        $this->assertNull(Task::withTrashed()->find($t1['id']));
        $this->assertNotNull(Task::find($t3['id']));
    }

    public function test_completed_tasks_remain_in_database_and_appear_in_completed_endpoint(): void
    {
        [$token] = $this->registerUser('done@example.com');
        $todo = $this->createTask($token, ['title' => 'Belum Selesai', 'status' => 'todo']);
        $done = $this->createTask($token, ['title' => 'Sudah Selesai', 'status' => 'completed']);

        $res = $this->withToken($token)->getJson('/api/tasks/completed')->assertOk();
        $res->assertJsonCount(1, 'data');
        $res->assertJsonPath('data.0.id', $done['id']);
        $this->assertNotNull($res->json('data.0.completed_at'));

        // Kembalikan ke To Do tidak mengubah field lainnya
        $this->withToken($token)->putJson("/api/tasks/{$done['id']}", [
            'title' => $done['title'],
            'description' => $done['description'],
            'course_id' => $done['course_id'] ?? null,
            'due_date' => $done['due_date'],
            'priority' => $done['priority'],
            'status' => 'todo',
            'completed_at' => null,
        ])->assertOk();

        $this->withToken($token)->getJson('/api/tasks/completed')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->getJson('/api/tasks')->assertOk()->assertJsonCount(2, 'data');
        $this->assertNotNull(Task::find($todo['id']));
    }
}
