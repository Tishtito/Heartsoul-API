<?php

namespace Tests\Feature;

use App\Mail\TeacherInvitation;
use App\Models\School;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TeacherInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
        Mail::fake();

        $this->admin = User::where('email', 'schooladmin@example.com')->firstOrFail();
        $this->school = School::where('code', 'SCH-A')->firstOrFail();
    }

    public function test_creating_a_teacher_with_an_email_queues_an_invitation(): void
    {
        $response = $this->actingAs($this->admin)->postJson("/api/schools/{$this->school->id}/teachers", [
            'name' => 'Mary Wambui',
            'email' => 'Mary.Wambui@example.com',
            'staff_no' => 'TSC2001',
        ])->assertCreated()->assertJsonPath('invitation_emailed', true);

        $password = $response->json('temporary_password');
        $this->assertNotEmpty($password);

        Mail::assertQueued(TeacherInvitation::class, fn (TeacherInvitation $mail) => $mail->hasTo('mary.wambui@example.com')
            && $mail->temporaryPassword === $password);
        Mail::assertNothingSent();
    }

    public function test_creating_a_phone_only_teacher_sends_no_email(): void
    {
        $this->actingAs($this->admin)->postJson("/api/schools/{$this->school->id}/teachers", [
            'name' => 'John Kamau',
            'phone' => '0722333444',
            'staff_no' => 'TSC2002',
        ])->assertCreated()->assertJsonPath('invitation_emailed', false);

        Mail::assertNothingOutgoing();
    }

    public function test_csv_import_invites_only_new_teachers_and_dry_run_sends_nothing(): void
    {
        $csv = "staff_no,first_name,last_name,gender,phone,email,grade,stream\n"
            ."TSC1001,Peter,Otieno,male,0711000002,teacher@example.com,,\n"
            ."TSC3001,Ruth,Njeri,female,,ruth.njeri@example.com,,\n"
            ."TSC3002,Paul,Mwangi,male,0733444555,,,\n";
        $file = fn () => UploadedFile::fake()->createWithContent('teachers.csv', $csv);
        $url = "/api/schools/{$this->school->id}/imports/teachers";

        $this->actingAs($this->admin)->post($url, ['file' => $file(), 'dry_run' => 1], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('valid_rows', 3);
        Mail::assertNothingOutgoing();

        $response = $this->actingAs($this->admin)->post($url, ['file' => $file()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonCount(2, 'credentials');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(TeacherInvitation::class, fn ($mail) => $mail->hasTo('ruth.njeri@example.com'));

        $emailed = collect($response->json('credentials'))->pluck('invitation_emailed', 'staff_no')->all();
        $this->assertSame(['TSC3001' => true, 'TSC3002' => false], $emailed);
    }

    public function test_invitation_shows_login_password_and_portal_link(): void
    {
        config(['attendance.teacher_portal_url' => 'https://portal.example.test']);
        $user = User::where('email', 'teacher@example.com')->firstOrFail();

        $mail = new TeacherInvitation($user, 'ABCD-1234');

        $mail->assertSeeInHtml('ABCD-1234');
        $mail->assertSeeInHtml('teacher@example.com');
        $mail->assertSeeInHtml('https://portal.example.test');
        $mail->assertSeeInHtml($this->school->name);
    }

    public function test_invitation_is_encrypted_on_the_queue(): void
    {
        $this->assertInstanceOf(ShouldBeEncrypted::class, new TeacherInvitation($this->admin, 'x'));
    }

    public function test_temporary_password_must_be_changed_before_using_the_api(): void
    {
        $user = User::where('email', 'teacher@example.com')->firstOrFail();
        $user->forceFill(['password' => 'TEMP-1234', 'must_change_password' => true])->save();

        $token = $this->postJson('/api/auth/login', ['login' => 'teacher@example.com', 'password' => 'TEMP-1234', 'app' => 'portal'])
            ->assertOk()->assertJsonPath('user.must_change_password', true)->json('token');
        $auth = ['Authorization' => "Bearer {$token}"];
        $this->app['auth']->forgetGuards(); // authenticate later requests from the bearer token, like real requests

        $this->getJson('/api/my/classes', $auth)
            ->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->getJson('/api/auth/me', $auth)->assertOk();

        $this->postJson('/api/auth/change-password', [
            'current_password' => 'TEMP-1234',
            'password' => 'MyOwnPass99',
            'password_confirmation' => 'MyOwnPass99',
        ], $auth)->assertOk()->assertJsonPath('user.must_change_password', false);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/my/classes', $auth)->assertOk();
        $this->assertTrue(Hash::check('MyOwnPass99', $user->fresh()->password));
    }
}
