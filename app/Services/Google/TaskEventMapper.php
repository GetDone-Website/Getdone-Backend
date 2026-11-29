<?php
namespace App\Services\Google;

use App\Models\Task;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/** Pemetaan murni antara Task GetDone dan acara Google Calendar. */
class TaskEventMapper
{
    public const DONE_TAG = '[Selesai]';
    public const PROP_TASK_ID = 'getdoneTaskId';

    private function tz(): string { return config('services.google.timezone', 'Asia/Makassar'); }

    /**
     * Tenggat tugas sebagai instan yang benar. Setelah disimpan, atribut model berisi jam dinding UTC TANPA zona
     * ("2030-06-02 07:00:00"); membacanya lewat cast akan menafsirkannya sebagai zona aplikasi (Makassar) -> geser 8 jam.
     * Dari Postgres (timestamptz) nilainya sudah memuat offset. Maka: tanpa offset = UTC.
     */
    public function dueOf(Task $task): Carbon
    {
        $raw = $task->getAttributes()['due_date'] ?? null;
        if ($raw instanceof \DateTimeInterface) return Carbon::instance($raw)->copy();
        $raw = (string) $raw;
        $hasZone = (bool) preg_match('/(Z|[+-]\d{2}(:?\d{2})?)$/', $raw);
        return $hasZone ? Carbon::parse($raw) : Carbon::parse($raw, 'UTC');
    }

    /** Acara berdurasi 30 menit yang berakhir tepat pada tenggat. Tugas selesai diberi awalan [Selesai]. */
    public function toEvent(Task $task, ?string $courseName = null): array
    {
        $tz = $this->tz();
        $due = $this->dueOf($task)->setTimezone($tz);
        $lines = [];
        if ($courseName) $lines[] = 'Mata kuliah: ' . $courseName;
        if (filled($task->description)) $lines[] = (string) $task->description;
        $lines[] = 'Dikelola oleh GetDone.';
        return [
            'summary' => ($task->status === 'completed' ? self::DONE_TAG . ' ' : '') . $task->title,
            'description' => implode("\n\n", $lines),
            'start' => ['dateTime' => $due->copy()->subMinutes(30)->toIso8601String(), 'timeZone' => $tz],
            'end' => ['dateTime' => $due->toIso8601String(), 'timeZone' => $tz],
            'extendedProperties' => ['private' => [self::PROP_TASK_ID => (string) $task->id]],
        ];
    }

    /**
     * Atribut Task yang diturunkan dari perubahan acara: hanya judul, tenggat, dan status selesai.
     * Deskripsi sengaja tidak dibaca balik (deskripsi acara berisi teks tambahan buatan GetDone).
     * @return array<string,mixed>
     */
    public function attributesFromEvent(array $event, Task $task): array
    {
        $attrs = [];
        [$title, $done] = $this->splitSummary((string) ($event['summary'] ?? ''));
        if ($title !== '') $attrs['title'] = mb_substr($title, 0, 255);
        if ($done && $task->status !== 'completed') { $attrs['status'] = 'completed'; $attrs['completed_at'] = now(); }
        if (! $done && $task->status === 'completed') { $attrs['status'] = 'todo'; $attrs['completed_at'] = null; }
        $due = $this->dueFromEvent($event);
        if ($due && ! $due->equalTo($this->dueOf($task))) $attrs['due_date'] = $due;
        return $attrs;
    }

    /** Atribut tugas baru dari acara Google (impor atau acara yang dibuat langsung di kalender GetDone). */
    public function newTaskAttributes(array $event): array
    {
        [$title, $done] = $this->splitSummary((string) ($event['summary'] ?? ''));
        $desc = trim(strip_tags((string) ($event['description'] ?? '')));
        return [
            'title' => mb_substr($title !== '' ? $title : '(Tanpa judul)', 0, 255),
            'description' => $desc !== '' ? mb_substr($desc, 0, 15000) : null,
            'due_date' => $this->dueFromEvent($event) ?? now()->addDay(),
            'priority' => 'medium',
            'status' => $done ? 'completed' : 'todo',
            'completed_at' => $done ? now() : null,
        ];
    }

    /** Tenggat dari acara: acara berjam memakai waktu berakhir; acara seharian jatuh pada 23:59 hari itu. */
    public function dueFromEvent(array $event): ?CarbonInterface
    {
        $tz = $this->tz();
        if (! empty($event['end']['dateTime'])) return $this->parse($event['end']['dateTime'], $tz);
        if (! empty($event['start']['dateTime'])) return $this->parse($event['start']['dateTime'], $tz);
        if (! empty($event['start']['date'])) {
            $d = $this->parse($event['start']['date'] . 'T23:59:00', $tz);
            return $d;
        }
        return null;
    }

    public function isAllDay(array $event): bool
    {
        return empty($event['start']['dateTime']) && ! empty($event['start']['date']);
    }

    /** @return array{0:string,1:bool} [judul tanpa awalan, apakah bertanda selesai] */
    private function splitSummary(string $summary): array
    {
        $summary = trim($summary);
        $done = str_starts_with($summary, self::DONE_TAG);
        if ($done) $summary = trim(substr($summary, strlen(self::DONE_TAG)));
        return [$summary, $done];
    }

    private function parse(string $value, string $tz): ?CarbonInterface
    {
        // UTC: kolom Postgres bertipe timestamptz dan Eloquent menulis jam dinding apa adanya; sesi Supabase berzona UTC (sama dengan jalur tugas dari frontend yang mengirim ISO 'Z').
        try { return Carbon::parse($value, $tz)->utc(); } catch (\Throwable) { return null; }
    }
}
