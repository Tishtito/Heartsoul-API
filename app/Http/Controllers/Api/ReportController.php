<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Learner;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\AttendanceReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Attendance reports. Every report takes `from` and `to` (Y-m-d).
 * The weekly report is a one-week range, the monthly report a one-month range.
 * Add `format=csv` to download a spreadsheet that opens in Excel.
 */
class ReportController extends Controller
{
    public function __construct(private AttendanceReport $report)
    {
    }

    public function classReport(Request $request, SchoolClass $class): JsonResponse|StreamedResponse
    {
        Gate::authorize('view-class', $class);
        [$from, $to] = $this->range($request);

        $data = $this->report->classGrid($class, $from, $to);

        if ($request->input('format') === 'csv') {
            $header = ['Adm No', 'Learner', ...array_map(fn ($d) => CarbonImmutable::parse($d)->format('D d/m'), $data['school_days']),
                'Present', 'Absent', 'Excused', 'Days recorded', 'Rate %'];

            $rows = collect($data['learners'])->map(fn ($l) => [
                $l['admission_no'], $l['name'],
                ...array_map(fn ($d) => $l['days'][$d] ?? '', $data['school_days']),
                $l['present'], $l['absent'], $l['excused'], $l['recorded'], $l['rate'],
            ]);

            return $this->csv("attendance-{$data['class']['name']}-{$data['from']}-to-{$data['to']}", $header, $rows->all(), [
                [$data['class']['school'].' - '.$data['class']['name']],
                ['Period', $data['from'].' to '.$data['to']],
                ['P = Present, A = Absent, E = Excused'],
                [],
            ]);
        }

        return response()->json($data);
    }

    public function schoolReport(Request $request, School $school): JsonResponse|StreamedResponse
    {
        Gate::authorize('manage-school', $school);
        [$from, $to] = $this->range($request);

        $data = $this->report->schoolSummary($school, $from, $to);

        if ($request->input('format') === 'csv') {
            $rows = collect($data['classes'])->map(fn ($c) => [
                $c['class'], $c['class_teacher'], $c['learners'], $c['present'], $c['absent'], $c['excused'], $c['rate'],
                $c['registers_signed'].' / '.$c['registers_expected'],
            ]);

            return $this->csv("school-summary-{$school->code}-{$data['from']}-to-{$data['to']}",
                ['Class', 'Class teacher', 'Learners', 'Present', 'Absent', 'Excused', 'Rate %', 'Registers signed'],
                $rows->all(),
                [[$school->name.' - attendance summary'], ['Period', $data['from'].' to '.$data['to']], []]);
        }

        return response()->json($data);
    }

    public function frequentAbsence(Request $request, School $school): JsonResponse|StreamedResponse
    {
        Gate::authorize('manage-school', $school);
        [$from, $to] = $this->range($request);
        $threshold = $request->integer('threshold', config('attendance.chronic_absence_threshold'));

        $data = $this->report->frequentAbsence($school, $from, $to, $threshold);

        if ($request->input('format') === 'csv') {
            $rows = collect($data['learners'])->map(fn ($l) => [
                $l['admission_no'], $l['name'], $l['class'], $l['present'], $l['absent'], $l['excused'], $l['rate'],
            ]);

            return $this->csv("frequent-absence-{$school->code}-{$data['from']}-to-{$data['to']}",
                ['Adm No', 'Learner', 'Class', 'Present', 'Absent', 'Excused', 'Rate %'],
                $rows->all(),
                [[$school->name." - learners below {$threshold}% attendance"], ['Period', $data['from'].' to '.$data['to']], []]);
        }

        return response()->json($data);
    }

    public function learnerReport(Request $request, Learner $learner): JsonResponse
    {
        Gate::authorize('manage-school', $learner->school_id);
        [$from, $to] = $this->range($request);

        return response()->json($this->report->learnerHistory($learner, $from, $to));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(Request $request): array
    {
        $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $from = CarbonImmutable::parse($request->input('from'));
        $to = CarbonImmutable::parse($request->input('to'));

        abort_if($from->diffInDays($to) > 366, 422, 'Choose a period of one year or less.');

        return [$from, $to];
    }

    private function csv(string $name, array $header, array $rows, array $preamble = []): StreamedResponse
    {
        $filename = Str::slug($name).'.csv';

        return response()->streamDownload(function () use ($header, $rows, $preamble) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
            foreach ([...$preamble, $header, ...$rows] as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
