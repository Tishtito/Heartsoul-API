<?php

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceStatus;
use App\Enums\LearnerStatus;
use App\Enums\RegisterStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Register;
use App\Models\SchoolClass;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegisterController extends Controller
{
    public function __construct(private SchoolCalendar $calendar)
    {
    }

    /** Teacher: the classes I lead, with today's register status. */
    public function myClasses(Request $request): JsonResponse
    {
        $teacher = $request->user()->teacher;
        abort_unless($teacher, 404, 'No teacher profile is linked to this account.');

        $today = CarbonImmutable::today()->toDateString();

        $classes = $teacher->classes()
            ->where('is_active', true)
            ->with(['grade', 'school:id,name,logo_path', 'campus:id,name', 'registers' => fn ($q) => $q->whereDate('date', $today)])
            ->withCount(['learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value)])
            ->get()
            ->map(fn (SchoolClass $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'school' => $c->school->only(['id', 'name', 'logo_url']),
                'campus' => $c->campus?->only(['id', 'name']),
                'learner_count' => $c->learner_count,
                'today' => [
                    'date' => $today,
                    'is_school_day' => $this->calendar->isSchoolDay($c->school_id, CarbonImmutable::today()),
                    'status' => $c->registers->first()?->status->value ?? 'not_started',
                ],
            ]);

        return response()->json($classes);
    }

    /** Open the register of a class for a date (default today). */
    public function show(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('view-class', $class);

        return response()->json($this->payload($request, $class, $this->date($request)));
    }

    /** Teacher: save the register as a draft. */
    public function save(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('take-register', $class);

        $date = $this->date($request);
        $this->saveEntries($request, $class, $date);

        return response()->json($this->payload($request, $class, $date));
    }

    /** Teacher: save (optional entries) and sign the register, which locks it. */
    public function sign(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('take-register', $class);

        $date = $this->date($request);
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm the register is correct.']);

        DB::transaction(function () use ($request, $class, $date) {
            $register = $request->has('entries')
                ? $this->saveEntries($request, $class, $date)
                : Register::where('school_class_id', $class->id)->whereDate('date', $date)->first();

            if (! $register) {
                throw ValidationException::withMessages(['entries' => 'Mark the register before signing it.']);
            }

            $missing = $class->activeLearners()
                ->whereNotIn('id', $register->entries()->pluck('learner_id'))
                ->count();

            if ($missing > 0) {
                throw ValidationException::withMessages(['entries' => "{$missing} learner(s) have not been marked yet."]);
            }

            $register->update([
                'status' => RegisterStatus::Signed->value,
                'signed_by' => $request->user()->id,
                'signed_at' => now(),
            ]);

            AuditLog::record('register_signed', $register, null, ['date' => $date->toDateString(), 'class_id' => $class->id]);
        });

        return response()->json($this->payload($request, $class, $date));
    }

    /** Admin: reopen a signed register so the teacher can correct it. */
    public function unlock(Request $request, Register $register): JsonResponse
    {
        $register->load('schoolClass');
        Gate::authorize('manage-campus', [$register->schoolClass->school_id, $register->schoolClass->campus_id]);

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        if (! $register->isSigned()) {
            throw ValidationException::withMessages(['reason' => 'This register is not signed.']);
        }

        $register->update([
            'status' => RegisterStatus::Draft->value,
            'unlocked_by' => $request->user()->id,
            'unlocked_at' => now(),
            'unlock_reason' => $data['reason'],
        ]);

        AuditLog::record('register_unlocked', $register, ['status' => 'signed'], ['status' => 'draft', 'reason' => $data['reason']]);

        return response()->json($register);
    }

    private function date(Request $request): CarbonImmutable
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        return $request->filled('date')
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $request->input('date'))->startOfDay()
            : CarbonImmutable::today();
    }

    private function saveEntries(Request $request, SchoolClass $class, CarbonImmutable $date): Register
    {
        if ($error = $this->calendar->registerDateError($class->school, $date)) {
            throw ValidationException::withMessages(['date' => $error]);
        }

        $learnerIds = $class->activeLearners()->pluck('id')->all();

        $data = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.learner_id' => ['required', 'integer', Rule::in($learnerIds)],
            'entries.*.status' => ['required', Rule::enum(AttendanceStatus::class)],
            'entries.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        return DB::transaction(function () use ($class, $date, $data) {
            $register = Register::firstOrCreate(
                ['school_class_id' => $class->id, 'date' => $date->toDateString()],
                ['status' => RegisterStatus::Draft->value],
            );

            if ($register->isSigned()) {
                throw ValidationException::withMessages(['entries' => 'This register is signed and locked. Ask an administrator to unlock it.']);
            }

            $existing = $register->entries()->get()->keyBy('learner_id');
            $changes = [];

            foreach ($data['entries'] as $row) {
                $status = $row['status'];
                $reason = $status === AttendanceStatus::Present->value ? null : ($row['reason'] ?? null);
                $before = $existing->get($row['learner_id']);

                if ($before && $before->status->value === $status && $before->reason === $reason) {
                    continue;
                }

                $register->entries()->updateOrCreate(
                    ['learner_id' => $row['learner_id']],
                    ['status' => $status, 'reason' => $reason],
                );

                if ($before) {
                    $changes[] = ['learner_id' => $row['learner_id'], 'from' => $before->status->value, 'to' => $status];
                }
            }

            // Changes to an existing register (after a first save or an unlock) are audited per learner.
            if ($changes) {
                AuditLog::record('register_entries_changed', $register, null, ['changes' => $changes]);
            }

            return $register;
        });
    }

    private function payload(Request $request, SchoolClass $class, CarbonImmutable $date): array
    {
        $class->load(['grade', 'school', 'campus:id,name', 'classTeacher.user:id,name']);

        $register = Register::with('signer:id,name')
            ->where('school_class_id', $class->id)
            ->whereDate('date', $date->toDateString())
            ->first();
        $entries = $register ? $register->entries()->get()->keyBy('learner_id') : collect();

        // A signed register shows the learners it was signed with; an open one shows today's class list.
        $learners = $register?->isSigned()
            ? $class->learners()->whereIn('id', $entries->keys())->with('guardians')->orderBy('first_name')->orderBy('last_name')->get()
            : $class->activeLearners()->with('guardians')->get();

        $dateError = $this->calendar->registerDateError($class->school, $date);
        $user = $request->user();

        return [
            'class' => ['id' => $class->id, 'name' => $class->name, 'school' => $class->school->name,
                'campus' => $class->campus?->name,
                'class_teacher' => $class->classTeacher?->user?->name],
            'date' => $date->toDateString(),
            'date_error' => $register ? null : $dateError,
            'register' => $register ? [
                'id' => $register->id,
                'status' => $register->status->value,
                'signed_by' => $register->signer?->name,
                'signed_at' => $register->signed_at,
                'unlock_reason' => $register->unlock_reason,
            ] : null,
            'can_edit' => Gate::forUser($user)->allows('take-register', $class)
                && ! $register?->isSigned()
                && $dateError === null,
            'learners' => $learners->map(function ($l) use ($entries) {
                $entry = $entries->get($l->id);
                $guardian = $l->guardians->sortByDesc('pivot.is_primary')->first();

                return [
                    'id' => $l->id,
                    'name' => $l->full_name,
                    'admission_no' => $l->admission_no,
                    'gender' => $l->gender,
                    'status' => $entry?->status->value,
                    'reason' => $entry?->reason,
                    'guardian' => $guardian ? ['name' => $guardian->name, 'phone' => $guardian->phone,
                        'relationship' => $guardian->pivot->relationship] : null,
                ];
            })->values(),
            'summary' => [
                'present' => $entries->filter(fn ($e) => $e->status === AttendanceStatus::Present)->count(),
                'absent' => $entries->filter(fn ($e) => $e->status === AttendanceStatus::Absent)->count(),
                'excused' => $entries->filter(fn ($e) => $e->status === AttendanceStatus::Excused)->count(),
                'total' => $learners->count(),
            ],
        ];
    }
}
