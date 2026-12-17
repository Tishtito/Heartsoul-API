<?php

namespace Tests\Feature;

use App\Models\Curriculum;
use App\Models\Level;
use App\Models\School;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchoolCodeTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->superAdmin = User::where('email', strtolower(config('attendance.super_admin.email')))->firstOrFail();
        $this->superAdmin->forceFill(['must_change_password' => false])->save();
    }

    private function payload(array $extra = []): array
    {
        return [
            'name' => 'Sunrise Academy',
            'curriculum_ids' => [Curriculum::value('id')],
            'level_ids' => [Level::value('id')],
            ...$extra,
        ];
    }

    public function test_new_school_gets_a_generated_code(): void
    {
        $response = $this->actingAs($this->superAdmin)->postJson('/api/schools', $this->payload())->assertCreated();

        $id = $response->json('id');
        $response->assertJsonPath('code', sprintf('HS-%04d', $id));
        $this->assertSame(sprintf('HS-%04d', $id), School::find($id)->code);
    }

    public function test_a_code_sent_by_the_client_is_ignored(): void
    {
        $response = $this->actingAs($this->superAdmin)->postJson('/api/schools', $this->payload(['code' => 'MINE']))->assertCreated();

        $this->assertSame(sprintf('HS-%04d', $response->json('id')), $response->json('code'));
        $this->assertFalse(School::where('code', 'MINE')->exists());
    }

    public function test_code_cannot_be_changed_on_update(): void
    {
        $school = School::where('code', 'SCH-A')->firstOrFail();

        $this->actingAs($this->superAdmin)
            ->putJson("/api/schools/{$school->id}", $this->payload(['name' => 'School A renamed', 'code' => 'CHANGED']))
            ->assertOk()->assertJsonPath('code', 'SCH-A')->assertJsonPath('name', 'School A renamed');
    }

    public function test_generated_code_skips_a_legacy_code_that_already_holds_it(): void
    {
        $nextId = School::withTrashed()->max('id') + 1;
        School::make(['name' => 'Legacy'])->forceFill(['code' => sprintf('HS-%04d', $nextId + 1)])->save(); // takes id $nextId

        $school = School::create(['name' => 'New school']); // takes id $nextId + 1

        $this->assertSame(sprintf('HS-%04d-2', $school->id), $school->code);
    }

    public function test_schools_created_in_a_row_get_distinct_increasing_codes(): void
    {
        $a = $this->actingAs($this->superAdmin)->postJson('/api/schools', $this->payload(['name' => 'One']))->json('code');
        $b = $this->actingAs($this->superAdmin)->postJson('/api/schools', $this->payload(['name' => 'Two']))->json('code');

        $this->assertMatchesRegularExpression('/^HS-\d{4,}$/', $a);
        $this->assertNotSame($a, $b);
        $this->assertTrue(strcmp($a, $b) < 0);
    }
}
