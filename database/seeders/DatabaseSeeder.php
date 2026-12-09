<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\Grade;
use App\Models\Level;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Levels
        $levels = collect([
            ['name' => 'Kindergarten', 'sort_order' => 1],
            ['name' => 'Primary', 'sort_order' => 2],
            ['name' => 'Junior School', 'sort_order' => 3],
        ])->mapWithKeys(fn ($l) => [$l['name'] => Level::firstOrCreate(['name' => $l['name']], $l)]);

        // Curricula and their preset grades
        $cbc = Curriculum::firstOrCreate(['name' => 'CBC']);
        $cambridge = Curriculum::firstOrCreate(['name' => 'Cambridge']);

        $cbcGrades = [
            ['PP1', 'Kindergarten'], ['PP2', 'Kindergarten'],
            ['Grade 1', 'Primary'], ['Grade 2', 'Primary'], ['Grade 3', 'Primary'],
            ['Grade 4', 'Primary'], ['Grade 5', 'Primary'], ['Grade 6', 'Primary'],
            ['Grade 7', 'Junior School'], ['Grade 8', 'Junior School'], ['Grade 9', 'Junior School'],
        ];

        $cambridgeGrades = [
            ['Nursery', 'Kindergarten'], ['Reception', 'Kindergarten'],
            ['Year 1', 'Primary'], ['Year 2', 'Primary'], ['Year 3', 'Primary'],
            ['Year 4', 'Primary'], ['Year 5', 'Primary'], ['Year 6', 'Primary'],
            ['Year 7', 'Junior School'], ['Year 8', 'Junior School'], ['Year 9', 'Junior School'],
        ];

        foreach ([[$cbc, $cbcGrades], [$cambridge, $cambridgeGrades]] as [$curriculum, $grades]) {
            foreach ($grades as $i => [$name, $level]) {
                Grade::firstOrCreate(
                    ['curriculum_id' => $curriculum->id, 'school_id' => null, 'name' => $name],
                    ['level_id' => $levels[$level]->id, 'sort_order' => $i + 1, 'is_custom' => false],
                );
            }
        }

        // Current academic year (dates can be edited later in Settings)
        $year = (int) now()->format('Y');
        AcademicYear::firstOrCreate(
            ['name' => (string) $year],
            ['start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'is_current' => true],
        );

        // First Super Admin
        $admin = config('attendance.super_admin');
        User::firstOrCreate(
            ['email' => strtolower($admin['email'])],
            [
                'name' => $admin['name'],
                'password' => $admin['password'],
                'role' => UserRole::SuperAdmin->value,
                'must_change_password' => true,
            ],
        );

        if (app()->environment('local')) {
            $this->call(DemoSeeder::class);
        }
    }
}
