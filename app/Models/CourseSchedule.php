<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Satu sesi jadwal perkuliahan milik sebuah mata kuliah. */
class CourseSchedule extends Model
{
    use HasUuids;

    protected $table = 'getdone_course_schedules';
    protected $fillable = ['course_id', 'type', 'day', 'start_time', 'end_time', 'room', 'lecturer'];

    public function course(): BelongsTo { return $this->belongsTo(Course::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function googleLink(): HasOne { return $this->hasOne(GoogleCourseEventLink::class, 'schedule_id'); }
}
