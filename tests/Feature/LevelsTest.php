<?php

namespace Tests\Feature;

use App\Models\Grade;
use App\Models\Level;
use App\Models\School;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LevelsTest extends TestCase
{
    use RefreshDatabase;

    private const LEVELS = ['Kindergarten', 'PP1', 'PP2', 'Lower Primary', 'Upper Primary', 'Junior School'];

    private function levels(?School $school = null): array
    {
        return ($school ? $school->levels() : Level::orderBy('sort_order'))->pluck('name')->all();
    }

    private function levelOf(string $grade): ?string
    {
        return Grade::where('name', $grade)->firstOrFail()->level?->name;
    }

    public function test_seeded_levels_and_their_grades(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(self::LEVELS, $this->levels());
        $this->assertSame(['PP1', 'Lower Primary', 'Upper Primary', 'Junior School', 'Kindergarten'],
            array_map($this->levelOf(...), ['PP1', 'Grade 3', 'Year 4', 'Grade 7', 'Reception']));
    }

    public function test_migration_converts_existing_schools_and_grades_and_back(): void
    {
        $this->seed(DatabaseSeeder::class);
        $migration = require database_path('migrations/2027_01_02_000001_split_primary_and_add_pre_primary_levels.php');

        $migration->down();
        $this->assertSame(['Kindergarten', 'Primary', 'Junior School'], $this->levels());
        $this->assertSame(['Kindergarten', 'Primary'], array_map($this->levelOf(...), ['PP1', 'Grade 4']));

        $make = function (string $name, array $levels): School {
            $school = School::create(['name' => $name]);
            $school->levels()->sync(Level::whereIn('name', $levels)->pluck('id'));

            return $school;
        };
        $early = $make('Early', ['Kindergarten', 'Primary']);
        $primaryOnly = $make('Primary only', ['Primary']);
        $junior = $make('Junior', ['Junior School']);

        $migration->up();
        $this->assertSame(self::LEVELS, $this->levels());
        $this->assertSame(['Kindergarten', 'PP1', 'PP2', 'Lower Primary', 'Upper Primary'], $this->levels($early));
        $this->assertSame(['Lower Primary', 'Upper Primary'], $this->levels($primaryOnly));
        $this->assertSame(['Junior School'], $this->levels($junior));
        $this->assertSame(['PP1', 'Lower Primary', 'Upper Primary'], array_map($this->levelOf(...), ['PP1', 'Year 1', 'Grade 6']));
    }
}
