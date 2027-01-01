<?php

namespace Database\Seeders;

use App\Enums\AttendanceStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\Campus;
use App\Models\Curriculum;
use App\Models\Grade;
use App\Models\Guardian;
use App\Models\Level;
use App\Models\Register;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\User;
use App\Services\SchoolCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Sample data for local development only (runs when APP_ENV=local).
 * Logins (password "Password@123"):
 *   admin:   schooladmin@example.com   (admin app)
 *   teacher: teacher@example.com       (teacher portal)
 *   Karen campus only: karenadmin@example.com (admin app), karenteacher@example.com (teacher portal)
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (School::where('code', 'SCH-A')->exists()) {
            return;
        }

        // A hand-set legacy code; new schools get system codes (HS-0001 ...).
        $school = School::make([
            'name' => 'School A',
            'address' => 'Nairobi',
            'phone' => '0700000000',
            'email' => 'schoola@example.com',
            'head_teacher' => 'Mrs. Achieng',
        ])->forceFill(['code' => 'SCH-A']);
        $school->save();
        $school->curricula()->sync(Curriculum::whereIn('name', ['CBC', 'Cambridge'])->pluck('id'));
        $school->levels()->sync(Level::whereIn('name', ['Kindergarten', 'PP1', 'PP2', 'Lower Primary', 'Upper Primary'])->pluck('id'));

        $admin = User::create([
            'name' => 'Jane Admin',
            'email' => 'schooladmin@example.com',
            'phone' => '254711000001',
            'password' => 'Password@123',
            'role' => UserRole::Admin->value,
        ]);
        $admin->schools()->attach($school->id);

        $teacherUser = User::create([
            'name' => 'Peter Otieno',
            'email' => 'teacher@example.com',
            'phone' => '254711000002',
            'password' => 'Password@123',
            'role' => UserRole::Teacher->value,
        ]);
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'school_id' => $school->id, 'staff_no' => 'TSC1001', 'gender' => 'male']);

        $cbc = Curriculum::where('name', 'CBC')->first();
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'grade_id' => Grade::where('curriculum_id', $cbc->id)->where('name', 'PP2')->value('id'),
            'stream' => 'Blue',
            'academic_year_id' => AcademicYear::current()?->id,
            'class_teacher_id' => $teacher->id,
        ]);
        SchoolClass::create([
            'school_id' => $school->id,
            'grade_id' => Grade::where('curriculum_id', $cbc->id)->where('name', 'Grade 1')->value('id'),
            'stream' => 'Blue',
            'academic_year_id' => AcademicYear::current()?->id,
        ]);

        $names = [
            ['Amani', 'Wanjiru', 'female'], ['Baraka', 'Kiprono', 'male'], ['Chebet', 'Jepkosgei', 'female'],
            ['Daudi', 'Mwangi', 'male'], ['Eshe', 'Akinyi', 'female'], ['Faraji', 'Odhiambo', 'male'],
            ['Halima', 'Hassan', 'female'], ['Imani', 'Njeri', 'female'], ['Juma', 'Barasa', 'male'],
            ['Kendi', 'Muthoni', 'female'],
        ];

        $learners = collect($names)->map(function ($n, $i) use ($school, $class) {
            $learner = $class->learners()->create([
                'school_id' => $school->id,
                'admission_no' => sprintf('ADM%03d', $i + 1),
                'first_name' => $n[0],
                'last_name' => $n[1],
                'gender' => $n[2],
                'date_of_birth' => CarbonImmutable::create(2020, ($i % 12) + 1, 10)->toDateString(),
            ]);
            $guardian = Guardian::create([
                'name' => 'Parent of '.$n[0],
                'phone' => '2547220000'.str_pad((string) ($i + 10), 2, '0', STR_PAD_LEFT),
            ]);
            $learner->guardians()->attach($guardian->id, ['relationship' => 'Parent', 'is_primary' => true]);

            return $learner;
        });

        $this->schoolWithCampuses();

        // Signed registers for the past two weeks of school days (not today).
        $calendar = app(SchoolCalendar::class);
        $days = $calendar->schoolDaysBetween($school->id, CarbonImmutable::today()->subDays(14), CarbonImmutable::yesterday());

        foreach ($days as $d => $date) {
            $register = Register::create([
                'school_class_id' => $class->id,
                'date' => $date,
                'status' => RegisterStatus::Signed->value,
                'signed_by' => $teacherUser->id,
                'signed_at' => CarbonImmutable::parse($date)->setTime(8, 30),
            ]);

            foreach ($learners as $i => $learner) {
                $status = match (true) {
                    ($i + $d) % 9 === 0 => AttendanceStatus::Absent,
                    ($i * 3 + $d) % 17 === 0 => AttendanceStatus::Excused,
                    default => AttendanceStatus::Present,
                };
                $register->entries()->create([
                    'learner_id' => $learner->id,
                    'status' => $status->value,
                    'reason' => $status === AttendanceStatus::Present ? null : ($status === AttendanceStatus::Excused ? 'Clinic visit' : null),
                ]);
            }
        }
    }

    /** Kianda School: Thigiri (CBC) and Karen (CBC and Cambridge), each with its own Grade 1 Blue. */
    private function schoolWithCampuses(): void
    {
        $school = School::create(['name' => 'Kianda School', 'address' => 'Nairobi']);
        $school->levels()->sync(Level::whereIn('name', ['Lower Primary', 'Upper Primary', 'Junior School'])->pluck('id'));

        $cbc = Curriculum::where('name', 'CBC')->firstOrFail();
        $cambridge = Curriculum::where('name', 'Cambridge')->firstOrFail();
        $campuses = [];

        foreach (['Thigiri' => [$cbc->id], 'Karen' => [$cbc->id, $cambridge->id]] as $name => $curriculumIds) {
            $campus = $campuses[$name] = Campus::create(['school_id' => $school->id, 'name' => "{$name} Campus", 'address' => $name]);
            $campus->curricula()->sync($curriculumIds);

            $user = User::create([
                'name' => "{$name} Teacher",
                'email' => strtolower($name).'teacher@example.com',
                'password' => 'Password@123',
                'role' => UserRole::Teacher->value,
            ]);
            $teacher = Teacher::create(['user_id' => $user->id, 'school_id' => $school->id, 'campus_id' => $campus->id,
                'staff_no' => 'KS-'.strtoupper($name)]);
            $class = SchoolClass::create([
                'school_id' => $school->id,
                'campus_id' => $campus->id,
                'grade_id' => Grade::where('curriculum_id', $cbc->id)->where('name', 'Grade 1')->value('id'),
                'stream' => 'Blue',
                'academic_year_id' => AcademicYear::current()?->id,
                'class_teacher_id' => $teacher->id,
            ]);

            foreach (['Wanjiku', 'Otieno'] as $i => $lastName) {
                $class->learners()->create([
                    'school_id' => $school->id,
                    'admission_no' => strtoupper($name).'-'.($i + 1),
                    'first_name' => $name,
                    'last_name' => $lastName,
                ]);
            }
        }

        $school->syncCurriculaFromCampuses();

        User::create([
            'name' => 'Karen Admin',
            'email' => 'karenadmin@example.com',
            'password' => 'Password@123',
            'role' => UserRole::Admin->value,
        ])->campuses()->attach($campuses['Karen']->id);
    }
}
