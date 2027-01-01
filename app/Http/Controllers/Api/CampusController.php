<?php

namespace App\Http\Controllers\Api;

use App\Enums\LearnerStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Campus;
use App\Models\Curriculum;
use App\Models\ImportBatch;
use App\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Campuses of a school. Each follows its own curricula; levels, holidays and back-fill stay on the school. */
class CampusController extends Controller
{
    public function index(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        return response()->json(
            $school->campuses()->visibleTo($request->user())
                ->with('curricula:id,name')
                ->withCount([
                    'classes as class_count' => fn ($q) => $q->where('is_active', true),
                    'teachers as teacher_count',
                ])
                ->get()
                ->each(fn (Campus $c) => $c->setAttribute('learner_count',
                    $school->learners()->forCampus($c->id)->where('status', LearnerStatus::Active->value)->count()))
        );
    }

    /** The first campus takes in every class, teacher and upload the school already has. */
    public function store(Request $request, School $school): JsonResponse
    {
        Gate::authorize('manage-school', $school);

        $data = $this->validated($request, $school);

        $campus = DB::transaction(function () use ($school, $data) {
            // Two "first" campuses saved at once must not both take the existing records.
            School::whereKey($school->id)->lockForUpdate()->first();
            $isFirst = ! $school->hasCampuses();

            $campus = self::create($school, $data);

            if ($isFirst) {
                $school->classes()->withTrashed()->update(['campus_id' => $campus->id]);
                $school->teachers()->withTrashed()->update(['campus_id' => $campus->id]);
                ImportBatch::where('school_id', $school->id)->update(['campus_id' => $campus->id]);
                $this->ensureCurriculaCoverClasses($campus, $data['curriculum_ids']);
            }

            $school->syncCurriculaFromCampuses();

            return $campus;
        });

        AuditLog::record('campus_created', $campus, null, $data);

        return response()->json($campus->load('curricula:id,name'), 201);
    }

    public function update(Request $request, Campus $campus): JsonResponse
    {
        Gate::authorize('manage-school', $campus->school_id);

        $data = $this->validated($request, $campus->school, $campus);
        $old = [...$campus->toArray(), 'curriculum_ids' => $campus->curricula()->pluck('curricula.id')->all()];

        DB::transaction(function () use ($campus, $data) {
            $this->ensureCurriculaCoverClasses($campus, $data['curriculum_ids']);
            $campus->update($data);
            $campus->curricula()->sync($data['curriculum_ids']);
            $campus->school->syncCurriculaFromCampuses();
        });

        AuditLog::record('campus_updated', $campus, $old, $data);

        return response()->json($campus->load('curricula:id,name')->unsetRelation('school'));
    }

    /** Only for campuses added by mistake: one with classes or teachers is kept. */
    public function destroy(Campus $campus): JsonResponse
    {
        Gate::authorize('manage-school', $campus->school_id);

        if ($campus->classes()->withTrashed()->exists() || $campus->teachers()->withTrashed()->exists()) {
            throw ValidationException::withMessages([
                'campus' => "{$campus->name} has classes or teachers. Move them to another campus first.",
            ]);
        }

        $old = $campus->toArray();
        $school = $campus->school;

        DB::transaction(function () use ($campus, $school) {
            $campus->delete();
            // After the last campus goes, the school keeps the curricula it had.
            if ($school->hasCampuses()) {
                $school->syncCurriculaFromCampuses();
            }
        });

        AuditLog::record('campus_deleted', $campus, $old);

        return response()->json(['message' => 'Campus removed.']);
    }

    /** @param array<string, mixed> $data validated against rules() */
    public static function create(School $school, array $data): Campus
    {
        $campus = $school->campuses()->create($data);
        $campus->curricula()->sync($data['curriculum_ids']);

        return $campus;
    }

    /** Rules for one campus, also used for the `campuses.*` list when a school is created. */
    public static function rules(string $prefix = ''): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:255'],
            "{$prefix}address" => ['nullable', 'string', 'max:255'],
            "{$prefix}phone" => ['nullable', 'string', 'max:30'],
            "{$prefix}email" => ['nullable', 'email', 'max:255'],
            "{$prefix}head_teacher" => ['nullable', 'string', 'max:255'],
            "{$prefix}curriculum_ids" => ['required', 'array', 'min:1'],
            "{$prefix}curriculum_ids.*" => ['integer', 'exists:curricula,id'],
        ];
    }

    /** Readable field names for validation messages. */
    public static function attributes(string $prefix = ''): array
    {
        return ["{$prefix}name" => 'campus name', "{$prefix}curriculum_ids" => 'curriculum'];
    }

    private function validated(Request $request, School $school, ?Campus $campus = null): array
    {
        $rules = self::rules();
        $rules['name'][] = Rule::unique('campuses', 'name')->where('school_id', $school->id)->ignore($campus?->id);

        return $request->validate($rules, ['name.unique' => 'This school already has a campus with that name.'], self::attributes());
    }

    /** @param array<int> $curriculumIds */
    private function ensureCurriculaCoverClasses(Campus $campus, array $curriculumIds): void
    {
        $missing = Curriculum::whereNotIn('id', $curriculumIds)
            ->whereHas('grades', fn ($q) => $q->whereIn('id',
                $campus->classes()->where('is_active', true)->select('grade_id')))
            ->orderBy('name')->pluck('name');

        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'curriculum_ids' => "Classes at this campus follow {$missing->join(', ', ' and ')}, so it can't be left out.",
            ]);
        }
    }
}
