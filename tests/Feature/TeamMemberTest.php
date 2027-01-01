<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\SiteTeamMember;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeamMemberTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->superAdmin = $this->user(strtolower(config('attendance.super_admin.email')));

        Storage::fake('public');
    }

    private function user(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        $user->forceFill(['must_change_password' => false])->save();

        return $user;
    }

    private function publicNames(): array
    {
        return array_column($this->getJson('/api/website')->assertOk()->json('team_members'), 'name');
    }

    public function test_the_website_starts_with_three_people(): void
    {
        $this->assertSame(['Julian Kabagenyi', 'CPA Benjamin Kunusia', 'Janet Ndubi'], $this->publicNames());

        $this->getJson('/api/website')->assertJsonPath('team_members.0', [
            'id' => SiteTeamMember::ordered()->first()->id,
            'name' => 'Julian Kabagenyi',
            'role' => 'Director',
            'bio' => null,
            'photo_url' => null,
        ]);
    }

    public function test_adding_a_person_with_a_photo(): void
    {
        $response = $this->actingAs($this->superAdmin)
            ->post('/api/website/team-members', [
                'name' => 'New Person', 'role' => 'Teacher', 'bio' => 'Teaches ballet.',
                'photo' => UploadedFile::fake()->image('p.jpg', 800, 1000),
            ], self::JSON)
            ->assertCreated()
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('sort_order', 3)
            ->assertJsonMissingPath('photo_path');

        $member = SiteTeamMember::findOrFail($response->json('id'));
        $this->assertStringStartsWith('team/', $member->photo_path);
        Storage::disk('public')->assertExists($member->photo_path);
        $this->getJson('/api/website')
            ->assertJsonPath('team_members.3.bio', 'Teaches ballet.')
            ->assertJsonPath('team_members.3.photo_url', $member->photo_url);
        $this->assertTrue(AuditLog::where('action', 'website_team_member_added')->exists());
    }

    public function test_editing_and_hiding_a_person(): void
    {
        $member = SiteTeamMember::ordered()->first();

        $this->actingAs($this->superAdmin)
            ->putJson("/api/website/team-members/{$member->id}", ['role' => 'Founder', 'bio' => 'Hello', 'is_active' => false])
            ->assertOk()->assertJsonPath('role', 'Founder')->assertJsonPath('name', $member->name);

        $this->assertSame(['CPA Benjamin Kunusia', 'Janet Ndubi'], $this->publicNames());
        $this->actingAs($this->superAdmin)->getJson('/api/website/team-members')->assertOk()->assertJsonCount(3);

        $this->actingAs($this->superAdmin)
            ->putJson("/api/website/team-members/{$member->id}", ['name' => '', 'bio' => str_repeat('x', 5001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'bio']);
    }

    public function test_replacing_and_removing_a_photo_deletes_the_old_file(): void
    {
        $member = SiteTeamMember::ordered()->first();
        $url = "/api/website/team-members/{$member->id}/photo";
        $upload = fn (string $name) => $this->actingAs($this->superAdmin)
            ->post($url, ['photo' => UploadedFile::fake()->image($name)], self::JSON)->assertOk();

        $upload('a.jpg');
        $first = $member->refresh()->photo_path;
        $upload('b.png');
        $second = $member->refresh()->photo_path;

        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->actingAs($this->superAdmin)->deleteJson($url)->assertOk()->assertJsonPath('photo_url', null);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_bad_photos_are_rejected(): void
    {
        $member = SiteTeamMember::ordered()->first();

        foreach ([UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'), UploadedFile::fake()->image('big.jpg')->size(6000)] as $file) {
            $this->actingAs($this->superAdmin)
                ->post("/api/website/team-members/{$member->id}/photo", ['photo' => $file], self::JSON)
                ->assertUnprocessable()->assertJsonValidationErrors(['photo']);
        }
        $this->assertNull($member->refresh()->photo_path);
    }

    public function test_reordering(): void
    {
        [$a, $b, $c] = SiteTeamMember::ordered()->pluck('id')->all();

        $this->actingAs($this->superAdmin)
            ->postJson('/api/website/team-members/order', ['ids' => [$c, $a, $b]])
            ->assertOk()->assertJsonPath('*.id', [$c, $a, $b]);
        $this->assertSame('Janet Ndubi', $this->publicNames()[0]);

        $this->actingAs($this->superAdmin)
            ->postJson('/api/website/team-members/order', ['ids' => [$a, $b]])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids']);
    }

    public function test_deleting_a_person_removes_the_photo(): void
    {
        $member = SiteTeamMember::ordered()->first();
        $this->actingAs($this->superAdmin)
            ->post("/api/website/team-members/{$member->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')], self::JSON);
        $path = $member->refresh()->photo_path;

        $this->actingAs($this->superAdmin)->deleteJson("/api/website/team-members/{$member->id}")->assertNoContent();

        Storage::disk('public')->assertMissing($path);
        $this->assertSame(['CPA Benjamin Kunusia', 'Janet Ndubi'], $this->publicNames());
        $this->assertTrue(AuditLog::where('action', 'website_team_member_deleted')->exists());
    }

    public function test_only_super_admins_can_manage_the_team(): void
    {
        $id = SiteTeamMember::ordered()->first()->id;
        $this->getJson('/api/website/team-members')->assertUnauthorized();

        foreach (['schooladmin@example.com', 'teacher@example.com'] as $email) {
            $user = $this->user($email);
            $this->actingAs($user)->getJson('/api/website/team-members')->assertForbidden();
            $this->actingAs($user)->putJson("/api/website/team-members/{$id}", ['role' => 'x'])->assertForbidden();
            $this->actingAs($user)->deleteJson("/api/website/team-members/{$id}")->assertForbidden();
        }
    }
}
