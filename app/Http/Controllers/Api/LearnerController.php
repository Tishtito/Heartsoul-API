<?php

namespace App\Http\Controllers\Api;

use App\Enums\LearnerStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Guardian;
use App\Models\Learner;
use App\Models\School;
use App\Services\AttendanceReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LearnerController extends Controller
{
    public function index(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        $learners = $school->learners()
            ->visibleTo($request->user())
            ->forCampus($request->integer('campus_id') ?: null)
            ->with(['schoolClass.grade:id,name', 'schoolClass.campus:id,name', 'guardians'])
            ->when($request->filled('class_id'), fn ($q) => $q->where('school_class_id', $request->integer('class_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')),
                fn ($q) => $q->where('status', LearnerStatus::Active->value))
            ->when($request->filled('search'), function ($q) use ($request) {
                $raw = trim((string) $request->string('search'));
                $term = '%'.$raw.'%';
                $phone = self::normalisePhone($raw);
                $q->where(fn ($q) => $q->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'like', $term)
                    ->orWhere('admission_no', 'like', $term)
                    ->when(strlen((string) $phone) >= 4, fn ($q) => $q
                        ->orWhereHas('guardians', fn ($g) => $g->where('phone', 'like', '%'.$phone.'%'))));
            })
            ->orderBy('first_name')->orderBy('last_name')
            ->paginate($request->integer('per_page', 50));

        return response()->json($learners);
    }

    public function store(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        $data = $this->validated($request, $school);

        $learner = DB::transaction(function () use ($school, $data) {
            $learner = $school->learners()->create([...$data, 'status' => LearnerStatus::Active->value]);
            $this->syncGuardians($learner, $data['guardians']);

            return $learner;
        });

        AuditLog::record('learner_created', $learner, null, $data);

        return response()->json($learner->load(['schoolClass.grade', 'schoolClass.campus:id,name', 'guardians']), 201);
    }

    public function show(Request $request, Learner $learner, AttendanceReport $report): JsonResponse
    {
        Gate::authorize('manage-campus', [$learner->school_id, $learner->schoolClass?->campus_id]);

        $from = $request->date('from') ?? Carbon::today()->startOfMonth();
        $to = $request->date('to') ?? Carbon::today();

        return response()->json([
            'learner' => $learner->load(['schoolClass.grade', 'schoolClass.campus:id,name', 'guardians', 'school:id,name']),
            'attendance' => $report->learnerHistory($learner, $from, $to),
        ]);
    }

    public function update(Request $request, Learner $learner): JsonResponse
    {
        Gate::authorize('manage-campus', [$learner->school_id, $learner->schoolClass?->campus_id]);

        $data = $this->validated($request, $learner->school, $learner);
        $old = $learner->toArray();

        DB::transaction(function () use ($learner, $data) {
            $learner->update($data);
            $this->syncGuardians($learner, $data['guardians']);
        });

        AuditLog::record('learner_updated', $learner, $old, $data);

        return response()->json($learner->load(['schoolClass.grade', 'schoolClass.campus:id,name', 'guardians']));
    }

    /** Move to another class in the same school, at any campus the user manages; past attendance stays with the learner. */
    public function transfer(Request $request, Learner $learner): JsonResponse
    {
        Gate::authorize('manage-campus', [$learner->school_id, $learner->schoolClass?->campus_id]);

        $data = $request->validate([
            'school_class_id' => ['required', 'integer', $this->classRule($learner->school_id, $request->user())],
        ]);

        $old = $learner->only('school_class_id');
        $learner->update([...$data, 'status' => LearnerStatus::Active->value, 'left_date' => null, 'left_reason' => null]);
        AuditLog::record('learner_transferred', $learner, $old, $data);

        return response()->json($learner->load(['schoolClass.grade', 'schoolClass.campus:id,name']));
    }

    /** The learner left the school; they drop off future registers. */
    public function markLeft(Request $request, Learner $learner): JsonResponse
    {
        Gate::authorize('manage-campus', [$learner->school_id, $learner->schoolClass?->campus_id]);

        $data = $request->validate([
            'left_date' => ['required', 'date'],
            'left_reason' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([LearnerStatus::Left->value, LearnerStatus::Transferred->value])],
        ]);

        $learner->update([...$data, 'status' => $data['status'] ?? LearnerStatus::Left->value]);
        AuditLog::record('learner_left', $learner, null, $data);

        return response()->json($learner);
    }

    /** @param array<int, array<string, mixed>> $guardians */
    public static function syncGuardians(Learner $learner, array $guardians): void
    {
        $sync = [];

        foreach (array_values($guardians) as $i => $g) {
            $phone = self::normalisePhone($g['phone']);
            $guardian = Guardian::firstOrNew(['phone' => $phone, 'name' => $g['name']]);
            $guardian->email = $g['email'] ?? $guardian->email;
            $guardian->save();

            $sync[$guardian->id] = [
                'relationship' => $g['relationship'] ?? null,
                'is_primary' => (bool) ($g['is_primary'] ?? $i === 0),
            ];
        }

        $learner->guardians()->sync($sync);
    }

    private function validated(Request $request, School $school, ?Learner $learner = null): array
    {
        return $request->validate([
            'admission_no' => ['required', 'string', 'max:50',
                Rule::unique('learners', 'admission_no')->where('school_id', $school->id)->ignore($learner?->id)],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'gender' => ['nullable', 'in:male,female'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'school_class_id' => ['required', 'integer', $this->classRule($school->id, $request->user())],
            'guardians' => ['required', 'array', 'min:1', 'max:2'],
            'guardians.*.name' => ['required', 'string', 'max:255'],
            'guardians.*.phone' => ['required', 'string', 'max:30'],
            'guardians.*.email' => ['nullable', 'email', 'max:255'],
            'guardians.*.relationship' => ['nullable', 'string', 'max:30'],
            'guardians.*.is_primary' => ['nullable', 'boolean'],
        ]);
    }
}
