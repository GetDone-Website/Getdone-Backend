<?php
namespace App\Services\Google;

use App\Models\CourseSchedule;
use App\Models\GoogleAccount;
use App\Models\GoogleCourseEventLink;
use App\Models\GoogleEventLink;
use App\Models\Task;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sinkronisasi dua arah tugas GetDone <-> kalender khusus "GetDone" di Google Calendar.
 *
 * Aturan penting (lihat docs/superpowers/specs/2026-11-29-google-calendar-design.md):
 *  - Anti-gema: tulisan kita sendiri dikenali lewat etag/updated yang tersimpan di tabel pemetaan, sehingga tidak ditarik balik.
 *  - Konflik: perubahan terbaru menang (waktu ubah tugas vs `updated` acara).
 *  - Acara dihapus di Google TIDAK menghapus tugas; pemetaan dilepas dan acara dibuat ulang saat tugas diubah lagi.
 *  - Impor dari kalender utama bersifat sekali jalan (origin "import"): tidak didorong balik ke Google.
 */
class GoogleCalendarSync
{
    public const PUSH_CHUNK = 25;
    public const IMPORT_MAX = 50;

    public function __construct(
        private GoogleClient $client,
        private TaskEventMapper $mapper,
        private ScheduleEventMapper $scheduleMapper,
    ) {}

    /** @var array<string,bool> jadwal yang menunggu didorong ke Google setelah respons dikirim */
    private array $deferredSchedulePushes = [];
    private bool $deferredSchedulePushRegistered = false;

    /**
     * Menjadwalkan dorongan jadwal ke Google SETELAH respons dikirim. Panggilan Google memakan sekitar 2 detik,
     * jadi menunggunya di dalam request membuat penyimpanan jadwal di web terasa lambat. Bila gagal, jadwal
     * tetap tersimpan dan akan diulang oleh pushPendingSchedules pada sinkronisasi berikutnya.
     */
    public function queueSchedulePush(CourseSchedule $schedule): void
    {
        $this->deferredSchedulePushes[(string) $schedule->id] = true;

        if ($this->deferredSchedulePushRegistered) return;
        $this->deferredSchedulePushRegistered = true;

        app()->terminating(function (): void {
            $ids = array_keys($this->deferredSchedulePushes);
            $this->deferredSchedulePushes = [];
            foreach ($ids as $id) {
                $schedule = CourseSchedule::find($id);
                if (! $schedule) continue;
                try { $this->pushSchedule($schedule->load('course')); }
                catch (\Throwable $e) { Log::warning('Google jadwal gagal (jadwal tetap tersimpan): ' . $e->getMessage(), ['schedule' => $id]); }
            }
        });
    }

    public function accountFor(string $userId): ?GoogleAccount
    {
        return GoogleAccount::where('user_id', $userId)->where('status', 'connected')->whereNotNull('calendar_id')->first();
    }

    // ---------------------------------------------------------------- kalender

    public function ensureCalendar(GoogleAccount $account): void
    {
        if ($account->calendar_id) {
            $res = $this->client->call($account, 'GET', '/calendars/' . rawurlencode($account->calendar_id));
            if ($res->successful()) return;
            if (! in_array($res->status(), [404, 410], true)) $this->client->expect($res);
            // Kalender dihapus pengguna di Google: pemetaan lama tidak berlaku, buat ulang.
            GoogleEventLink::where('user_id', $account->user_id)->where('calendar_id', $account->calendar_id)->delete();
            $account->forceFill(['calendar_id' => null, 'sync_token' => null])->save();
        }
        $res = $this->client->expect($this->client->call($account, 'POST', '/calendars', [], [
            'summary' => 'GetDone',
            'description' => 'Tugas dari GetDone. Dikelola otomatis oleh aplikasi GetDone.',
            'timeZone' => config('services.google.timezone', 'Asia/Makassar'),
        ]));
        $account->forceFill(['calendar_id' => $res->json('id')])->save();
    }

