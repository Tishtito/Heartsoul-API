<?php

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceStatus;
use App\Enums\LearnerStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceEntry;
use App\Models\AuditLog;
use App\Models\School;
use App\Services\AttendanceReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SchoolController extends Controller
{
    /** The school cards on the dashboard. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $schools = School::manageableBy($user)
            ->with(['curricula:id,name', 'levels:id,name'])
            ->withCount([
                'learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value),
                'classes as class_count' => fn ($q) => $q->where('is_active', true),
                'teachers as teacher_count',
            ])
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get();

        $today = AttendanceEntry::query()
            ->join('registers', 'registers.id', '=', 'attendance_entries.register_id')
            ->join('school_classes', 'school_classes.id', '=', 'registers.school_class_id')
            ->whereIn('school_classes.school_id', $schools->pluck('id'))
            ->whereDate('registers.date', today())
            ->selectRaw('school_classes.school_id, attendance_entries.status, count(*) as total')
            ->groupBy('school_classes.school_id', 'attendance_entries.status')
            ->get()
            ->groupBy('school_id');

        $schools->each(function (School $school) use ($today) {
            $rows = $today->get($school->id, collect());
            $recorded = (int) $rows->sum('total');
            $present = (int) $rows->first(fn ($r) => $r->status === AttendanceStatus::Present)?->total;
            $school->setAttribute('today', [
                'recorded' => $recorded,
                'present' => $present,
                'rate' => AttendanceReport::rate($present, $recorded),
            ]);
        });

        return response()->json($schools);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $this->validated($request);

        $school = School::create($data);
        $school->curricula()->sync($data['curriculum_ids']);
        $school->levels()->sync($data['level_ids']);

        // An Admin who creates a school manages it.
        if ($user->isAdmin()) {
            $user->schools()->syncWithoutDetaching([$school->id]);
        }

        AuditLog::record('school_created', $school, null, $school->toArray());

        return response()->json($school->load(['curricula:id,name', 'levels:id,name']), 201);
    }

    public function show(School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        return response()->json($school->load(['curricula:id,name', 'levels:id,name', 'admins:id,name,email'])
            ->loadCount([
                'learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value),
                'classes as class_count' => fn ($q) => $q->where('is_active', true),
                'teachers as teacher_count',
            ]));
    }

    public function update(Request $request, School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        $data = $this->validated($request, $school);
        $old = $school->toArray();

        $school->update($data);
        $school->curricula()->sync($data['curriculum_ids']);
        $school->levels()->sync($data['level_ids']);

        AuditLog::record('school_updated', $school, $old, $school->fresh()->toArray());

        return response()->json($school->load(['curricula:id,name', 'levels:id,name']));
    }

    public function uploadLogo(Request $request, School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        $request->validate(['logo' => ['required', 'image', 'max:2048']]);

        if ($school->logo_path) {
            Storage::disk('public')->delete($school->logo_path);
        }

        $school->update(['logo_path' => $request->file('logo')->store('logos', 'public')]);

        return response()->json($school);
    }

    /** Schools holding attendance data are deactivated, never deleted. */
    public function setActive(Request $request, School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $school->update($data);
        AuditLog::record($data['is_active'] ? 'school_activated' : 'school_deactivated', $school);

        return response()->json($school);
    }

    public function today(School $school, AttendanceReport $report): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        return response()->json($report->today($school));
    }

    private function validated(Request $request, ?School $school = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:30', Rule::unique('schools', 'code')->ignore($school?->id)],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'head_teacher' => ['nullable', 'string', 'max:255'],
            'backfill_limit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'curriculum_ids' => ['required', 'array', 'min:1'],
            'curriculum_ids.*' => ['integer', 'exists:curricula,id'],
            'level_ids' => ['required', 'array', 'min:1'],
            'level_ids.*' => ['integer', 'exists:levels,id'],
        ]);
    }
}
