<?php
namespace App\Http\Controllers\Api;

use App\Models\CourseSchedule;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CRUD jadwal perkuliahan, validasi rentang jam, dan peringatan jadwal bertabrakan. */
class CourseScheduleController extends ApiController
{
    private const DAYS = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    private const TYPES = ['teori', 'praktikum'];

    private function rules(): array
    {
        return [
            'course_id' => ['required', 'uuid'],
            'type' => ['required', Rule::in(self::TYPES)],
            'day' => ['required', Rule::in(self::DAYS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'room' => ['nullable', 'string', 'max:150'],
            'lecturer' => ['nullable', 'string', 'max:200'],
            'force' => ['sometimes', 'boolean'],
        ];
    }

    private function own(Request $request, string $id): CourseSchedule
    { return $request->user()->courseSchedules()->findOrFail($id); }

    /** Validasi isian; jam selesai wajib lebih akhir dari jam mulai. */
    private function payload(Request $request): array
    {
        $data = $request->validate($this->rules());
        if (strtotime($data['end_time']) <= strtotime($data['start_time'])) {
            abort(response()->json([
                'success' => false,
                'code' => 'schedule_invalid_range',
                'message' => 'Jam selesai harus lebih akhir dari jam mulai.',
            ], 422));
        }
        if (! $request->user()->courses()->whereKey($data['course_id'])->exists()) {
            abort(response()->json([
                'success' => false,
                'code' => 'schedule_course_not_found',
                'message' => 'Mata kuliah tidak ditemukan.',
            ], 422));
        }
        return $data;
    }

    /** Jadwal lain pada hari yang sama dengan jam yang saling tumpang tindih. */
    private function conflicts(Request $request, array $data, ?string $ignoreId = null): array
    {
        $query = CourseSchedule::where('user_id', $request->user()->id)
            ->where('day', $data['day'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->with('course');
        if ($ignoreId) $query->whereKeyNot($ignoreId);
        return $query->get()->map(fn (CourseSchedule $s) => [
            'id' => $s->id,
            'course_id' => $s->course_id,
            'course_title' => $s->course?->title,
            'day' => $s->day,
            'start_time' => $s->start_time,
            'end_time' => $s->end_time,
        ])->all();
    }

    private function present(CourseSchedule $s): array
    {
        return [
            'id' => $s->id,
            'course_id' => $s->course_id,
            'course_title' => $s->course?->title,
            'course_code' => $s->course?->code,
            'type' => $s->type,
            'day' => $s->day,
            'start_time' => $s->start_time,
            'end_time' => $s->end_time,
            'room' => $s->room,
            'lecturer' => $s->lecturer,
            'synced' => (bool) ($s->googleLink?->synced_at && $s->googleLink->synced_at->greaterThanOrEqualTo($s->updated_at)),
        ];
    }

    private function sorted(Request $request): array
    {
        $order = array_flip(self::DAYS);
        return $request->user()->courseSchedules()->with(['course', 'googleLink'])->get()
            ->sortBy(fn (CourseSchedule $s) => sprintf('%d-%s', $order[$s->day] ?? 99, $s->start_time))
            ->map(fn (CourseSchedule $s) => $this->present($s))
            ->values()->all();
    }

    public function index(Request $request)
    { return $this->ok($this->sorted($request)); }

    /** Seluruh jadwal dikelompokkan per hari (Senin-Sabtu). */
    public function week(Request $request)
    {
        $grouped = collect(self::DAYS)->mapWithKeys(fn ($d) => [$d => []])->all();
        foreach ($this->sorted($request) as $item) $grouped[$item['day']][] = $item;
        return $this->ok($grouped);
    }

    public function store(Request $request)
    {
        $data = $this->payload($request);
        $conflicts = $this->conflicts($request, $data);
        if ($conflicts && ! ($data['force'] ?? false)) return $this->conflict($conflicts);

        $row = $request->user()->courseSchedules()->create([
            'course_id' => $data['course_id'], 'type' => $data['type'], 'day' => $data['day'],
            'start_time' => $data['start_time'], 'end_time' => $data['end_time'],
            'room' => $data['room'] ?? null, 'lecturer' => $data['lecturer'] ?? null,
        ]);
        return $this->ok($this->present($row->fresh()->load('course')), 'Jadwal ditambahkan.', 201);
    }

    public function show(Request $request, string $schedule)
    {
        $row = $this->own($request, $schedule);
        return $this->ok($this->present($row->load('course', 'googleLink')));
    }

    public function update(Request $request, string $schedule)
    {
        $row = $this->own($request, $schedule);
        $data = $this->payload($request);
        $conflicts = $this->conflicts($request, $data, $row->id);
        if ($conflicts && ! ($data['force'] ?? false)) return $this->conflict($conflicts);

        $row->update([
            'course_id' => $data['course_id'], 'type' => $data['type'], 'day' => $data['day'],
            'start_time' => $data['start_time'], 'end_time' => $data['end_time'],
            'room' => $data['room'] ?? null, 'lecturer' => $data['lecturer'] ?? null,
        ]);
        return $this->ok($this->present($row->fresh()->load('course', 'googleLink')), 'Jadwal diperbarui.');
    }

    public function destroy(Request $request, string $schedule)
    {
        $this->own($request, $schedule)->delete();
        return $this->ok(null, 'Jadwal dihapus.');
    }

    /** Respons peringatan (409) berisi daftar jadwal yang bertabrakan agar klien bisa meminta konfirmasi. */
    private function conflict(array $conflicts)
    {
        return response()->json([
            'success' => false,
            'code' => 'schedule_conflict',
            'message' => 'Jadwal bertabrakan dengan jadwal lain pada hari yang sama.',
            'data' => ['conflicts' => $conflicts],
        ], 409);
    }
}