    // ------------------------------------------------------------------- push

    /** Mendorong satu tugas ke Google. $quick=true dipakai saat menyimpan tugas (tanpa percobaan ulang). */
    public function pushTask(Task $task, bool $quick = false): void
    {
        $account = $this->accountFor($task->user_id);
        if (! $account) return;
        $link = GoogleEventLink::where('task_id', $task->id)->first();
        if ($link && $link->origin === 'import') return;
        if (! $link && $task->status === 'completed') return; // tugas yang tak pernah ada di Google tidak perlu dibuat hanya untuk ditandai selesai

        $cal = rawurlencode($account->calendar_id);
        $body = $this->mapper->toEvent($task, $task->course?->title);

        if ($link) {
            $res = $this->client->call($account, 'PATCH', "/calendars/{$cal}/events/" . rawurlencode($link->google_event_id), [], $body, $quick);
            if (! in_array($res->status(), [404, 410], true)) {
                $this->client->expect($res);
                $this->touchLink($link, $res->json());
                return;
            }
            $link->delete(); // acara dihapus di Google: buat ulang di bawah
        }

        $res = $this->client->expect($this->client->call($account, 'POST', "/calendars/{$cal}/events", [], $body, $quick));
        GoogleEventLink::create([
            'user_id' => $task->user_id,
            'task_id' => $task->id,
            'calendar_id' => $account->calendar_id,
            'google_event_id' => $res->json('id'),
            'origin' => 'push',
            'etag' => $res->json('etag'),
            'google_updated_at' => $this->parseTime($res->json('updated')),
            'synced_at' => now(),
        ]);
    }

    public function deleteTaskEvent(Task $task): void
    {
        $link = GoogleEventLink::where('task_id', $task->id)->first();
        if (! $link) return;
        if ($link->origin !== 'import') {
            $account = $this->accountFor($task->user_id);
            if ($account) {
                $res = $this->client->call($account, 'DELETE', '/calendars/' . rawurlencode($link->calendar_id) . '/events/' . rawurlencode($link->google_event_id), [], null, true);
                if (! in_array($res->status(), [200, 204, 404, 410], true)) $this->client->expect($res);
            }
        }
        $link->delete();
    }

    /**
     * Mengirim tugas yang belum punya acara atau berubah sejak sinkron terakhir (pemulihan bila dorongan sebelumnya gagal).
     * @return array{pushed:int, failed:int, remaining:int}
     */
    public function pushPending(GoogleAccount $account): array
    {
        $uid = $account->user_id;
        $unlinked = Task::where('user_id', $uid)->where('status', '!=', 'completed')->whereDoesntHave('googleLink');
        $dirty = Task::where('user_id', $uid)->whereHas('googleLink', fn ($q) => $q
            ->whereIn('origin', ['push', 'google'])
            ->whereColumn('getdone_tasks.updated_at', '>', 'getdone_google_event_links.synced_at'));

        $batch = $unlinked->clone()->orderBy('due_date')->limit(self::PUSH_CHUNK)->get();
        if ($batch->count() < self::PUSH_CHUNK) {
            $batch = $batch->concat($dirty->clone()->orderBy('updated_at')->limit(self::PUSH_CHUNK - $batch->count())->get());
        }
        $pushed = 0; $failed = 0;
        foreach ($batch as $task) {
            try { $this->pushTask($task); $pushed++; }
            catch (GoogleReauthRequired $e) { throw $e; }
            catch (GoogleApiException $e) {
                $failed++;
                Log::warning('Google push gagal: ' . $e->getMessage(), ['task' => $task->id]);
                if ($e->reason === 'accessNotConfigured') throw $e;
            }
        }
        $remaining = $unlinked->count() + $dirty->count(); // dihitung setelah dorongan; tugas yang gagal tetap tersisa (frontend berhenti bila pushed = 0)
        return ['pushed' => $pushed, 'failed' => $failed, 'remaining' => $remaining];
    }

