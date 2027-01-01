<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\SiteContent;
use App\Models\SiteSlide;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WebsiteTest extends TestCase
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

        Storage::fake('public');
    }

    private function userWithEmail(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        $user->forceFill(['must_change_password' => false])->save();

        return $user;
    }

    private function homePayload(array $extra = []): array
    {
        return [
            ...SiteContent::DEFAULTS['home'],
            'hero_title' => 'Dance with us',
            'highlights' => [['title' => 'One', 'body' => 'First']],
            ...$extra,
        ];
    }

    private function upload(string $name = 'a.jpg', ?string $caption = null): SiteSlide
    {
        $id = $this->actingAs($this->superAdmin)
            ->post('/api/website/slides', array_filter([
                'image' => UploadedFile::fake()->image($name, 1600, 900),
                'caption' => $caption,
            ]), ['Accept' => 'application/json'])
            ->assertCreated()->json('id');

        return SiteSlide::findOrFail($id);
    }

    public function test_public_get_returns_defaults_on_an_empty_database(): void
    {
        $response = $this->getJson('/api/website')->assertOk();

        foreach (SiteContent::KEYS as $key) {
            $this->assertSame(SiteContent::DEFAULTS[$key], $response->json($key));
        }
        $response->assertJsonPath('slides', []);
        $response->assertJsonPath('site.slide_seconds', 6);
    }

    public function test_super_admin_saves_a_section_and_the_public_get_returns_it(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/home', $this->homePayload(['extra' => 'dropped']))
            ->assertOk()
            ->assertJsonPath('hero_title', 'Dance with us')
            ->assertJsonPath('highlights', [['title' => 'One', 'body' => 'First']])
            ->assertJsonMissingPath('extra');

        $this->getJson('/api/website')
            ->assertJsonPath('home.hero_title', 'Dance with us')
            ->assertJsonPath('home.highlights', [['title' => 'One', 'body' => 'First']])
            ->assertJsonPath('home.intro_title', SiteContent::DEFAULTS['home']['intro_title'])
            ->assertJsonPath('services', SiteContent::DEFAULTS['services']);

        $this->assertTrue(AuditLog::where('action', 'website_updated')->exists());
    }

    public function test_an_empty_item_list_is_allowed_and_wins_over_defaults(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/home', $this->homePayload(['highlights' => []]))
            ->assertOk()->assertJsonPath('highlights', []);

        $this->getJson('/api/website')->assertJsonPath('home.highlights', []);
    }

    public function test_testimonials_are_saved_and_checked(): void
    {
        $item = ['excerpt' => 'Great', 'quote' => "Great.\n\nReally.", 'name' => 'A Person', 'role' => 'Head', 'organisation' => 'A School'];
        $section = ['title' => 'Testimonials', 'intro' => 'Intro', 'items' => [$item]];

        $this->actingAs($this->superAdmin)->putJson('/api/website/testimonials', $section)->assertOk()->assertExactJson($section);
        $this->getJson('/api/website')->assertJsonPath('testimonials.items', [$item]);

        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/testimonials', [...$section, 'items' => [[...$item, 'excerpt' => str_repeat('x', 301), 'name' => '']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.excerpt', 'items.0.name']);
    }

    public function test_about_content_saved_before_partners_existed_still_gets_them(): void
    {
        SiteContent::create(['key' => 'about', 'data' => ['title' => 'Old title']]);

        $this->getJson('/api/website')
            ->assertJsonPath('about.title', 'Old title')
            ->assertJsonPath('about.partners', SiteContent::DEFAULTS['about']['partners']);
    }

    public function test_unknown_section_is_404(): void
    {
        $this->actingAs($this->superAdmin)->putJson('/api/website/pricing', [])->assertNotFound();
    }

    public function test_bad_payloads_get_dot_path_errors(): void
    {
        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/services', [
                'title' => 'Services',
                'intro' => 'Intro',
                'items' => [['title' => 'Fine', 'body' => 'Fine'], ['title' => '', 'body' => str_repeat('x', 5001)]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1.title', 'items.1.body']);

        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/site', [...SiteContent::DEFAULTS['site'], 'email' => 'nope', 'slide_seconds' => 31])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'slide_seconds']);

        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/contact', [...SiteContent::DEFAULTS['contact'], 'subjects' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subjects']);

        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/contact', [...SiteContent::DEFAULTS['contact'], 'subjects' => ['', 'ok']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subjects.0']);

        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/services', ['title' => 'Services', 'intro' => 'Intro', 'items' => array_fill(0, 25, ['title' => 'a', 'body' => 'b'])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $this->actingAs($this->superAdmin)
            ->putJson('/api/website/about', ['title' => 'About'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['intro', 'values']);
    }

    public function test_only_super_admins_can_edit(): void
    {
        $this->putJson('/api/website/home', $this->homePayload())->assertUnauthorized();

        foreach (['schooladmin@example.com', 'teacher@example.com'] as $email) {
            $user = $this->userWithEmail($email);
            $this->actingAs($user)->putJson('/api/website/home', $this->homePayload())->assertForbidden();
            $this->actingAs($user)->getJson('/api/website/slides')->assertForbidden();
        }
    }

    public function test_slide_upload_stores_the_file(): void
    {
        $slide = $this->upload('a.jpg', 'First');

        Storage::disk('public')->assertExists($slide->image_path);
        $this->assertStringStartsWith('slides/', $slide->image_path);

        $second = $this->actingAs($this->superAdmin)
            ->post('/api/website/slides', ['image' => UploadedFile::fake()->image('b.png', 1600, 900)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('caption', null)
            ->assertJsonPath('sort_order', $slide->sort_order + 1)
            ->assertJsonMissingPath('image_path');
        $this->assertNotEmpty($second->json('image_url'));

        $this->getJson('/api/website')
            ->assertJsonCount(2, 'slides')
            ->assertJsonPath('slides.0', ['id' => $slide->id, 'image_url' => $slide->image_url, 'caption' => 'First']);

        $this->assertSame(2, AuditLog::where('action', 'website_slide_added')->count());
    }

    public function test_non_images_and_large_files_are_rejected(): void
    {
        $this->actingAs($this->superAdmin)
            ->post('/api/website/slides', ['image' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['image']);

        $this->actingAs($this->superAdmin)
            ->post('/api/website/slides', ['image' => UploadedFile::fake()->image('big.jpg')->size(6000)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['image']);

        $this->assertSame(0, SiteSlide::count());
    }

    public function test_reorder_changes_the_public_order(): void
    {
        $a = $this->upload();
        $b = $this->upload();
        $c = $this->upload();

        $this->actingAs($this->superAdmin)
            ->postJson('/api/website/slides/order', ['ids' => [$c->id, $a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('*.id', [$c->id, $a->id, $b->id]);

        $this->assertSame([$c->id, $a->id, $b->id], collect($this->getJson('/api/website')->json('slides'))->pluck('id')->all());
        $this->assertTrue(AuditLog::where('action', 'website_slides_reordered')->exists());

        // Missing an id, or an unknown id: rejected.
        $this->actingAs($this->superAdmin)
            ->postJson('/api/website/slides/order', ['ids' => [$a->id, $b->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids']);
        $this->actingAs($this->superAdmin)
            ->postJson('/api/website/slides/order', ['ids' => [$a->id, $b->id, 9999]])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids.2']);
    }

    public function test_deactivated_slides_are_hidden_from_the_public_but_listed_for_admins(): void
    {
        $a = $this->upload();
        $b = $this->upload();

        $this->actingAs($this->superAdmin)
            ->putJson("/api/website/slides/{$a->id}", ['is_active' => false, 'caption' => 'Hidden'])
            ->assertOk()->assertJsonPath('is_active', false)->assertJsonPath('caption', 'Hidden');

        $this->assertSame([$b->id], collect($this->getJson('/api/website')->json('slides'))->pluck('id')->all());

        $this->actingAs($this->superAdmin)->getJson('/api/website/slides')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $a->id)
            ->assertJsonPath('0.is_active', false);

        $this->assertTrue(AuditLog::where('action', 'website_slide_updated')->exists());
    }

    public function test_deleting_a_slide_removes_the_file_and_row(): void
    {
        $slide = $this->upload();
        Storage::disk('public')->assertExists($slide->image_path);

        $this->actingAs($this->superAdmin)->deleteJson("/api/website/slides/{$slide->id}")->assertNoContent();

        Storage::disk('public')->assertMissing($slide->image_path);
        $this->assertNull(SiteSlide::find($slide->id));
        $this->assertTrue(AuditLog::where('action', 'website_slide_deleted')->exists());

        $this->actingAs($this->superAdmin)->deleteJson("/api/website/slides/{$slide->id}")->assertNotFound();
    }
}
