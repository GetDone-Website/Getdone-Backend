<?php
namespace App\Observers;

use App\Models\CourseSchedule;
use App\Services\Google\GoogleCalendarSync;
use Illuminate\Support\Facades\Log;

/**
 * Mendorong perubahan jadwal kuliah ke Google Calendar. Kegagalan Google TIDAK boleh menggagalkan
 * penyimpanan jadwal: error dicatat lalu dipulihkan oleh pushPendingSchedules pada sinkronisasi berikutnya.
 * Penyimpanan jadwal (buat/ubah) tidak menunggu Google; dorongannya dijalankan setelah respons dikirim.
 */
class CourseScheduleGoogleObserver
{
    public function __construct(private GoogleCalendarSync $sync) {}

    public function created(CourseSchedule $schedule): void { $this->sync->queueSchedulePush($schedule); }
    public function updated(CourseSchedule $schedule): void { $this->sync->queueSchedulePush($schedule); }
    public function deleting(CourseSchedule $schedule): void { $this->run($schedule, fn () => $this->sync->deleteScheduleEvent($schedule)); }

    private function run(CourseSchedule $schedule, callable $job): void
    {
        try { $job(); }
        catch (\Throwable $e) { Log::warning('Google jadwal gagal (jadwal tetap tersimpan): ' . $e->getMessage(), ['schedule' => $schedule->id]); }
    }
}
