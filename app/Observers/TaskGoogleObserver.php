<?php
namespace App\Observers;

use App\Models\Task;
use App\Services\Google\GoogleCalendarSync;
use Illuminate\Support\Facades\Log;

/**
 * Mendorong perubahan tugas ke Google. Kegagalan Google TIDAK boleh menggagalkan penyimpanan tugas:
 * error dicatat, lalu dipulihkan oleh GoogleCalendarSync::pushPending pada sinkronisasi berikutnya.
 */
class TaskGoogleObserver
{
    public function __construct(private GoogleCalendarSync $sync) {}

    public function created(Task $task): void { $this->run('push', $task, fn () => $this->sync->pushTask($task, true)); }
    public function updated(Task $task): void { $this->run('push', $task, fn () => $this->sync->pushTask($task, true)); }
    public function deleting(Task $task): void { $this->run('delete', $task, fn () => $this->sync->deleteTaskEvent($task)); }

    private function run(string $what, Task $task, callable $job): void
    {
        try { $job(); }
        catch (\Throwable $e) { Log::warning("Google {$what} gagal (tugas tetap tersimpan): " . $e->getMessage(), ['task' => $task->id]); }
    }
}
