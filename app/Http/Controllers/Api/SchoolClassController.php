<?php

namespace App\Http\Controllers\Api;

use App\Enums\LearnerStatus;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassTeacherAssignment;
use App\Models\Grade;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Teacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SchoolClassController extends Controller
{
    public function index(Request $request, School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        $classes = $school->classes()
            ->with(['grade:id,name,sort_order,curriculum_id', 'grade.curriculum:id,name', 'classTeacher.user:id,name,phone,email', 'academicYear:id,name'])
            ->withCount(['learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value)])
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->get()
            ->sortBy(fn ($c) => [$c->grade->sort_order, $c->stream])
            ->values();

        return response()->json($classes);
    }

    public function store(Request $request, School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        $data = $this->validated($request, $school);
        $data['academic_year_id'] ??= AcademicYear::current()?->id;

        $class = DB::transaction(function () use ($school, $data) {
            $class = $school->classes()->create($data);
            if (! empty($data['class_teacher_id'])) {
                $this->recordAssignment($class, (int) $data['class_teacher_id']);
            }

            return $class;
        });

        AuditLog::record('class_created', $class, null, $data);

        return response()->json($class->load(['grade', 'classTeacher.user']), 201);
    }

    public function update(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('manage-school', $class->school_id);

        $data = $this->validated($request, $class->school, $class);
        $old = $class->only(array_keys($data));

        DB::transaction(function () use ($class, $data) {
            $changedTeacher = array_key_exists('class_teacher_id', $data)
                && (int) $data['class_teacher_id'] !== (int) $class->class_teacher_id;

            $class->update($data);

            if ($changedTeacher) {
                $this->recordAssignment($class, $data['class_teacher_id'] ? (int) $data['class_teacher_id'] : null);
            }
        });

        AuditLog::record('class_updated', $class, $old, $class->only(array_keys($data)));

        return response()->json($class->load(['grade', 'classTeacher.user']));
    }

    /** Move every active learner of a class into another class (end-of-year promotion). */
    public function promote(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('manage-school', $class->school_id);

        $data = $request->validate([
            'target_class_id' => ['required', 'integer', Rule::exists('school_classes', 'id')->where('school_id', $class->school_id)],
        ]);

        if ((int) $data['target_class_id'] === $class->id) {
            throw ValidationException::withMessages(['target_class_id' => 'Choose a different class.']);
        }

        $moved = $class->learners()
            ->where('status', LearnerStatus::Active->value)
            ->update(['school_class_id' => $data['target_class_id']]);

        AuditLog::record('class_promoted', $class, null, ['target_class_id' => $data['target_class_id'], 'learners' => $moved]);

        return response()->json(['moved' => $moved]);
    }

    private function recordAssignment(SchoolClass $class, ?int $teacherId): void
    {
        ClassTeacherAssignment::where('school_class_id', $class->id)
            ->whereNull('to_date')
            ->update(['to_date' => today()]);

        if ($teacherId) {
            ClassTeacherAssignment::create([
                'school_class_id' => $class->id,
                'teacher_id' => $teacherId,
                'from_date' => today(),
            ]);
        }
    }

    private function validated(Request $request, School $school, ?SchoolClass $class = null): array
    {
        $rules = [
            'grade_id' => ['required', 'integer', Rule::in(Grade::availableTo($school->id)->pluck('id')->all())],
            'stream' => ['nullable', 'string', 'max:50'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'class_teacher_id' => ['nullable', 'integer', Rule::in(Teacher::where('school_id', $school->id)->pluck('id')->all())],
            'is_active' => ['nullable', 'boolean'],
        ];

        if ($class) {
            foreach (['grade_id'] as $field) {
                $rules[$field][0] = 'sometimes';
            }
        }

        $data = $request->validate($rules);
        if (array_key_exists('is_active', $data) && $data['is_active'] === null) {
            unset($data['is_active']);
        }

        return $data;
    }
}