    // ---------------------------------------------------------------- jadwal

    /** Mendorong satu jadwal kuliah sebagai acara berulang mingguan. $quick=true dipakai saat menyimpan jadwal. */
    public function pushSchedule(CourseSchedule $schedule, bool $quick = false): void
    {
        $account = $this->accountFor($schedule->user_id);
        if (! $account || ! $account->sync_course_schedules) return;
        $course = $schedule->relationLoaded('course') ? $schedule->course : $schedule->course()->first();
        $body = $this->scheduleMapper->toEvent($schedule, $course?->title, $course?->code);
        if (! $body) return;

        $cal = rawurlencode($account->calendar_id);
        $link = GoogleCourseEventLink::where('schedule_id', $schedule->id)->first();
        if ($link) {
            $res = $this->client->call($account, 'PATCH', "/calendars/{$cal}/events/" . rawurlencode($link->google_event_id), [], $body, $quick);
            if (! in_array($res->status(), [404, 410], true)) {
                $this->client->expect($res);
                $link->forceFill(['etag' => $res->json('etag'), 'google_updated_at' => $this->parseTime($res->json('updated')), 'synced_at' => now()])->save();
                return;
            }
            $link->delete(); // acara dihapus di Google: buat ulang di bawah
        }

        $res = $this->client->expect($this->client->call($account, 'POST', "/calendars/{$cal}/events", [], $body, $quick));
        GoogleCourseEventLink::create([
            'user_id' => $schedule->user_id,
            'schedule_id' => $schedule->id,
            'calendar_id' => $account->calendar_id,
            'google_event_id' => $res->json('id'),
            'origin' => 'push',
            'etag' => $res->json('etag'),
            'google_updated_at' => $this->parseTime($res->json('updated')),
            'synced_at' => now(),
        ]);
    }

    public function deleteScheduleEvent(CourseSchedule $schedule): void
    {
        $link = GoogleCourseEventLink::where('schedule_id', $schedule->id)->first();
        if (! $link) return;

        $scheduleId = $schedule->id;
        $userId = $schedule->user_id;
        $calendarId = $link->calendar_id;
        $eventId = $link->google_event_id;
        $link->delete();

        app()->terminating(function () use ($scheduleId, $userId, $calendarId, $eventId) {
            try {
                $account = $this->accountFor($userId);
                if (! $account) return;

                $res = $this->client->call(
                    $account,
                    'DELETE',
                    '/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($eventId),
                    [],
                    null,
                    true,
                );
                if (! in_array($res->status(), [200, 204, 404, 410], true)) $this->client->expect($res);
            } catch (\Throwable $e) {
                Log::warning('Google jadwal gagal dihapus setelah respons: ' . $e->getMessage(), [
                    'schedule' => $scheduleId,
                    'event' => $eventId,
                ]);
            }
        });
    }

    /**
     * Mengirim jadwal yang belum punya acara atau berubah sejak sinkron terakhir.
     * @return array{pushed:int, failed:int, remaining:int}
     */
    public function pushPendingSchedules(GoogleAccount $account): array
    {
        if (! $account->sync_course_schedules) {
            return ['pushed' => 0, 'failed' => 0, 'remaining' => 0];
        }

        $uid = $account->user_id;
        $unlinked = CourseSchedule::where('user_id', $uid)->whereDoesntHave('googleLink');
        $dirty = CourseSchedule::where('user_id', $uid)->whereHas('googleLink', fn ($q) => $q
            ->whereColumn('getdone_course_schedules.updated_at', '>', 'getdone_google_course_event_links.synced_at'));

        $batch = $unlinked->clone()->orderBy('created_at')->limit(self::PUSH_CHUNK)->get();
        if ($batch->count() < self::PUSH_CHUNK) {
            $batch = $batch->concat($dirty->clone()->orderBy('updated_at')->limit(self::PUSH_CHUNK - $batch->count())->get());
        }
        $pushed = 0; $failed = 0;
        foreach ($batch as $schedule) {
            try { $this->pushSchedule($schedule); $pushed++; }
            catch (GoogleReauthRequired $e) { throw $e; }
            catch (GoogleApiException $e) {
                $failed++;
                Log::warning('Google jadwal gagal: ' . $e->getMessage(), ['schedule' => $schedule->id]);
                if ($e->reason === 'accessNotConfigured') throw $e;
            }
        }
        return ['pushed' => $pushed, 'failed' => $failed, 'remaining' => $unlinked->count() + $dirty->count()];
    }

