<?php

namespace Tests\Feature;

use App\Models\Learner;
use App\Models\SchoolClass;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
    }

    public function test_teacher_can_sign_in_to_the_portal_and_admin_cannot(): void
    {
        $this->postJson('/api/auth/login', ['login' => 'teacher@example.com', 'password' => 'Password@123', 'app' => 'portal'])
            ->assertOk()->assertJsonStructure(['token', 'user' => ['teacher' => ['classes']]]);

        $this->postJson('/api/auth/login', ['login' => 'schooladmin@example.com', 'password' => 'Password@123', 'app' => 'portal'])
            ->assertStatus(422);
    }

    public function test_teacher_marks_and_signs_a_register_which_then_locks(): void
    {
        // Mondays are school days; pick the most recent past Monday with no seeded register.
        $date = CarbonImmutable::today()->subWeeks(3)->startOfWeek()->toDateString();
        $teacher = User::where('email', 'teacher@example.com')->first();
        $class = SchoolClass::whereNotNull('class_teacher_id')->first();
        $entries = Learner::where('school_class_id', $class->id)->get()
            ->map(fn ($l, $i) => ['learner_id' => $l->id, 'status' => $i === 0 ? 'absent' : 'present'])->all();

        $this->actingAs($teacher)
            ->postJson("/api/classes/{$class->id}/register/sign", ['date' => $date, 'entries' => $entries, 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('register.status', 'signed')
            ->assertJsonPath('summary.absent', 1);

        $this->actingAs($teacher)
            ->putJson("/api/classes/{$class->id}/register", ['date' => $date, 'entries' => $entries])
            ->assertStatus(422);
    }

    public function test_admin_cannot_see_a_school_they_do_not_manage(): void
    {
        $admin = User::where('email', 'schooladmin@example.com')->first();
        $admin->schools()->detach();

        $this->actingAs($admin)->getJson('/api/schools')->assertOk()->assertJsonCount(0);
    }
}
