<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\School;
use App\Models\Term;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;

/** Decides which days are school days and whether a register may be taken for a date. */
class SchoolCalendar
{
    /**
     * School days between two dates (inclusive), as Y-m-d strings.
     *
     * @return array<int, string>
     */
    public function schoolDaysBetween(int $schoolId, CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = CarbonImmutable::parse($to)->startOfDay();

        if ($to->lt($from)) {
            return [];
        }

        $holidays = Holiday::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($q) => $q->whereNull('school_id')->orWhere('school_id', $schoolId))
            ->pluck('date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->flip();

        // When terms are set up, only days inside a term count. With no terms, every weekday counts.
        $terms = Term::query()
            ->where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $from->toDateString())
            ->get(['start_date', 'end_date']);
        $useTerms = Term::query()->exists();

        $weekDays = config('attendance.school_week_days', [1, 2, 3, 4, 5]);
        $days = [];

        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();

            if (! in_array($day->dayOfWeekIso, $weekDays, true) || isset($holidays[$date])) {
                continue;
            }

            if ($useTerms && ! $terms->contains(fn ($t) => $date >= $t->start_date->toDateString() && $date <= $t->end_date->toDateString())) {
                continue;
            }

            $days[] = $date;
        }

        return $days;
    }

    public function isSchoolDay(int $schoolId, CarbonInterface $date): bool
    {
        return $this->schoolDaysBetween($schoolId, $date, $date) !== [];
    }

    /** Returns why a register can't be opened for this date, or null when it can. */
    public function registerDateError(School $school, CarbonInterface $date): ?string
    {
        $date = CarbonImmutable::parse($date)->startOfDay();
        $today = CarbonImmutable::today();

        if ($date->gt($today)) {
            return 'A register cannot be taken for a future date.';
        }

        if (! $this->isSchoolDay($school->id, $date)) {
            return $date->format('l j F Y').' is not a school day.';
        }

        if ($school->backfill_limit_days !== null && $date->lt($today->subDays($school->backfill_limit_days))) {
            return "Registers can only be filled in up to {$school->backfill_limit_days} day(s) back at this school.";
        }

        return null;
    }
}
