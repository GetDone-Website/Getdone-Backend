<?php
namespace App\Providers;

use App\Models\CourseSchedule;
use App\Models\GetDonePersonalAccessToken;
use App\Models\Task;
use App\Observers\CourseScheduleGoogleObserver;
use App\Observers\TaskGoogleObserver;
use App\Services\Google\GoogleCalendarSync;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Singleton agar antrean dorongan jadwal ke Google terkumpul dalam satu callback setelah respons dikirim.
        $this->app->singleton(GoogleCalendarSync::class);
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(GetDonePersonalAccessToken::class);
        Task::observe(TaskGoogleObserver::class);
        CourseSchedule::observe(CourseScheduleGoogleObserver::class);
    }
}
