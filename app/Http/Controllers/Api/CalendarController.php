<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\Term;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Academic years, terms and holidays. These decide which days need a register. */
class CalendarController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'academic_years' => AcademicYear::with(['terms' => fn ($q) => $q->orderBy('start_date')])
                ->orderByDesc('start_date')->get(),
            'holidays' => Holiday::with('school:id,name')
                ->when($request->filled('year'), fn ($q) => $q->whereYear('date', $request->integer('year')))
                ->orderBy('date')->get(),
        ]);
    }

    public function storeYear(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'is_current' => ['nullable', 'boolean'],
            'terms' => ['nullable', 'array'],
            'terms.*.name' => ['required', 'string', 'max:50'],
            'terms.*.start_date' => ['required', 'date'],
            'terms.*.end_date' => ['required', 'date', 'after_or_equal:terms.*.start_date'],
        ]);

        $year = DB::transaction(function () use ($data) {
            if (! empty($data['is_current'])) {
                AcademicYear::query()->update(['is_current' => false]);
            }
            $year = AcademicYear::create($data);
            foreach ($data['terms'] ?? [] as $term) {
                $year->terms()->create($term);
            }

            return $year;
        });

        AuditLog::record('academic_year_created', $year, null, $data);

        return response()->json($year->load('terms'), 201);
    }

    public function updateYear(Request $request, AcademicYear $year): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'is_current' => ['nullable', 'boolean'],
        ]);

        // The year's new dates must still contain every one of its terms.
        $start = Carbon::parse($data['start_date'])->toDateString();
        $end = Carbon::parse($data['end_date'])->toDateString();
        $outside = $year->terms()
            ->where(fn ($q) => $q->whereDate('start_date', '<', $start)->orWhereDate('end_date', '>', $end))
            ->orderBy('start_date')->pluck('name');
        if ($outside->isNotEmpty()) {
            throw ValidationException::withMessages([
                'start_date' => 'These terms would fall outside the year: '.$outside->implode(', ').'. Change their dates first.',
            ]);
        }

        $old = $this->yearValues($year);

        DB::transaction(function () use ($year, $data) {
            if (! empty($data['is_current'])) {
                AcademicYear::whereKeyNot($year->id)->update(['is_current' => false]);
            }
            $year->update($data);
        });

        AuditLog::record('academic_year_updated', $year, $old, $this->yearValues($year->refresh()));

        return response()->json($year->load(['terms' => fn ($q) => $q->orderBy('start_date')]));
    }

    public function storeTerm(Request $request, AcademicYear $year): JsonResponse
    {
        $data = $this->validateTerm($request);
        $this->assertTermFits($year, $data);

        $term = $year->terms()->create($data);
        AuditLog::record('term_created', $term, null, $this->termValues($term));

        return response()->json($term, 201);
    }

    public function updateTerm(Request $request, Term $term): JsonResponse
    {
        $data = $this->validateTerm($request);
        $this->assertTermFits($term->academicYear, $data, $term);

        $old = $this->termValues($term);
        $term->update($data);
        AuditLog::record('term_updated', $term, $old, $this->termValues($term->refresh()));

        return response()->json($term);
    }

    private function validateTerm(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);
    }

    /** A term must sit inside its academic year and must not overlap the year's other terms. */
    private function assertTermFits(AcademicYear $year, array $data, ?Term $ignore = null): void
    {
        $start = Carbon::parse($data['start_date'])->toDateString();
        $end = Carbon::parse($data['end_date'])->toDateString();

        if ($start < $year->start_date->toDateString() || $end > $year->end_date->toDateString()) {
            throw ValidationException::withMessages([
                'start_date' => "The term must fall within {$year->name} ({$year->start_date->format('d/m/Y')} – {$year->end_date->format('d/m/Y')}).",
            ]);
        }

        $clash = $year->terms()
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore->id))
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->first();
        if ($clash) {
            throw ValidationException::withMessages([
                'start_date' => "The dates overlap {$clash->name} ({$clash->start_date->format('d/m/Y')} – {$clash->end_date->format('d/m/Y')}).",
            ]);
        }
    }

    private function yearValues(AcademicYear $year): array
    {
        return [
            'name' => $year->name,
            'start_date' => $year->start_date?->toDateString(),
            'end_date' => $year->end_date?->toDateString(),
            'is_current' => (bool) $year->is_current,
        ];
    }

    private function termValues(Term $term): array
    {
        return [
            'academic_year_id' => $term->academic_year_id,
            'name' => $term->name,
            'start_date' => $term->start_date?->toDateString(),
            'end_date' => $term->end_date?->toDateString(),
        ];
    }

    public function destroyTerm(Term $term): JsonResponse
    {
        AuditLog::record('term_deleted', $term, $this->termValues($term));
        $term->delete();

        return response()->json(['message' => 'Term removed.']);
    }

    /** Super Admins add holidays for all schools; Admins for their own schools. */
    public function storeHoliday(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'name' => ['required', 'string', 'max:100'],
            'school_id' => ['nullable', 'integer', 'exists:schools,id'],
        ]);

        $user = $request->user();
        if (empty($data['school_id'])) {
            abort_unless($user->isSuperAdmin(), 403, 'Only a Super Admin can add a holiday for all schools.');
        } else {
            Gate::authorize('manage-school', (int) $data['school_id']);
        }

        $holiday = Holiday::create($data);
        AuditLog::record('holiday_created', $holiday, null, $data);

        return response()->json($holiday, 201);
    }

    public function destroyHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        if ($holiday->school_id) {
            Gate::authorize('manage-school', $holiday->school_id);
        } else {
            abort_unless($request->user()->isSuperAdmin(), 403);
        }

        $holiday->delete();

        return response()->json(['message' => 'Holiday removed.']);
    }
}