    /** Sinkronkan satu batch jadwal setelah pengguna mengaktifkan sinkronisasi jadwal. */
    public function syncCourseSchedules(GoogleAccount $account): array
    {
        $this->ensureCalendar($account);
        $orphans = $this->reconcileCourseScheduleEvents($account);
        return [...$this->pushPendingSchedules($account), ...$orphans];
    }

    /**
     * Reconcile GetDone-owned recurring events so stale events left by older deletes are removed,
     * valid events without a local link are adopted, and missing remote events can be recreated.
     * @return array{orphaned_deleted:int, orphaned_failed:int}
     */
    private function reconcileCourseScheduleEvents(GoogleAccount $account): array
    {
        if (! $account->sync_course_schedules) {
            return ['orphaned_deleted' => 0, 'orphaned_failed' => 0];
        }

        $calendarId = $account->calendar_id;
        $calendarPath = '/calendars/' . rawurlencode($calendarId);
        $validScheduleIds = array_fill_keys(
            CourseSchedule::where('user_id', $account->user_id)->pluck('id')->map(fn ($id) => (string) $id)->all(),
            true,
        );
        $links = GoogleCourseEventLink::where('user_id', $account->user_id)
            ->where('calendar_id', $calendarId)
            ->get()
            ->keyBy(fn ($link) => (string) $link->schedule_id);

        $events = [];
        $pageToken = null;
        do {
            $query = ['showDeleted' => 'false', 'singleEvents' => 'false', 'maxResults' => 250];
            if ($pageToken) $query['pageToken'] = $pageToken;

            $response = $this->client->expect(
                $this->client->call($account, 'GET', "{$calendarPath}/events", $query),
                [200],
            );
            foreach ($response->json('items', []) as $event) {
                $scheduleId = $event['extendedProperties']['private'][ScheduleEventMapper::PROP_SCHEDULE_ID] ?? null;
                $eventId = $event['id'] ?? null;
                if (! $scheduleId || ! $eventId) continue;
                $events[] = ['id' => $eventId, 'schedule_id' => (string) $scheduleId, 'event' => $event];
            }
            $pageToken = $response->json('nextPageToken');
        } while ($pageToken);

        $deleted = 0;
        $failed = 0;
        $foundEventIds = [];
        foreach ($events as $entry) {
            $scheduleId = $entry['schedule_id'];
            $eventId = $entry['id'];
            $link = $links->get($scheduleId);
            $isOrphan = ! isset($validScheduleIds[$scheduleId]);
            $isDuplicate = $link && $link->google_event_id !== $eventId;

            if ($isOrphan || $isDuplicate) {
                try {
                    $response = $this->client->call(
                        $account,
                        'DELETE',
                        "{$calendarPath}/events/" . rawurlencode($eventId),
                        [],
                        null,
                        true,
                    );
                    if (! in_array($response->status(), [200, 204, 404, 410], true)) $this->client->expect($response);
                    GoogleCourseEventLink::where('calendar_id', $calendarId)->where('google_event_id', $eventId)->delete();
                    $deleted++;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('Google acara jadwal lama gagal dihapus: ' . $e->getMessage(), [
                        'schedule' => $scheduleId,
                        'event' => $eventId,
                    ]);
                }
                continue;
            }

            $foundEventIds[$eventId] = true;
            if (! $link) {
                $event = $entry['event'];
                $link = GoogleCourseEventLink::create([
                    'user_id' => $account->user_id,
                    'schedule_id' => $scheduleId,
                    'calendar_id' => $calendarId,
                    'google_event_id' => $eventId,
                    'origin' => 'push',
                    'etag' => $event['etag'] ?? null,
                    'google_updated_at' => $this->parseTime($event['updated'] ?? null),
                    'synced_at' => now(),
                ]);
                $links->put($scheduleId, $link);
            }
        }

        foreach ($links as $link) {
            if (! isset($foundEventIds[$link->google_event_id])) $link->delete();
        }

        return ['orphaned_deleted' => $deleted, 'orphaned_failed' => $failed];
    }

