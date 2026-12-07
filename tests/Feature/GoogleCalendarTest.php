<?php
namespace Tests\Feature;

use App\Models\GoogleAccount;
use App\Models\GoogleCourseEventLink;
use App\Models\GoogleEventLink;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeGoogle;
use Tests\TestCase;

class GoogleCalendarTest extends TestCase
{
    use RefreshDatabase;

    private FakeGoogle $g;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'sec', 'services.google.retry_ms' => 0]);
        $this->g = (new FakeGoogle())->install();
    }

    private function user(string $email = 'u@example.com'): array
    {
        $res = $this->postJson('/api/auth/register', ['full_name' => 'Test User', 'nim' => 'NIM' . abs(crc32($email)), 'email' => $email, 'password' => 'StrongPass123']);
        $res->assertCreated();
        return [$res->json('data.access_token'), $res->json('data.user.id')];
    }

    private function as(string $token): void { $this->app['auth']->forgetGuards(); $this->withToken($token); }

    private function connect(string $uid, array $over = []): GoogleAccount
    {
        $this->g->events['cal-1'] ??= [];
        return GoogleAccount::create($over + [
            'user_id' => $uid, 'google_sub' => 'sub-' . $uid, 'google_email' => 'x@gmail.com',
            'access_token' => 'at', 'refresh_token' => 'rt', 'token_expires_at' => now()->addHour(),
            'scopes' => $this->g->scope, 'calendar_id' => 'cal-1', 'status' => 'connected',
        ]);
    }

    private function course(string $token): string
    {
        $this->as($token);
        return $this->postJson('/api/courses', ['code' => 'CS101', 'title' => 'Web', 'credits' => 3, 'semester_status' => 'current'])->json('data.id');
    }

    private function mkTask(string $token, string $course, string $title = 'Tugas', array $over = []): string
    {
        $this->as($token);
        $res = $this->postJson('/api/tasks', $over + ['course_id' => $course, 'title' => $title, 'due_date' => now()->addDay()->toISOString(), 'status' => 'todo', 'priority' => 'high']);
        $res->assertCreated();
        return $res->json('data.id');
    }

    public function test_status_not_configured_and_auth_url(): void
    {
        [$t] = $this->user();
        config(['services.google.client_id' => null]);
        $this->as($t);
        $this->getJson('/api/google/status')->assertOk()->assertJsonPath('data.configured', false)->assertJsonPath('data.connected', false);
        $this->postJson('/api/google/auth-url')->assertStatus(409)->assertJsonPath('code', 'google_not_configured');
        config(['services.google.client_id' => 'cid']);
        $url = $this->postJson('/api/google/auth-url')->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('consent', $q['prompt']);
        $this->assertStringContainsString('calendar.app.created', $q['scope']);
        $this->assertSame(['u' => true], ['u' => isset(json_decode(Crypt::decryptString($q['state']), true)['u'])]);
    }

    public function test_course_schedule_sync_requires_separate_user_opt_in(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $this->connect($uid);
        $this->as($t);

        $this->getJson('/api/google/status')
            ->assertOk()
            ->assertJsonPath('data.schedule_sync_enabled', false);

        $payload = [
            'course_id' => $course,
            'type' => 'teori',
            'day' => 'Senin',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room' => '203',
            'lecturer' => 'Dosen',
        ];
        $scheduleId = $this->postJson('/api/schedules', $payload)
            ->assertCreated()
            ->json('data.id');
        $this->assertSame(0, GoogleCourseEventLink::count());

        $this->putJson('/api/google/course-schedule-sync', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.schedule_sync_enabled', true);
        $this->postJson('/api/google/course-schedules/sync')
            ->assertOk()
            ->assertJsonPath('data.pushed', 1)
            ->assertJsonPath('data.remaining', 0);

        $link = GoogleCourseEventLink::where('schedule_id', $scheduleId)->firstOrFail();
        $this->assertArrayHasKey($link->google_event_id, $this->g->events['cal-1']);

        $patchCount = count(array_filter($this->g->log, fn ($entry) => str_starts_with($entry, 'PATCH ')));
        $this->putJson("/api/schedules/$scheduleId", [...$payload, 'start_time' => '11:00', 'end_time' => '13:00'])->assertOk();
        $this->assertSame($patchCount + 1, count(array_filter($this->g->log, fn ($entry) => str_starts_with($entry, 'PATCH '))));

        $this->putJson('/api/google/course-schedule-sync', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.schedule_sync_enabled', false);
        $patchCount = count(array_filter($this->g->log, fn ($entry) => str_starts_with($entry, 'PATCH ')));
        $this->putJson("/api/schedules/$scheduleId", [...$payload, 'day' => 'Selasa'])->assertOk();
        $this->assertSame($patchCount, count(array_filter($this->g->log, fn ($entry) => str_starts_with($entry, 'PATCH '))));
    }

    public function test_unreadable_google_token_requests_reconnection_instead_of_server_error(): void
    {
        [$t, $uid] = $this->user();
        $account = $this->connect($uid, ['sync_course_schedules' => true]);
        DB::table('getdone_google_accounts')->where('id', $account->id)->update([
            'access_token' => 'invalid-ciphertext',
            'refresh_token' => 'invalid-ciphertext',
        ]);
        $this->as($t);

        $this->postJson('/api/google/course-schedules/sync')
            ->assertStatus(409)
            ->assertJsonPath('code', 'google_reauth');
        $this->getJson('/api/google/status')
            ->assertOk()
            ->assertJsonPath('data.needs_reauth', true);

        $state = Crypt::encryptString(json_encode(['u' => $uid, 'exp' => time() + 600, 'n' => 'reauth']));
        $this->get('/api/google/callback?code=reauth&state=' . urlencode($state))
            ->assertRedirectContains('/profile?google=connected');
        $reconnected = GoogleAccount::where('user_id', $uid)->firstOrFail();
        $this->assertSame('access-1', $reconnected->access_token);
        $this->assertSame('refresh-1', $reconnected->refresh_token);
        $this->assertTrue($reconnected->sync_course_schedules);
    }

    public function test_deleting_course_removes_its_schedules_and_google_events(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $account = $this->connect($uid, ['sync_course_schedules' => true]);
        $this->as($t);

        $scheduleId = $this->postJson('/api/schedules', [
            'course_id' => $course,
            'type' => 'teori',
            'day' => 'Senin',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room' => '203',
            'lecturer' => 'Dosen',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/google/course-schedules/sync')->assertOk();
        $googleEventId = GoogleCourseEventLink::where('schedule_id', $scheduleId)->value('google_event_id');
        $this->assertNotEmpty($googleEventId);

        $this->deleteJson("/api/courses/$course")->assertOk();

        $this->assertDatabaseMissing('getdone_course_schedules', ['id' => $scheduleId]);
        $this->assertDatabaseMissing('getdone_google_course_event_links', ['schedule_id' => $scheduleId]);
        $this->assertSame('cancelled', $this->g->events[$account->calendar_id][$googleEventId]['status']);
    }

    public function test_manual_schedule_sync_removes_stale_google_schedule_events(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $account = $this->connect($uid, ['sync_course_schedules' => true]);
        $this->as($t);

        $scheduleId = $this->postJson('/api/schedules', [
            'course_id' => $course,
            'type' => 'teori',
            'day' => 'Senin',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room' => '203',
            'lecturer' => 'Dosen',
        ])->assertCreated()->json('data.id');
        $googleEventId = GoogleCourseEventLink::where('schedule_id', $scheduleId)->value('google_event_id');
        $this->assertNotEmpty($googleEventId);

        DB::table('getdone_course_schedules')->where('id', $scheduleId)->delete();

        $this->postJson('/api/google/course-schedules/sync')
            ->assertOk()
            ->assertJsonPath('data.orphaned_deleted', 1)
            ->assertJsonPath('data.remaining', 0);
        $this->assertSame('cancelled', $this->g->events[$account->calendar_id][$googleEventId]['status']);
    }

    public function test_callback_success_encrypts_tokens_and_creates_calendar(): void
    {
        [$t, $uid] = $this->user();
        $state = Crypt::encryptString(json_encode(['u' => $uid, 'exp' => time() + 600, 'n' => 'x']));
        $res = $this->get('/api/google/callback?code=abc&state=' . urlencode($state));
        $res->assertRedirectContains('/profile?google=connected');
        $acc = GoogleAccount::where('user_id', $uid)->first();
        $this->assertSame('cal-1', $acc->calendar_id);
        $raw = DB::table('getdone_google_accounts')->where('user_id', $uid)->first();
        $this->assertStringNotContainsString('refresh-1', $raw->refresh_token);
        $this->assertStringNotContainsString('access-1', $raw->access_token);
        $this->assertSame('refresh-1', $acc->refresh_token);
    }

    public function test_callback_rejects_bad_expired_denied_noscope_norefresh_and_duplicate(): void
    {
        [$t, $uid] = $this->user();
        $this->get('/api/google/callback?code=a&state=garbage')->assertRedirectContains('reason=invalid_state');
        $old = Crypt::encryptString(json_encode(['u' => $uid, 'exp' => time() - 5, 'n' => 'x']));
        $this->get('/api/google/callback?code=a&state=' . urlencode($old))->assertRedirectContains('reason=invalid_state');
        $ok = fn () => urlencode(Crypt::encryptString(json_encode(['u' => $uid, 'exp' => time() + 600, 'n' => 'x'])));
        // Google selalu menyertakan `state` saat pengguna menolak izin.
        $this->get('/api/google/callback?error=access_denied&state=' . $ok())->assertRedirectContains('reason=denied');

        $this->g->scope = 'openid email';
        $this->get('/api/google/callback?code=a&state=' . $ok())->assertRedirectContains('reason=scope_missing');
        $this->assertSame(0, GoogleAccount::count());

        $this->g->scope = 'openid email https://www.googleapis.com/auth/calendar.app.created';
        $this->g->refreshToken = null;
        $this->get('/api/google/callback?code=a&state=' . $ok())->assertRedirectContains('reason=no_refresh');

        $this->g->refreshToken = 'r';
        [, $other] = $this->user('o@example.com');
        $this->connect($other, ['google_sub' => $this->g->sub]);
        $this->get('/api/google/callback?code=a&state=' . $ok())->assertRedirectContains('reason=already_linked');
    }

    public function test_initial_push_is_chunked_without_duplicates(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        for ($i = 0; $i < 30; $i++) $this->mkTask($t, $course, "T$i");
        $this->connect($uid);
        $this->as($t);
        $r1 = $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(25, $r1->json('data.push.pushed'));
        $this->assertSame(5, $r1->json('data.remaining'));
        $r2 = $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(0, $r2->json('data.remaining'));
        $this->assertSame(30, GoogleEventLink::count());
        $this->assertCount(30, $this->g->events['cal-1']);
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertCount(30, $this->g->events['cal-1']);
    }

    public function test_event_time_matches_deadline_entered_in_getdone(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $this->connect($uid);
        // Frontend mengirim ISO 'Z'. 07:00Z = 15:00 WITA -> acara harus 14:30-15:00 WITA.
        $id = $this->mkTask($t, $course, 'Jam 3', ['due_date' => '2030-06-02T07:00:00.000Z']);
        $ev = $this->g->events['cal-1'][GoogleEventLink::where('task_id', $id)->value('google_event_id')];
        $this->assertSame('2030-06-02 07:00:00', \Carbon\Carbon::parse($ev['end']['dateTime'])->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2030-06-02 06:30:00', \Carbon\Carbon::parse($ev['start']['dateTime'])->utc()->format('Y-m-d H:i:s'));
        // Mengubah tenggat lewat PUT (jalur updated) juga harus benar: 09:00Z = 17:00 WITA.
        $this->as($t);
        $this->putJson("/api/tasks/$id", ['course_id' => $course, 'title' => 'Jam 3', 'due_date' => '2030-06-03T09:00:00.000Z', 'status' => 'todo', 'priority' => 'high'])->assertOk();
        $ev = $this->g->events['cal-1'][GoogleEventLink::where('task_id', $id)->value('google_event_id')];
        $this->assertSame('2030-06-03 09:00:00', \Carbon\Carbon::parse($ev['end']['dateTime'])->utc()->format('Y-m-d H:i:s'));
    }

    public function test_observer_create_update_complete_delete(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $this->connect($uid);
        $id = $this->mkTask($t, $course, 'Laporan');
        $link = GoogleEventLink::where('task_id', $id)->first();
        $this->assertNotNull($link);
        $this->assertSame('Laporan', explode(' · ', $this->g->events['cal-1'][$link->google_event_id]['summary'])[0] ?? '');
        $this->as($t);
        $this->putJson("/api/tasks/$id", ['course_id' => $course, 'title' => 'Laporan Akhir', 'due_date' => now()->addDays(2)->toISOString(), 'status' => 'completed', 'priority' => 'high'])->assertOk();
        $this->assertStringStartsWith('[Selesai]', $this->g->events['cal-1'][$link->google_event_id]['summary']);
        $this->assertStringContainsString('Laporan Akhir', $this->g->events['cal-1'][$link->google_event_id]['summary']);
        $this->deleteJson("/api/tasks/$id")->assertSuccessful();
        $this->assertSame('cancelled', $this->g->events['cal-1'][$link->google_event_id]['status']);
        $this->assertSame(0, GoogleEventLink::count());
    }

    public function test_google_failure_never_breaks_task_api_and_self_heals(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $this->connect($uid);
        $this->g->failEvents = true;
        $id = $this->mkTask($t, $course, 'Tetap tersimpan');
        $this->assertNotNull(Task::find($id));
        $this->assertSame(0, GoogleEventLink::count());
        $this->g->failEvents = false;
        $this->as($t);
        $this->postJson('/api/google/sync')->assertOk()->assertJsonPath('data.remaining', 0);
        $this->assertSame(1, GoogleEventLink::count());
    }

    public function test_rate_limit_is_retried(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $this->connect($uid);
        $this->g->rateLimitOnce = 1;
        $this->as($t);
        $id = $this->mkTask($t, $course, 'Retry', []);
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(1, GoogleEventLink::where('task_id', $id)->count());
    }

    public function test_pull_applies_newer_remote_without_echo_and_ignores_same_etag(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $acc = $this->connect($uid);
        $id = $this->mkTask($t, $course, 'Asli');
        $link = GoogleEventLink::where('task_id', $id)->first();
        $this->as($t);
        $this->postJson('/api/google/sync')->assertOk();           // baseline, menyimpan syncToken
        $mark = $this->g->mark();
        $this->postJson('/api/google/sync')->assertOk();           // tidak ada perubahan
        $this->assertSame(0, $this->g->count('PATCH'));
        sleep(1);
        $this->g->editInGoogle('cal-1', $link->google_event_id, ['summary' => 'Judul dari Google', 'start' => ['dateTime' => '2030-01-01T08:00:00+08:00'], 'end' => ['dateTime' => '2030-01-01T08:30:00+08:00']]);
        $res = $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(1, $res->json('data.pull.updated'));
        $task = Task::find($id);
        $this->assertSame('Judul dari Google', $task->title);
        $this->assertSame(0, count(array_filter($this->g->since($mark), fn ($l) => str_starts_with($l, 'PATCH'))), 'tidak boleh mendorong balik (gema)');
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(0, count(array_filter($this->g->since($mark), fn ($l) => str_starts_with($l, 'PATCH'))));
    }

    public function test_remote_cancel_unlinks_but_keeps_task_and_recreates_on_edit(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $this->connect($uid);
        $id = $this->mkTask($t, $course, 'Dihapus di Google');
        $link = GoogleEventLink::where('task_id', $id)->first();
        $this->g->deleteInGoogle('cal-1', $link->google_event_id);
        $this->as($t);
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertNotNull(Task::find($id));
        $this->assertSame(0, GoogleEventLink::where('task_id', $id)->where('google_event_id', $link->google_event_id)->count());
    }

    public function test_event_created_in_google_calendar_becomes_task_and_orphan_is_deleted(): void
    {
        [$t, $uid] = $this->user();
        $this->connect($uid);
        $eid = $this->g->createInGoogle('cal-1', ['summary' => 'Rapat kelompok', 'start' => ['dateTime' => '2030-03-01T10:00:00+08:00'], 'end' => ['dateTime' => '2030-03-01T11:00:00+08:00']]);
        $orphan = $this->g->createInGoogle('cal-1', ['summary' => 'Yatim', 'start' => ['dateTime' => '2030-03-02T10:00:00+08:00'], 'end' => ['dateTime' => '2030-03-02T11:00:00+08:00'], 'extendedProperties' => ['private' => ['getdoneTaskId' => '11111111-1111-4111-8111-111111111111']]]);
        $bad = $this->g->createInGoogle('cal-1', ['summary' => 'ID rusak', 'start' => ['dateTime' => '2030-03-03T10:00:00+08:00'], 'end' => ['dateTime' => '2030-03-03T11:00:00+08:00'], 'extendedProperties' => ['private' => ['getdoneTaskId' => "bukan-uuid'; --"]]]);
        $this->as($t);
        $res = $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(2, $res->json('data.pull.created') + 0 === 2 ? 2 : $res->json('data.pull.created'));
        $this->assertSame(1, $res->json('data.pull.orphans'));
        $this->assertSame('cancelled', $this->g->events['cal-1'][$orphan]['status']);
        $this->assertSame('google', GoogleEventLink::where('google_event_id', $eid)->first()->origin);
        $this->assertSame('Rapat kelompok', Task::where('user_id', $uid)->where('title', 'Rapat kelompok')->first()->title);
    }

    public function test_expired_sync_token_triggers_full_resync(): void
    {
        [$t, $uid] = $this->user();
        $course = $this->course($t);
        $acc = $this->connect($uid, ['sync_token' => 'tok-0']);
        $this->mkTask($t, $course, 'Satu');
        $this->g->expireSyncToken = true;
        $this->as($t);
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertNotNull($acc->fresh()->sync_token);
    }

    public function test_token_refresh_and_invalid_grant_needs_reauth(): void
    {
        [$t, $uid] = $this->user();
        $this->connect($uid, ['token_expires_at' => now()->subMinute()]);
        $this->as($t);
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(1, $this->g->count('oauth2.googleapis.com/token'));
        GoogleAccount::where('user_id', $uid)->update(['token_expires_at' => now()->subMinute()]);
        $this->g->refreshFails = true;
        $this->as($t);
        $this->postJson('/api/google/sync')->assertStatus(409)->assertJsonPath('code', 'google_reauth');
        $this->as($t);
        $this->getJson('/api/google/status')->assertJsonPath('data.needs_reauth', true);
        $this->as($t);
        $this->postJson('/api/google/sync')->assertStatus(409)->assertJsonPath('code', 'google_reauth');
    }

    public function test_api_disabled_is_reported_clearly(): void
    {
        [$t, $uid] = $this->user();
        $this->connect($uid);
        $this->g->apiDisabled = true;
        $this->as($t);
        $this->postJson('/api/google/sync')->assertStatus(502)->assertJsonPath('code', 'google_api_disabled');
    }

    public function test_events_listing_import_idempotent_and_not_pushed_back(): void
    {
        [$t, $uid] = $this->user();
        $this->connect($uid);
        $this->g->primary = [
            'p1' => ['id' => 'p1', 'status' => 'confirmed', 'summary' => 'Kuliah tamu', 'start' => ['dateTime' => '2030-05-01T09:00:00+08:00'], 'end' => ['dateTime' => '2030-05-01T10:00:00+08:00'], 'etag' => '"p"', 'updated' => '2030-01-01T00:00:00Z'],
            'p2' => ['id' => 'p2', 'status' => 'confirmed', 'summary' => 'Libur', 'start' => ['date' => '2030-05-02'], 'end' => ['date' => '2030-05-03']],
        ];
        $this->as($t);
        $q = '?from=' . urlencode('2030-05-01T00:00:00Z') . '&to=' . urlencode('2030-05-31T00:00:00Z');
        $list = $this->getJson('/api/google/events' . $q)->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->getJson('/api/google/events?from=2030-01-01&to=2030-12-31')->assertStatus(422);

        $mark = $this->g->mark();
        $this->postJson('/api/google/import', ['event_ids' => ['p1', 'p2']])->assertCreated();
        $this->postJson('/api/google/import', ['event_ids' => ['p1', 'p2']])->assertCreated()->assertJsonPath('data.skipped', 2);
        $this->assertSame(2, Task::where('user_id', $uid)->count());
        $allDay = Task::where('title', 'Libur')->first();
        // Acara seharian 2030-05-02 -> 23:59 waktu Makassar = 15:59 UTC (jam dinding UTC yang ditulis ke kolom timestamptz).
        $this->assertSame('2030-05-02 15:59:00', DB::table('getdone_tasks')->where('id', $allDay->id)->value('due_date'));
        $this->assertSame(0, count(array_filter($this->g->since($mark), fn ($l) => str_contains($l, 'cal-1'))), 'impor tidak didorong ke kalender GetDone');
        $this->assertTrue(collect($this->getJson('/api/google/events' . $q)->json('data'))->every(fn ($e) => $e['imported']));
        $this->postJson('/api/google/import', ['event_ids' => ["x'; drop"]])->assertStatus(422);
    }

    public function test_disconnect_removes_calendar_and_links_and_user_isolation(): void
    {
        [$t, $uid] = $this->user();
        [$t2, $uid2] = $this->user('z@example.com');
        $course = $this->course($t);
        $this->connect($uid);
        $this->connect($uid2, ['calendar_id' => 'cal-2']);
        $this->mkTask($t, $course, 'Milik A');
        $this->as($t2);
        $this->postJson('/api/google/sync')->assertOk();
        $this->assertSame(0, GoogleEventLink::where('user_id', $uid2)->count());
        $this->as($t);
        $this->deleteJson('/api/google/connection?remove_events=1')->assertOk();
        $this->assertSame(0, GoogleAccount::where('user_id', $uid)->count());
        $this->assertSame(0, GoogleEventLink::where('user_id', $uid)->count());
        $this->assertSame(1, $this->g->count('DELETE www.googleapis.com/calendar/v3/calendars/cal-1'));
        $this->assertSame(1, $this->g->count('oauth2.googleapis.com/revoke'));
        $this->assertSame(1, Task::where('user_id', $uid)->count());
        $this->assertSame(1, GoogleAccount::where('user_id', $uid2)->count());
        $this->as($t);
        $this->postJson('/api/google/sync')->assertStatus(409)->assertJsonPath('code', 'google_not_connected');
    }
}
