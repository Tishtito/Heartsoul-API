<?php

namespace App\Http\Controllers\Api;

use App\Enums\LearnerStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ImportBatch;
use App\Models\Learner;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bulk upload of teachers and learners from a CSV file (Excel: File > Save As > CSV UTF-8).
 * Send `dry_run=1` first to see which rows are valid; then send again without it to import the valid rows.
 */
class ImportController extends Controller
{
    public const COLUMNS = [
        'learners' => ['admission_no', 'first_name', 'last_name', 'gender', 'date_of_birth', 'grade', 'stream',
            'guardian_name', 'relationship', 'guardian_phone', 'guardian_email'],
        'teachers' => ['staff_no', 'first_name', 'last_name', 'gender', 'phone', 'email', 'grade', 'stream'],
    ];

    private const EXAMPLES = [
        'learners' => ['ADM001', 'Amani', 'Wanjiru', 'female', '2019-03-14', 'PP2', 'Blue', 'Grace Wanjiru', 'Mother', '0712345678', 'grace@example.com'],
        'teachers' => ['TSC1001', 'Peter', 'Otieno', 'male', '0722000111', 'peter.otieno@example.com', 'Grade 4', 'East'],
    ];

    public function template(string $type): StreamedResponse
    {
        abort_unless(isset(self::COLUMNS[$type]), 404);

        return response()->streamDownload(function () use ($type) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::COLUMNS[$type]);
            fputcsv($out, self::EXAMPLES[$type]);
            fclose($out);
        }, "{$type}-template.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function history(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        return response()->json(
            ImportBatch::where('school_id', $school->id)->visibleTo($request->user())
                ->forCampus($request->integer('campus_id') ?: null)
                ->with(['uploader:id,name', 'campus:id,name'])->latest()->limit(50)->get()
        );
    }

    public function store(Request $request, School $school, string $type): JsonResponse
    {
        Gate::authorize('access-school', $school);
        abort_unless(isset(self::COLUMNS[$type]), 404);

        $data = $request->validate([
            'campus_id' => $this->campusRules($school, $request->user()),
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $rows = $this->readCsv($request->file('file')->getRealPath(), self::COLUMNS[$type]);
        // One file is for one campus; null when the school has none.
        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : null;
        $classes = $this->classLookup($school, $campusId);

        [$valid, $errors] = $type === 'learners'
            ? $this->checkLearners($rows, $school, $campusId, $classes)
            : $this->checkTeachers($rows, $school, $campusId, $classes);

        $result = [
            'total_rows' => $rows->count(),
            'valid_rows' => count($valid),
            'failed_rows' => count($errors),
            'errors' => $errors,
        ];

        if ($request->boolean('dry_run')) {
            return response()->json([...$result, 'dry_run' => true]);
        }

        $credentials = DB::transaction(fn () => $type === 'learners'
            ? $this->importLearners($valid, $school)
            : $this->importTeachers($valid, $school, $campusId));

        $batch = ImportBatch::create([
            'type' => $type,
            'school_id' => $school->id,
            'campus_id' => $campusId,
            'uploaded_by' => $request->user()->id,
            'file_name' => $request->file('file')->getClientOriginalName(),
            'total_rows' => $result['total_rows'],
            'success_rows' => $result['valid_rows'],
            'failed_rows' => $result['failed_rows'],
            'errors' => $errors,
        ]);

        AuditLog::record("import_{$type}", $batch, null, ['rows' => $result['valid_rows']]);

        return response()->json([...$result, 'batch_id' => $batch->id, 'credentials' => $credentials]);
    }

    /** @return Collection<int, array<string, string>> rows keyed by column, with `_line` = row number in the file */
    private function readCsv(string $path, array $columns): Collection
    {
        $handle = fopen($path, 'r');
        $header = null;
        $rows = collect();
        $line = 0;

        while (($cells = fgetcsv($handle)) !== false) {
            $line++;
            if ($header === null) {
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]);
                $header = array_map(fn ($h) => str_replace([' ', '-'], '_', strtolower(trim((string) $h))), $cells);

                continue;
            }
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }

            $row = ['_line' => $line];
            foreach ($columns as $col) {
                $index = array_search($col, $header, true);
                $row[$col] = $index === false ? '' : trim((string) ($cells[$index] ?? ''));
            }
            $rows->push($row);
        }

        fclose($handle);

        return $rows;
    }

    /** "grade|stream" (lower case) => class id, for the active classes of this school (or campus). */
    private function classLookup(School $school, ?int $campusId): array
    {
        return SchoolClass::where('school_id', $school->id)->where('campus_id', $campusId)->where('is_active', true)->with('grade')->get()
            ->mapWithKeys(fn ($c) => [strtolower(trim($c->grade->name)).'|'.strtolower(trim((string) $c->stream)) => $c->id])
            ->all();
    }

    private function findClass(array $classes, string $grade, string $stream): ?int
    {
        return $classes[strtolower($grade).'|'.strtolower($stream)] ?? null;
    }

    private function parseDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date->toDateString();
                }
            } catch (\Throwable) {
                // try the next format
            }
        }

        return 'invalid';
    }

    private function checkLearners(Collection $rows, School $school, ?int $campusId, array $classes): array
    {
        $valid = [];
        $errors = [];
        $seen = [];
        $place = $campusId ? 'at this campus' : 'in this school';

        foreach ($rows as $row) {
            $row['gender'] = strtolower($row['gender']);
            $row['date_of_birth'] = $this->parseDate($row['date_of_birth']);
            $row['guardian_phone'] = self::normalisePhone($row['guardian_phone']) ?? '';

            $v = Validator::make($row, [
                'admission_no' => ['required', 'max:50'],
                'first_name' => ['required', 'max:100'],
                'last_name' => ['required', 'max:100'],
                'gender' => ['nullable', 'in:male,female'],
                'date_of_birth' => ['nullable', 'date'],
                'grade' => ['required'],
                'guardian_name' => ['required', 'max:255'],
                'guardian_phone' => ['required', 'digits_between:9,15'],
                'guardian_email' => ['nullable', 'email'],
            ], ['date_of_birth.date' => 'Date of birth must look like 2019-03-14 or 14/03/2019.']);

            $messages = $v->errors()->all();
            $classId = $this->findClass($classes, $row['grade'], $row['stream']);
            if ($row['grade'] !== '' && ! $classId) {
                $messages[] = "No class \"{$row['grade']} {$row['stream']}\" exists {$place}. Create it first.";
            }
            if (isset($seen[strtolower($row['admission_no'])])) {
                $messages[] = 'Admission number appears more than once in the file.';
            }
            // Re-uploading updates the learner, so a file for one campus must not reach another's.
            if ($campusId) {
                $existing = Learner::with('schoolClass')->where('school_id', $school->id)
                    ->where('admission_no', $row['admission_no'])->first();
                if ($existing && $existing->schoolClass?->campus_id !== $campusId) {
                    $messages[] = 'Admission number belongs to a learner at another campus. Move the learner first.';
                }
            }
            $seen[strtolower($row['admission_no'])] = true;

            if ($messages) {
                $errors[] = ['line' => $row['_line'], 'reference' => $row['admission_no'], 'messages' => $messages];
            } else {
                $valid[] = [...$row, 'school_class_id' => $classId];
            }
        }

        return [$valid, $errors];
    }

    private function checkTeachers(Collection $rows, School $school, ?int $campusId, array $classes): array
    {
        $valid = [];
        $errors = [];
        $seen = [];
        $place = $campusId ? 'at this campus' : 'in this school';

        foreach ($rows as $row) {
            $row['gender'] = strtolower($row['gender']);
            $row['phone'] = self::normalisePhone($row['phone']) ?? '';
            $row['email'] = strtolower($row['email']);

            // An existing teacher (same staff number) may keep their own email/phone.
            $existing = Teacher::where('school_id', $school->id)->where('staff_no', $row['staff_no'])->first();

            $v = Validator::make($row, [
                'staff_no' => ['required', 'max:50'],
                'first_name' => ['required', 'max:100'],
                'last_name' => ['required', 'max:100'],
                'gender' => ['nullable', 'in:male,female'],
                'email' => ['nullable', 'required_without:phone', 'email', Rule::unique('users', 'email')->ignore($existing?->user_id)],
                'phone' => ['nullable', 'required_without:email', 'digits_between:9,15', Rule::unique('users', 'phone')->ignore($existing?->user_id)],
            ]);

            $messages = $v->errors()->all();
            $classId = null;
            if ($row['grade'] !== '') {
                $classId = $this->findClass($classes, $row['grade'], $row['stream']);
                if (! $classId) {
                    $messages[] = "No class \"{$row['grade']} {$row['stream']}\" exists {$place}.";
                }
            }
            if (isset($seen[strtolower($row['staff_no'])])) {
                $messages[] = 'Staff number appears more than once in the file.';
            }
            if ($existing && $existing->campus_id !== $campusId) {
                $messages[] = 'Staff number belongs to a teacher at another campus. Move the teacher first.';
            }
            $seen[strtolower($row['staff_no'])] = true;

            if ($messages) {
                $errors[] = ['line' => $row['_line'], 'reference' => $row['staff_no'], 'messages' => $messages];
            } else {
                $valid[] = [...$row, 'class_id' => $classId, 'teacher_id' => $existing?->id];
            }
        }

        return [$valid, $errors];
    }

    /** Re-uploading an existing admission number updates that learner instead of duplicating them. */
    private function importLearners(array $rows, School $school): array
    {
        foreach ($rows as $row) {
            $learner = Learner::updateOrCreate(
                ['school_id' => $school->id, 'admission_no' => $row['admission_no']],
                [
                    'first_name' => $row['first_name'],
                    'last_name' => $row['last_name'],
                    'gender' => $row['gender'] ?: null,
                    'date_of_birth' => $row['date_of_birth'],
                    'school_class_id' => $row['school_class_id'],
                    'status' => LearnerStatus::Active->value,
                ],
            );

            LearnerController::syncGuardians($learner, [[
                'name' => $row['guardian_name'],
                'phone' => $row['guardian_phone'],
                'email' => $row['guardian_email'] ?: null,
                'relationship' => $row['relationship'] ?: null,
                'is_primary' => true,
            ]]);
        }

        return [];
    }

    /**
     * New teachers get a temporary password, returned once so the Admin can share it,
     * and emailed to them (queued, sent only after the import commits) when they have an email address.
     */
    private function importTeachers(array $rows, School $school, ?int $campusId): array
    {
        $credentials = [];

        foreach ($rows as $row) {
            $name = trim($row['first_name'].' '.$row['last_name']);
            $contact = [
                'name' => $name,
                'email' => $row['email'] ?: null,
                'phone' => $row['phone'] ?: null,
            ];

            if ($row['teacher_id']) {
                $teacher = Teacher::with('user')->find($row['teacher_id']);
                $teacher->user->update($contact);
                $teacher->update(['gender' => $row['gender'] ?: null]);
            } else {
                $password = $this->temporaryPassword();
                $user = User::create([...$contact, 'role' => UserRole::Teacher->value,
                    'password' => $password, 'must_change_password' => true]);
                $teacher = Teacher::create([
                    'user_id' => $user->id,
                    'school_id' => $school->id,
                    'campus_id' => $campusId,
                    'staff_no' => $row['staff_no'],
                    'gender' => $row['gender'] ?: null,
                ]);
                $credentials[] = [
                    'staff_no' => $row['staff_no'],
                    'name' => $name,
                    'login' => $user->email ?? $user->phone,
                    'temporary_password' => $password,
                    'invitation_emailed' => TeacherController::sendInvitation($user, $password),
                ];
            }

            if ($row['class_id']) {
                TeacherController::assignToClass($teacher, (int) $row['class_id']);
            }
        }

        return $credentials;
    }
}
