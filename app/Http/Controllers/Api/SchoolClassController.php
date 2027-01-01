<?php

namespace App\Http\Controllers\Api;

use App\Enums\LearnerStatus;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Campus;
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
        Gate::authorize('access-school', $school);

        $classes = $school->classesFor($request->user(), $request->integer('campus_id') ?: null)
            ->with(['campus:id,name', 'grade:id,name,sort_order,curriculum_id', 'grade.curriculum:id,name', 'classTeacher.user:id,name,phone,email', 'academicYear:id,name'])
            ->withCount(['learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value)])
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->get()
            ->sortBy(fn ($c) => [$c->campus?->name, $c->grade->sort_order, $c->stream])
            ->values();

        return response()->json($classes);
    }

    public function store(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        $data = $this->validated($request, $school);
        $data['academic_year_id'] ??= AcademicYear::current()?->id;
        $this->checkPlacement(new SchoolClass(['school_id' => $school->id, ...$data]));

        $class = DB::transaction(function () use ($school, $data) {
            $class = $school->classes()->create($data);
            if (! empty($data['class_teacher_id'])) {
                $this->recordAssignment($class, (int) $data['class_teacher_id']);
            }

            return $class;
        });

        AuditLog::record('class_created', $class, null, $data);

        return response()->json($class->load(['campus:id,name', 'grade', 'classTeacher.user']), 201);
    }

    public function update(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('manage-campus', [$class->school_id, $class->campus_id]);

        $data = $this->validated($request, $class->school, $class);
        $old = $class->only(array_keys($data));
        $movesTeacher = $this->checkPlacement((clone $class)->fill($data));

        DB::transaction(function () use ($class, $data, $movesTeacher) {
            if ($movesTeacher) {
                Teacher::whereKey($class->class_teacher_id)->update(['campus_id' => $data['campus_id']]);
            }

            $changedTeacher = array_key_exists('class_teacher_id', $data)
                && (int) $data['class_teacher_id'] !== (int) $class->class_teacher_id;

            $class->update($data);

            if ($changedTeacher) {
                $this->recordAssignment($class, $data['class_teacher_id'] ? (int) $data['class_teacher_id'] : null);
            }
        });

        AuditLog::record('class_updated', $class, $old, $class->only(array_keys($data)));

        return response()->json($class->load(['campus:id,name', 'grade', 'classTeacher.user']));
    }

    /** Move every active learner of a class into another class (end-of-year promotion). */
    public function promote(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('manage-campus', [$class->school_id, $class->campus_id]);

        $data = $request->validate([
            'target_class_id' => ['required', 'integer', $this->classRule($class->school_id, $request->user())],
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

    /**
     * Check a new or edited (unsaved) class against its campus: curriculum, class teacher and duplicates.
     * Returns true when the class changes campus and its class teacher should move with it.
     */
    private function checkPlacement(SchoolClass $class): bool
    {
        $campusId = $class->campus_id ? (int) $class->campus_id : null;
        $movesCampus = $class->exists && $class->isDirty('campus_id');

        if ($campusId && $class->isDirty(['campus_id', 'grade_id'])
            && ! Campus::whereKey($campusId)
                ->whereHas('curricula.grades', fn ($q) => $q->where('grades.id', $class->grade_id))->exists()) {
            throw ValidationException::withMessages(['grade_id' => 'This campus does not follow the curriculum of that grade.']);
        }

        if ($class->isDirty(['campus_id', 'grade_id', 'stream', 'academic_year_id'])
            && SchoolClass::where($class->only(['school_id', 'campus_id', 'grade_id', 'stream', 'academic_year_id']))
                ->when($class->exists, fn ($q) => $q->whereKeyNot($class->id))->exists()) {
            throw ValidationException::withMessages([
                'grade_id' => 'This grade and stream already exist for that year'.($campusId ? ' at this campus.' : '.'),
            ]);
        }

        $teacher = $class->class_teacher_id ? Teacher::find($class->class_teacher_id) : null;
        if (! $teacher || $teacher->campus_id === $campusId) {
            return false;
        }

        $movesAlong = $movesCampus
            && ! $class->isDirty('class_teacher_id')
            && ! $teacher->classes()->where('is_active', true)->whereKeyNot($class->id)->exists();

        if (! $movesAlong) {
            throw ValidationException::withMessages(['class_teacher_id' => $movesCampus && ! $class->isDirty('class_teacher_id')
                ? 'The class teacher also leads another class at the old campus. Choose a teacher from the new campus, or none.'
                : 'Choose a class teacher from the same campus.']);
        }

        return true;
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
            'campus_id' => $this->campusRules($school, $request->user(), (bool) $class),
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