    // ------------------------------------------------------------------- pull

    /** @return array{updated:int, created:int, unlinked:int, orphans:int} */
    public function pull(GoogleAccount $account): array
    {
        $counts = ['updated' => 0, 'created' => 0, 'unlinked' => 0, 'orphans' => 0];
        try {
            [$events, $next] = $this->listAll($account, $account->sync_token);
        } catch (GoogleSyncTokenExpired) {
            $account->forceFill(['sync_token' => null])->save(); // syncToken kedaluwarsa (410): sinkron penuh ulang
            [$events, $next] = $this->listAll($account, null);
        }
        foreach ($events as $event) $this->applyRemoteEvent($account, $event, $counts);
        $account->forceFill(['sync_token' => $next])->save();
        return $counts;
    }

    /** @return array{0: array<int,array>, 1: ?string} */
    private function listAll(GoogleAccount $account, ?string $syncToken): array
    {
        $cal = rawurlencode($account->calendar_id);
        $items = []; $page = null; $next = null;
        do {
            $query = ['showDeleted' => 'true', 'singleEvents' => 'true', 'maxResults' => 250];
            if ($syncToken) $query['syncToken'] = $syncToken;
            if ($page) $query['pageToken'] = $page;
            $res = $this->client->call($account, 'GET', "/calendars/{$cal}/events", $query);
            if ($res->status() === 410) throw new GoogleSyncTokenExpired();
            $this->client->expect($res, [200]);
            foreach ($res->json('items', []) as $item) $items[] = $item;
            $page = $res->json('nextPageToken');
            $next = $res->json('nextSyncToken') ?? $next;
        } while ($page);
        return [$items, $next];
    }

