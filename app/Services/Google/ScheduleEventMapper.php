<?php
namespace App\Services\Google;

use App\Models\CourseSchedule;
use Carbon\Carbon;

/** Pemetaan murni antara jadwal kuliah GetDone dan acara berulang mingguan Google Calendar. */
class ScheduleEventMapper
{
    public const PROP_SCHEDULE_ID = 'getdoneScheduleId';
    public const WEEKS = 16;

    /** Kode hari RFC 5545 per nama hari Indonesia. */
    public const BYDAY = ['Senin' => 'MO', 'Selasa' => 'TU', 'Rabu' => 'WE', 'Kamis' => 'TH', 'Jumat' => 'FR', 'Sabtu' => 'SA'];

    private function tz(): string { return config('services.google.timezone', 'Asia/Makassar'); }

    /** @return array<string,mixed> body acara Google, atau [] bila hari/tanggal tidak valid. */
    public function toEvent(CourseSchedule $s, ?string $courseName = null, ?string $courseCode = null): array
    {
        $byday = self::BYDAY[$s->day] ?? null;
        $base = $this->nextDate($s->day);
        if (! $byday || ! $base || ! $s->start_time || ! $s->end_time) return [];

        [$sh, $sm] = array_map('intval', explode(':', $s->start_time));
        [$eh, $em] = array_map('intval', explode(':', $s->end_time));
        $tz = $this->tz();
        $start = $base->copy()->setTime($sh, $sm);
        $end = $base->copy()->setTime($eh, $em);

        $desc = implode("\n", array_filter([
            $courseCode ? 'Kode: ' . $courseCode : null,
            'Jenis: ' . ucfirst((string) $s->type),
            $s->lecturer ? 'Dosen: ' . $s->lecturer : null,
            'Dikelola oleh GetDone.',
        ]));

        return array_filter([
            'summary' => $courseName ?: 'Jadwal Kuliah',
            'description' => $desc,
            'location' => $s->room ?: null,
            'start' => ['dateTime' => $start->toIso8601String(), 'timeZone' => $tz],
            'end' => ['dateTime' => $end->toIso8601String(), 'timeZone' => $tz],
            'recurrence' => ["RRULE:FREQ=WEEKLY;BYDAY={$byday};COUNT=" . self::WEEKS],
            'extendedProperties' => ['private' => [self::PROP_SCHEDULE_ID => (string) $s->id]],
        ], fn ($v) => $v !== null);
    }

    /** Tanggal (00:00 zona aplikasi) kemunculan hari itu: hari ini bila masih sama, selain itu hari terdekat berikutnya. */
    private function nextDate(string $day): ?Carbon
    {
        $map = ['Senin' => 1, 'Selasa' => 2, 'Rabu' => 3, 'Kamis' => 4, 'Jumat' => 5, 'Sabtu' => 6];
        $target = $map[$day] ?? null;
        if (! $target) return null;
        $now = Carbon::now($this->tz())->startOfDay();
        $diff = ($target - (int) $now->dayOfWeek + 7) % 7;
        return $now->copy()->addDays($diff);
    }
}
