<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Pemetaan jadwal kuliah <-> acara berulang Google Calendar. */
class GoogleCourseEventLink extends Model
{
    use HasUuids;

    protected $table = 'getdone_google_course_event_links';
    protected $guarded = [];
    protected function casts(): array { return ['google_updated_at' => 'datetime', 'synced_at' => 'datetime']; }
}
