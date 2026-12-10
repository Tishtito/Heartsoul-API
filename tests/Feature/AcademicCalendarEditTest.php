<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Term;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicCalendarEditTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private AcademicYear $year;

    private Term $term1;

    private Term $term2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->superAdmin = User::where('email', strtolower(config('attendance.super_admin.email')))->firstOrFail();
        $this->superAdmin->forceFill(['must_change_password' => false])->save();
        $this->year = AcademicYear::create(['name' => '2030', 'start_date' => '2030-01-06', 'end_date' => '2030-11-30', 'is_current' => false]);
        $this->term1 = $this->year->terms()->create(['name' => 'Term 1', 'start_date' => '2030-01-06', 'end_date' => '2030-04-04']);
        $this->term2 = $this->year->terms()->create(['name' => 'Term 2', 'start_date' => '2030-04-28', 'end_date' => '2030-08-01']);
    }

    public function test_super_admin_edits_a_year_and_it_becomes_the_only_current_year(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson("/api/academic-years/{$this->year->id}", [
                'name' => '2030 School Year', 'start_date' => '2030-01-02', 'end_date' => '2030-12-15', 'is_current' => true,
            ])
            ->assertOk()
            ->assertJsonPath('name', '2030 School Year')
            ->assertJsonPath('end_date', '2030-12-15')
            ->assertJsonCount(2, 'terms');

        $this->assertSame([$this->year->id], AcademicYear::where('is_current', true)->pluck('id')->all());

        $log = AuditLog::where('action', 'academic_year_updated')->latest('id')->firstOrFail();
        $this->assertSame('2030', $log->old_values['name']);
        $this->assertSame('2030-12-15', $log->new_values['end_date']);
    }

    public function test_year_cannot_shrink_so_a_term_falls_outside_it(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson("/api/academic-years/{$this->year->id}", ['name' => '2030', 'start_date' => '2030-01-06', 'end_date' => '2030-06-30'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('start_date');

        $this->assertSame('2030-11-30', $this->year->fresh()->end_date->toDateString());
    }

    public function test_super_admin_edits_a_term_and_the_change_is_audited(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson("/api/terms/{$this->term1->id}", ['name' => 'First Term', 'start_date' => '2030-01-08', 'end_date' => '2030-04-10'])
            ->assertOk()
            ->assertJsonPath('name', 'First Term')
            ->assertJsonPath('end_date', '2030-04-10');

        $log = AuditLog::where('action', 'term_updated')->latest('id')->firstOrFail();
        $this->assertSame('2030-04-04', $log->old_values['end_date']);
        $this->assertSame('2030-04-10', $log->new_values['end_date']);
    }

    public function test_term_must_stay_inside_its_year(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson("/api/terms/{$this->term2->id}", ['name' => 'Term 2', 'start_date' => '2030-04-28', 'end_date' => '2030-12-20'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('start_date');
    }

    public function test_term_cannot_overlap_another_term_in_the_year(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson("/api/terms/{$this->term2->id}", ['name' => 'Term 2', 'start_date' => '2030-04-01', 'end_date' => '2030-08-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('start_date');

        // A new term that overlaps is rejected too.
        $this->actingAs($this->superAdmin)
            ->postJson("/api/academic-years/{$this->year->id}/terms", ['name' => 'Term 3', 'start_date' => '2030-07-20', 'end_date' => '2030-10-30'])
            ->assertStatus(422);

        $this->assertSame('2030-04-28', $this->term2->fresh()->start_date->toDateString());
    }

    public function test_admins_and_teachers_cannot_edit_years_or_terms(): void
    {
        foreach (['schooladmin@example.com', 'teacher@example.com'] as $email) {
            $user = User::where('email', $email)->firstOrFail();

            $this->actingAs($user)
                ->putJson("/api/academic-years/{$this->year->id}", ['name' => 'X', 'start_date' => '2030-01-01', 'end_date' => '2030-12-31'])
                ->assertForbidden();

            $this->actingAs($user)
                ->putJson("/api/terms/{$this->term1->id}", ['name' => 'X', 'start_date' => '2030-01-06', 'end_date' => '2030-02-01'])
                ->assertForbidden();
        }

        $this->assertSame('2030', $this->year->fresh()->name);
        $this->assertSame('Term 1', $this->term1->fresh()->name);
    }
}
