<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Enums\LearnerStatus;
use App\Enums\RegisterStatus;
use App\Models\AttendanceEntry;
use App\Models\Learner;
use App\Models\Register;
use App\Models\School;
use App\Models\SchoolClass;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Builds attendance figures.
 * Attendance rate = days present / days with a register for that learner x 100.
 * Excused days count against the rate but are reported in their own column.
 */
class AttendanceReport
{
    public function __construct(private SchoolCalendar $calendar)
    {
    }

    public static function rate(int $present, int $recorded): ?float
    {
        return $recorded > 0 ? round($present / $recorded * 100, 1) : null;
    }

    /** One class over a date range: a row per learner, a column per school day. */
    public function classGrid(SchoolClass $class, CarbonInterface $from, CarbonInterface $to): array
    {
        $class->loadMissing(['grade', 'school', 'campus:id,name', 'classTeacher.user']);
        $from = CarbonImmutable::parse($from);
        $to = CarbonImmutable::parse($to);

        $days = $this->calendar->schoolDaysBetween($class->school_id, $from, $to);

        $registers = Register::query()
            ->where('school_class_id', $class->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'date', 'status']);
        $registerDates = $registers->mapWithKeys(fn ($r) => [$r->id => $r->date->toDateString()]);

        $entries = AttendanceEntry::query()
            ->whereIn('register_id', $registers->pluck('id'))
            ->get(['register_id', 'learner_id', 'status']);