    private function applyRemoteEvent(GoogleAccount $account, array $event, array &$counts): void
    {
        $id = $event['id'] ?? null;
        if (! $id) return;
        $uid = $account->user_id;
        $cancelled = ($event['status'] ?? 'confirmed') === 'cancelled';

        // Jadwal kuliah hanya mengalir dari GetDone ke Google; jangan impor instance berulang sebagai tautan/tugas.
        $scheduleId = $event['extendedProperties']['private'][ScheduleEventMapper::PROP_SCHEDULE_ID] ?? null;
        if ($scheduleId) return;

        $link = GoogleEventLink::where('user_id', $uid)->where('calendar_id', $account->calendar_id)->where('google_event_id', $id)->first();

        if ($cancelled) {
            if ($link) { $link->delete(); $counts['unlinked']++; } // tugas tetap ada (tidak menghapus data tanpa sepengetahuan pengguna)
            return;
        }

        $remoteUpdated = $this->parseTime($event['updated'] ?? null);
        $taskId = $event['extendedProperties']['private'][TaskEventMapper::PROP_TASK_ID] ?? null;

        if ($link) {
            $task = Task::where('user_id', $uid)->find($link->task_id);
            if (! $task) { $link->delete(); return; }
            if (! empty($event['etag']) && $event['etag'] === $link->etag) return;                       // gema dari tulisan kita sendiri
            if ($remoteUpdated && $link->google_updated_at && $remoteUpdated->lte($link->google_updated_at)) return;
            // Perubahan terbaru menang: bila tugas diubah di web lebih baru dari acara, biarkan; akan didorong oleh pushPending.
            if ($task->updated_at && $link->synced_at && $task->updated_at->gt($link->synced_at) && (! $remoteUpdated || $task->updated_at->gte($remoteUpdated))) return;
            $attrs = $this->mapper->attributesFromEvent($event, $task);
            if ($attrs) { $task->forceFill($attrs)->saveQuietly(); $counts['updated']++; }
            $link->forceFill(['etag' => $event['etag'] ?? null, 'google_updated_at' => $remoteUpdated, 'synced_at' => now()])->save();
            return;
        }

        if ($taskId && Str::isUuid($taskId)) {
            $task = Task::where('user_id', $uid)->find($taskId);
            if ($task) { // pemetaan hilang tapi tugas masih ada: sambungkan kembali
                GoogleEventLink::create([
                    'user_id' => $uid, 'task_id' => $task->id, 'calendar_id' => $account->calendar_id, 'google_event_id' => $id,
                    'origin' => 'push', 'etag' => $event['etag'] ?? null, 'google_updated_at' => $remoteUpdated, 'synced_at' => now(),
                ]);
                return;
            }
            // Tugasnya sudah dihapus tetapi acaranya tertinggal (mis. penghapusan sebelumnya gagal): bersihkan.
            $this->client->call($account, 'DELETE', '/calendars/' . rawurlencode($account->calendar_id) . '/events/' . rawurlencode($id), [], null, true);
            $counts['orphans']++;
            return;
        }

        // Acara baru yang dibuat langsung di kalender "GetDone" di Google -> tugas baru di web.
        $task = new Task($this->mapper->newTaskAttributes($event));
        $task->user_id = $uid;
        $task->saveQuietly();
        GoogleEventLink::create([
            'user_id' => $uid, 'task_id' => $task->id, 'calendar_id' => $account->calendar_id, 'google_event_id' => $id,
            'origin' => 'google', 'etag' => $event['etag'] ?? null, 'google_updated_at' => $remoteUpdated, 'synced_at' => now(),
        ]);
        $counts['created']++;
    }

    /**
     * Satu putaran sinkronisasi: pastikan kalender ada, tarik perubahan dari Google, lalu dorong tugas yang tertunda.
     * @return array<string,mixed>
     */
    public function sync(GoogleAccount $account): array
    {
        $this->ensureCalendar($account);
        // Tarik dulu, baru dorong: edit Google yang lebih baru tidak boleh tertimpa tugas lokal yang lebih lama.
        $pull = $this->pull($account);
        $push = $this->pushPending($account);
        $orphans = $this->reconcileCourseScheduleEvents($account);
        $schedule = [
            ...$this->pushPendingSchedules($account),
            ...$orphans,
        ];
        $account->forceFill(['last_synced_at' => now(), 'last_error' => null, 'status' => 'connected'])->save();
        return ['push' => $push, 'schedule' => $schedule, 'pull' => $pull, 'remaining' => $push['remaining'] + $schedule['remaining']];
    }

    // ----------------------------------------------------------------- impor

    /**
     * Acara dari kalender utama pengguna dalam rentang tanggal (baca-saja), ditandai bila sudah pernah diimpor.
     * @return array<int,array<string,mixed>>
     */
    public function listPrimaryEvents(GoogleAccount $account, Carbon $from, Carbon $to): array
    {
        $res = $this->client->expect($this->client->call($account, 'GET', '/calendars/primary/events', [
            'timeMin' => $from->copy()->utc()->toIso8601String(),
            'timeMax' => $to->copy()->utc()->toIso8601String(),
            'singleEvents' => 'true', 'orderBy' => 'startTime', 'maxResults' => 250,
        ]), [200]);
        $items = collect($res->json('items', []))->filter(fn ($e) => ($e['status'] ?? 'confirmed') !== 'cancelled' && ! empty($e['id']));
        $imported = GoogleEventLink::where('user_id', $account->user_id)->where('calendar_id', 'primary')
            ->whereIn('google_event_id', $items->pluck('id')->all())->pluck('google_event_id')->flip();
        return $items->map(fn ($e) => [
            'id' => $e['id'],
            'title' => $e['summary'] ?? '(Tanpa judul)',
            'start' => $e['start']['dateTime'] ?? $e['start']['date'] ?? null,
            'end' => $e['end']['dateTime'] ?? $e['end']['date'] ?? null,
            'all_day' => $this->mapper->isAllDay($e),
            'location' => $e['location'] ?? null,
            'link' => $e['htmlLink'] ?? null,
            'imported' => $imported->has($e['id']),
        ])->values()->all();
    }

    /**
     * Mengimpor acara terpilih menjadi tugas. Acara yang sudah diimpor dilewati (tanpa duplikat).
     * Data acara diambil ulang dari Google, bukan dipercaya dari input klien.
     * @param array<int,string> $eventIds
     * @return array{created: array<int,Task>, skipped:int}
     */
    public function importEvents(GoogleAccount $account, array $eventIds): array
    {
        $created = []; $skipped = 0;
        foreach (array_slice(array_values(array_unique($eventIds)), 0, self::IMPORT_MAX) as $eventId) {
            $exists = GoogleEventLink::where('user_id', $account->user_id)->where('calendar_id', 'primary')->where('google_event_id', $eventId)->exists();
            if ($exists) { $skipped++; continue; }
            $res = $this->client->call($account, 'GET', '/calendars/primary/events/' . rawurlencode($eventId));
            if (in_array($res->status(), [404, 410], true)) { $skipped++; continue; }
            $event = $this->client->expect($res, [200])->json();
            if (($event['status'] ?? 'confirmed') === 'cancelled') { $skipped++; continue; }
            $task = new Task($this->mapper->newTaskAttributes($event));
            $task->user_id = $account->user_id;
            $task->saveQuietly(); // tanpa observer: tugas hasil impor tidak didorong balik ke Google
            GoogleEventLink::create([
                'user_id' => $account->user_id, 'task_id' => $task->id, 'calendar_id' => 'primary', 'google_event_id' => $eventId,
                'origin' => 'import', 'etag' => $event['etag'] ?? null, 'google_updated_at' => $this->parseTime($event['updated'] ?? null), 'synced_at' => now(),
            ]);
            $created[] = $task;
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    // ----------------------------------------------------------------- putus

    public function disconnect(GoogleAccount $account, bool $removeEvents): void
    {
        if ($removeEvents && $account->calendar_id) {
            try {
                $res = $this->client->call($account, 'DELETE', '/calendars/' . rawurlencode($account->calendar_id));
                if (! in_array($res->status(), [200, 204, 404, 410], true)) Log::warning('Gagal menghapus kalender GetDone di Google: ' . $res->status());
            } catch (\Throwable $e) { Log::warning('Gagal menghapus kalender GetDone di Google: ' . $e->getMessage()); }
        }
        $token = $account->refresh_token ?: $account->access_token;
        if ($token) $this->client->revoke($token);
        GoogleEventLink::where('user_id', $account->user_id)->delete();
        GoogleCourseEventLink::where('user_id', $account->user_id)->delete();
        $account->delete();
    }

    // ----------------------------------------------------------------- util

    private function touchLink(GoogleEventLink $link, ?array $event): void
    {
        $link->forceFill([
            'etag' => $event['etag'] ?? $link->etag,
            'google_updated_at' => $this->parseTime($event['updated'] ?? null) ?? $link->google_updated_at,
            'synced_at' => now(),
        ])->save();
    }

    private function parseTime(?string $value): ?Carbon
    {
        if (! $value) return null;
        try { return Carbon::parse($value)->utc(); } catch (\Throwable) { return null; }
    }
}