        // Current learners, plus anyone who has entries in the period (e.g. left mid-month).
        $learners = Learner::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('school_class_id', $class->id)->where('status', LearnerStatus::Active->value))
                ->orWhereIn('id', $entries->pluck('learner_id')->unique()))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'admission_no', 'status']);

        $byLearner = $entries->groupBy('learner_id');
        $totals = ['present' => 0, 'absent' => 0, 'excused' => 0, 'recorded' => 0];

        $rows = $learners->map(function (Learner $learner) use ($byLearner, $registerDates, &$totals) {
            $statuses = [];
            $counts = ['present' => 0, 'absent' => 0, 'excused' => 0];

            foreach ($byLearner->get($learner->id, collect()) as $entry) {
                $statuses[$registerDates[$entry->register_id]] = $entry->status->code();
                $counts[$entry->status->value]++;
            }

            $recorded = array_sum($counts);
            foreach ($counts as $k => $v) {
                $totals[$k] += $v;
            }
            $totals['recorded'] += $recorded;

            return [
                'learner_id' => $learner->id,
                'admission_no' => $learner->admission_no,
                'name' => $learner->full_name,
                'status' => $learner->status->value,
                'days' => $statuses,
                ...$counts,
                'recorded' => $recorded,
                'rate' => self::rate($counts['present'], $recorded),
            ];
        })->values();

        return [
            'class' => [
                'id' => $class->id,
                'name' => $class->name,
                'school' => $class->school->name,
                'campus' => $class->campus?->name,
                'class_teacher' => $class->classTeacher?->user?->name,
            ],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'school_days' => $days,
            'registers' => $registers->map(fn ($r) => [
                'date' => $r->date->toDateString(),
                'status' => $r->status->value,
            ])->values(),
            'learners' => $rows,
            'totals' => [...$totals, 'rate' => self::rate($totals['present'], $totals['recorded'])],
        ];
    }

    /** A school over a date range: a row per class in the given query (see School::classesFor). */
    public function schoolSummary(School $school, HasMany $classQuery, CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::parse($from);
        $to = CarbonImmutable::parse($to);
        $days = $this->calendar->schoolDaysBetween($school->id, $from, $to);

        $classes = $classQuery->where('is_active', true)
            ->with(['campus:id,name', 'grade', 'classTeacher.user'])
            ->withCount(['learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value)])
            ->get();

        $stats = AttendanceEntry::query()
            ->join('registers', 'registers.id', '=', 'attendance_entries.register_id')
            ->whereIn('registers.school_class_id', $classes->pluck('id'))
            ->whereBetween('registers.date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('registers.school_class_id as class_id, attendance_entries.status, count(*) as total')
            ->groupBy('registers.school_class_id', 'attendance_entries.status')
            ->get()
            ->groupBy('class_id');

        $signed = Register::query()
            ->whereIn('school_class_id', $classes->pluck('id'))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where('status', RegisterStatus::Signed->value)
            ->selectRaw('school_class_id, count(*) as total')
            ->groupBy('school_class_id')
            ->pluck('total', 'school_class_id');

        $totals = ['present' => 0, 'absent' => 0, 'excused' => 0, 'recorded' => 0];

        $rows = $classes->sortBy(fn ($c) => [$c->campus?->name, $c->grade->sort_order, $c->stream])->map(function (SchoolClass $class) use ($stats, $signed, $days, &$totals) {
            $counts = ['present' => 0, 'absent' => 0, 'excused' => 0];
            foreach ($stats->get($class->id, collect()) as $row) {
                $status = $row->status instanceof AttendanceStatus ? $row->status->value : $row->status;
                $counts[$status] = (int) $row->total;
            }
            $recorded = array_sum($counts);
            foreach ($counts as $k => $v) {
                $totals[$k] += $v;
            }
            $totals['recorded'] += $recorded;

            return [
                'class_id' => $class->id,
                'class' => $class->name,
                'campus' => $class->campus?->name,
                'grade_order' => $class->grade->sort_order,
                'class_teacher' => $class->classTeacher?->user?->name,
                'learners' => $class->learner_count,
                ...$counts,
                'rate' => self::rate($counts['present'], $recorded),
                'registers_signed' => (int) ($signed[$class->id] ?? 0),
                'registers_expected' => count($days),
            ];
        })->values();

        return [
            'school' => ['id' => $school->id, 'name' => $school->name],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'school_days' => count($days),
            'classes' => $rows,
            'totals' => [...$totals, 'rate' => self::rate($totals['present'], $totals['recorded'])],
        ];
    }

    /** One learner's attendance, day by day. */
    public function learnerHistory(Learner $learner, CarbonInterface $from, CarbonInterface $to): array
    {
        $entries = AttendanceEntry::query()
            ->join('registers', 'registers.id', '=', 'attendance_entries.register_id')
            ->where('attendance_entries.learner_id', $learner->id)
            ->whereBetween('registers.date', [CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString()])
            ->orderByDesc('registers.date')
            ->get(['registers.date', 'attendance_entries.status', 'attendance_entries.reason']);

        $counts = ['present' => 0, 'absent' => 0, 'excused' => 0];
        foreach ($entries as $e) {
            $counts[$e->status->value]++;
        }
        $recorded = array_sum($counts);

        return [
            'learner' => [
                'id' => $learner->id,
                'name' => $learner->full_name,
                'admission_no' => $learner->admission_no,
            ],
            'from' => CarbonImmutable::parse($from)->toDateString(),
            'to' => CarbonImmutable::parse($to)->toDateString(),
            'entries' => $entries->map(fn ($e) => [
                'date' => CarbonImmutable::parse($e->date)->toDateString(),
                'status' => $e->status->value,
                'reason' => $e->reason,
            ])->values(),
            ...$counts,
            'recorded' => $recorded,
            'rate' => self::rate($counts['present'], $recorded),
        ];
    }

    /** Learners in a school whose rate is below the threshold for the period. */
    public function frequentAbsence(School $school, HasMany $classQuery, CarbonInterface $from, CarbonInterface $to, int $threshold): array
    {
        $list = [];

        foreach ($classQuery->where('is_active', true)->with(['campus:id,name', 'grade'])->get() as $class) {
            foreach ($this->classGrid($class, $from, $to)['learners'] as $row) {
                if ($row['rate'] !== null && $row['rate'] < $threshold) {
                    $list[] = [...$row, 'class' => $class->name, 'campus' => $class->campus?->name, 'days' => null];
                }
            }
        }

        usort($list, fn ($a, $b) => $a['rate'] <=> $b['rate']);

        return [
            'school' => ['id' => $school->id, 'name' => $school->name],
            'from' => CarbonImmutable::parse($from)->toDateString(),
            'to' => CarbonImmutable::parse($to)->toDateString(),
            'threshold' => $threshold,
            'learners' => $list,
        ];
    }

    /** Today's register status for every class in a school. */
    public function today(School $school, HasMany $classQuery): array
    {
        $today = CarbonImmutable::today()->toDateString();

        $classes = $classQuery->where('is_active', true)
            ->with(['campus:id,name', 'grade', 'classTeacher.user'])
            ->withCount(['learners as learner_count' => fn ($q) => $q->where('status', LearnerStatus::Active->value)])
            ->get();

        $registers = Register::query()
            ->whereIn('school_class_id', $classes->pluck('id'))
            ->whereDate('date', $today)
            ->withCount([
                'entries as present_count' => fn ($q) => $q->where('status', AttendanceStatus::Present->value),
                'entries as absent_count' => fn ($q) => $q->where('status', AttendanceStatus::Absent->value),
                'entries as excused_count' => fn ($q) => $q->where('status', AttendanceStatus::Excused->value),
            ])
            ->get()
            ->keyBy('school_class_id');

        return [
            'date' => $today,
            'is_school_day' => $this->calendar->isSchoolDay($school->id, CarbonImmutable::today()),
            'classes' => $classes->sortBy(fn ($c) => [$c->campus?->name, $c->grade->sort_order, $c->stream])->map(function ($class) use ($registers) {
                $r = $registers->get($class->id);

                return [
                    'class_id' => $class->id,
                    'class' => $class->name,
                    'campus' => $class->campus?->name,
                    'class_teacher' => $class->classTeacher?->user?->name,
                    'class_teacher_phone' => $class->classTeacher?->user?->phone,
                    'learners' => $class->learner_count,
                    'register_status' => $r?->status->value ?? 'not_started',
                    'register_id' => $r?->id,
                    'signed_at' => $r?->signed_at,
                    'present' => $r?->present_count ?? 0,
                    'absent' => $r?->absent_count ?? 0,
                    'excused' => $r?->excused_count ?? 0,
                ];
            })->values(),
        ];
    }
}
