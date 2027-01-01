<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Curriculum;
use App\Models\Grade;
use App\Models\Learner;
use App\Models\Level;
use App\Models\Register;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Uses the seeded Kianda School: Thigiri (CBC) and Karen (CBC, Cambridge), one Grade 1 Blue each. */
class CampusTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private User $karenAdmin;

    private School $kianda;

    private Campus $thigiri;

    private Campus $karen;

    private int $cbc;

    private int $cambridge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
        Mail::fake();

        $this->super = User::where('role', 'super_admin')->firstOrFail();
        $this->super->forceFill(['must_change_password' => false])->save();
        $this->karenAdmin = User::where('email', 'karenadmin@example.com')->firstOrFail();
        $this->kianda = School::where('name', 'Kianda School')->firstOrFail();
        $this->thigiri = Campus::where('name', 'Thigiri Campus')->firstOrFail();
        $this->karen = Campus::where('name', 'Karen Campus')->firstOrFail();
        $this->cbc = Curriculum::where('name', 'CBC')->value('id');
        $this->cambridge = Curriculum::where('name', 'Cambridge')->value('id');
    }

    private function grade(string $name): int
    {
        return Grade::where('name', $name)->value('id');
    }

    private function classAt(Campus $campus): SchoolClass
    {
        return SchoolClass::where('campus_id', $campus->id)->orderBy('id')->firstOrFail();
    }

    private function learnerBody(int $classId, string $admissionNo = 'NEW-1'): array
    {
        return [
            'admission_no' => $admissionNo, 'first_name' => 'New', 'last_name' => 'Learner', 'school_class_id' => $classId,
            'guardians' => [['name' => 'Parent', 'phone' => '0722123456']],
        ];
    }

    public function test_school_can_be_created_with_campuses(): void
    {
        $this->actingAs($this->super)->postJson('/api/schools', [
            'name' => 'Twin School',
            'level_ids' => [Level::value('id')],
            'campuses' => [
                ['name' => 'East', 'curriculum_ids' => [$this->cbc], 'head_teacher' => 'Ms. East'],
                ['name' => 'West', 'curriculum_ids' => [$this->cambridge]],
            ],
        ])->assertCreated()
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(2, 'campuses')
            ->assertJsonPath('campuses.0.head_teacher', 'Ms. East')
            ->assertJsonPath('campuses.1.curricula.0.name', 'Cambridge')
            ->assertJsonCount(2, 'curricula');
    }

    public function test_school_needs_curricula_or_campuses_with_curricula(): void
    {
        $body = ['name' => 'X', 'level_ids' => [Level::value('id')]];

        $this->actingAs($this->super)->postJson('/api/schools', $body)->assertJsonValidationErrors('curriculum_ids');
        $this->postJson('/api/schools', [...$body, 'campuses' => []])->assertJsonValidationErrors('curriculum_ids');
        $this->postJson('/api/schools', [...$body, 'campuses' => [['name' => 'A', 'curriculum_ids' => []]]])
            ->assertJsonValidationErrors('campuses.0.curriculum_ids');
        $this->postJson('/api/schools', [...$body, 'campuses' => [
            ['name' => 'A', 'curriculum_ids' => [$this->cbc]], ['name' => 'a', 'curriculum_ids' => [$this->cbc]],
        ]])->assertJsonValidationErrors('campuses.0.name');
    }

    public function test_first_campus_takes_in_existing_records_and_later_ones_do_not(): void
    {
        $school = School::where('code', 'SCH-A')->firstOrFail();
        $url = "/api/schools/{$school->id}/campuses";

        // Its classes follow CBC, so CBC can't be left out. Nothing is half-saved.
        $this->actingAs($this->super)->postJson($url, ['name' => 'Main', 'curriculum_ids' => [$this->cambridge]])
            ->assertJsonValidationErrors('curriculum_ids');
        $this->assertFalse($school->hasCampuses());
        $this->assertSame(0, $school->classes()->whereNotNull('campus_id')->count());

        $main = $this->postJson($url, ['name' => 'Main', 'curriculum_ids' => [$this->cbc]])->assertCreated()->json('id');
        $this->assertSame(0, $school->classes()->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', '!=', $main))->count());
        $this->assertSame(0, $school->teachers()->whereNull('campus_id')->count());
        $this->getJson("/api/schools/{$school->id}/learners?campus_id={$main}")->assertJsonPath('total', 10);

        $second = $this->postJson($url, ['name' => 'Second', 'curriculum_ids' => [$this->cambridge]])->assertCreated()->json('id');
        $this->assertSame(0, $school->classes()->where('campus_id', $second)->count());
        $this->postJson($url, ['name' => 'Second', 'curriculum_ids' => [$this->cbc]])->assertJsonValidationErrors('name');
    }

    public function test_campus_curricula_drive_the_schools_and_used_ones_cannot_be_removed(): void
    {
        $url = "/api/campuses/{$this->karen->id}";

        $this->actingAs($this->super)->putJson($url, ['name' => 'Karen', 'curriculum_ids' => [$this->cambridge]])
            ->assertJsonValidationErrors('curriculum_ids');
        $this->putJson($url, ['name' => 'Karen', 'curriculum_ids' => [$this->cbc]])->assertOk();
        $this->assertSame(['CBC'], $this->kianda->curricula()->pluck('name')->all());

        // curriculum_ids on the school itself is ignored while it has campuses.
        $this->putJson("/api/schools/{$this->kianda->id}", [
            'name' => 'Kianda', 'level_ids' => [Level::value('id')], 'curriculum_ids' => [$this->cambridge],
        ])->assertOk()->assertJsonPath('curricula.0.name', 'CBC')->assertJsonCount(1, 'curricula');
    }

    public function test_only_an_empty_campus_can_be_deleted(): void
    {
        $this->actingAs($this->super)->deleteJson("/api/campuses/{$this->karen->id}")->assertStatus(422);

        $empty = $this->postJson("/api/schools/{$this->kianda->id}/campuses", ['name' => 'Oops', 'curriculum_ids' => [$this->cbc]])->json('id');
        $this->deleteJson("/api/campuses/{$empty}")->assertOk();
        $this->assertNull(Campus::find($empty));
    }

    public function test_class_follows_its_campus_curriculum_teacher_and_uniqueness(): void
    {
        $url = "/api/schools/{$this->kianda->id}/classes";
        $thigiriTeacher = Teacher::where('campus_id', $this->thigiri->id)->value('id');

        $this->actingAs($this->super)->postJson($url, ['grade_id' => $this->grade('Year 1')])->assertJsonValidationErrors('campus_id');
        $this->postJson($url, ['campus_id' => $this->thigiri->id, 'grade_id' => $this->grade('Year 1')])->assertJsonValidationErrors('grade_id');
        $this->postJson($url, ['campus_id' => $this->karen->id, 'grade_id' => $this->grade('Year 1')])
            ->assertCreated()->assertJsonPath('campus.name', 'Karen Campus');
        $this->postJson($url, ['campus_id' => $this->karen->id, 'grade_id' => $this->grade('Grade 2'), 'class_teacher_id' => $thigiriTeacher])
            ->assertJsonValidationErrors('class_teacher_id');
        $this->postJson($url, ['campus_id' => $this->karen->id, 'grade_id' => $this->grade('Grade 1'), 'stream' => 'Blue'])
            ->assertJsonValidationErrors('grade_id');
    }

    public function test_school_without_campuses_takes_no_campus_and_rejects_duplicate_classes(): void
    {
        $school = School::where('code', 'SCH-A')->firstOrFail();
        $url = "/api/schools/{$school->id}/classes";

        $this->actingAs($this->super)->postJson($url, ['campus_id' => $this->karen->id, 'grade_id' => $this->grade('Grade 3')])
            ->assertJsonValidationErrors('campus_id');
        $this->postJson($url, ['campus_id' => null, 'grade_id' => $this->grade('Grade 3')])->assertCreated();
        $this->postJson($url, ['grade_id' => $this->grade('Grade 3')])->assertJsonValidationErrors('grade_id');
    }

    public function test_moving_a_class_takes_its_teacher_along_unless_they_lead_another(): void
    {
        $class = $this->classAt($this->thigiri);
        $teacher = $class->classTeacher;
        $body = ['campus_id' => $this->karen->id, 'grade_id' => $this->grade('Grade 2'), 'stream' => 'Blue', 'class_teacher_id' => $teacher->id];

        $other = $this->kianda->classes()->create(['campus_id' => $this->thigiri->id, 'grade_id' => $this->grade('Grade 5'), 'class_teacher_id' => $teacher->id]);
        $this->actingAs($this->super)->putJson("/api/classes/{$class->id}", $body)->assertJsonValidationErrors('class_teacher_id');

        $other->update(['class_teacher_id' => null]);
        $this->putJson("/api/classes/{$class->id}", $body)->assertOk()->assertJsonPath('campus.name', 'Karen Campus');
        $this->assertSame($this->karen->id, $teacher->fresh()->campus_id);
        $this->getJson("/api/schools/{$this->kianda->id}/learners?campus_id={$this->karen->id}")->assertJsonPath('total', 4);
    }

    public function test_teacher_belongs_to_one_campus_and_moves_only_without_a_class(): void
    {
        $url = "/api/schools/{$this->kianda->id}/teachers";
        $body = ['name' => 'T', 'phone' => '0722000999', 'staff_no' => 'KS-9'];

        $this->actingAs($this->super)->postJson($url, $body)->assertJsonValidationErrors('campus_id');
        $this->postJson($url, [...$body, 'campus_id' => $this->karen->id, 'class_id' => $this->classAt($this->thigiri)->id])
            ->assertJsonValidationErrors('class_id');
        $id = $this->postJson($url, [...$body, 'campus_id' => $this->karen->id])->assertCreated()
            ->assertJsonPath('teacher.campus.name', 'Karen Campus')->json('teacher.id');

        $this->putJson("/api/teachers/{$id}", [...$body, 'campus_id' => $this->thigiri->id])->assertOk();
        $this->assertSame($this->thigiri->id, Teacher::find($id)->campus_id);

        $leader = $this->classAt($this->thigiri)->classTeacher;
        $this->putJson("/api/teachers/{$leader->id}", ['name' => 'L', 'email' => 'l@example.com', 'staff_no' => $leader->staff_no, 'campus_id' => $this->karen->id])
            ->assertJsonValidationErrors('campus_id');
    }

    public function test_learner_moves_between_campuses_only_for_someone_managing_both(): void
    {
        $learner = Learner::where('admission_no', 'KAREN-1')->firstOrFail();
        $target = ['school_class_id' => $this->classAt($this->thigiri)->id];

        $this->actingAs($this->karenAdmin)->postJson("/api/learners/{$learner->id}/transfer", $target)->assertStatus(422);
        $this->postJson("/api/classes/{$this->classAt($this->karen)->id}/promote", ['target_class_id' => $target['school_class_id']])->assertStatus(422);
        $this->assertSame($this->classAt($this->karen)->id, $learner->fresh()->school_class_id);

        $this->actingAs($this->super)->postJson("/api/learners/{$learner->id}/transfer", $target)
            ->assertOk()->assertJsonPath('school_class.campus.name', 'Thigiri Campus');
        $this->actingAs($this->karenAdmin)->getJson("/api/learners/{$learner->id}")->assertForbidden();
    }

    public function test_import_is_for_one_campus_and_cannot_touch_another(): void
    {
        $url = "/api/schools/{$this->kianda->id}/imports";
        $json = ['Accept' => 'application/json'];
        $learners = fn () => UploadedFile::fake()->createWithContent('l.csv',
            "admission_no,first_name,last_name,grade,stream,guardian_name,guardian_phone\n"
            ."K-100,Ann,Mwende,Grade 1,Blue,Parent,0722111222\n"
            ."THIGIRI-1,Hijack,Attempt,Grade 1,Blue,Parent,0722111222\n");

        $this->actingAs($this->karenAdmin)->post("{$url}/learners", ['file' => $learners()], $json)->assertJsonValidationErrors('campus_id');
        $this->post("{$url}/learners", ['file' => $learners(), 'campus_id' => $this->thigiri->id], $json)->assertJsonValidationErrors('campus_id');
        $this->post("{$url}/learners", ['file' => $learners(), 'campus_id' => $this->karen->id], $json)
            ->assertOk()->assertJsonPath('valid_rows', 1)->assertJsonPath('errors.0.reference', 'THIGIRI-1');

        $this->assertSame($this->classAt($this->karen)->id, Learner::where('admission_no', 'K-100')->value('school_class_id'));
        $this->assertSame('Thigiri', Learner::where('admission_no', 'THIGIRI-1')->value('first_name'));

        $teachers = UploadedFile::fake()->createWithContent('t.csv',
            "staff_no,first_name,last_name,phone\nKS-50,New,Teacher,0733111222\nKS-THIGIRI,Hijack,Attempt,0733111333\n");
        $this->post("{$url}/teachers", ['file' => $teachers, 'campus_id' => $this->karen->id], $json)
            ->assertOk()->assertJsonPath('valid_rows', 1)->assertJsonPath('errors.0.reference', 'KS-THIGIRI');
        $this->assertSame($this->karen->id, Teacher::where('staff_no', 'KS-50')->value('campus_id'));

        $this->actingAs($this->super)->post("{$url}/learners", ['file' => $learners(), 'campus_id' => $this->thigiri->id], $json)->assertOk();
        $this->getJson($url)->assertJsonCount(3);
        $this->actingAs($this->karenAdmin)->getJson($url)->assertJsonCount(2);
    }

    public function test_campus_admin_lists_hold_only_their_campus(): void
    {
        $base = "/api/schools/{$this->kianda->id}";
        $range = 'from='.today()->startOfMonth()->toDateString().'&to='.today()->toDateString();
        $this->actingAs($this->karenAdmin);

        $this->getJson('/api/schools')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.can_manage', false)->assertJsonPath('0.learner_count', 2)
            ->assertJsonPath('0.class_count', 1)->assertJsonPath('0.teacher_count', 1)->assertJsonCount(1, '0.campuses');
        $this->getJson($base)->assertOk()->assertJsonPath('learner_count', 2)->assertJsonCount(1, 'campuses');
        $this->getJson("{$base}/campuses")->assertOk()->assertJsonCount(1)->assertJsonPath('0.learner_count', 2);

        // Asking for the other campus by id must not widen the list.
        foreach (['', "?campus_id={$this->thigiri->id}"] as $i => $filter) {
            $expected = $i === 0 ? 1 : 0;
            $this->getJson("{$base}/classes{$filter}")->assertOk()->assertJsonCount($expected);
            $this->getJson("{$base}/teachers{$filter}")->assertOk()->assertJsonCount($expected);
            $this->getJson("{$base}/learners{$filter}")->assertOk()->assertJsonPath('total', $expected * 2);
            $this->getJson("{$base}/today{$filter}")->assertOk()->assertJsonCount($expected, 'classes');
            $this->getJson("/api/reports/schools/{$this->kianda->id}?{$range}".str_replace('?', '&', $filter))
                ->assertOk()->assertJsonCount($expected, 'classes');
        }
        $this->getJson("{$base}/learners?search=Thigiri")->assertJsonPath('total', 0);
        $this->getJson("{$base}/teachers?search=Thigiri")->assertJsonCount(0);

        // An absent Thigiri learner stays out of Karen's frequent-absence report.
        $register = Register::create(['school_class_id' => $this->classAt($this->thigiri)->id, 'date' => today()->toDateString(), 'status' => 'signed']);
        $register->entries()->create(['learner_id' => Learner::where('admission_no', 'THIGIRI-1')->value('id'), 'status' => 'absent']);
        $report = "/api/reports/schools/{$this->kianda->id}/frequent-absence?{$range}&threshold=80";
        $this->getJson($report)->assertOk()->assertJsonCount(0, 'learners');
        $this->getJson('/api/schools')->assertJsonPath('0.today.recorded', 0);
        $this->actingAs($this->super)->getJson($report)->assertJsonCount(1, 'learners')->assertJsonPath('learners.0.campus', 'Thigiri Campus');
    }

    public function test_campus_admin_is_refused_everything_of_another_campus(): void
    {
        $class = $this->classAt($this->thigiri);
        $learner = Learner::where('admission_no', 'THIGIRI-1')->firstOrFail();
        $register = Register::create(['school_class_id' => $class->id, 'date' => today()->toDateString(), 'status' => 'signed']);
        $range = 'from='.today()->toDateString().'&to='.today()->toDateString();
        $this->actingAs($this->karenAdmin);

        foreach ([
            ['GET', "classes/{$class->id}/register"],
            ['GET', "reports/classes/{$class->id}?{$range}"],
            ['GET', "reports/learners/{$learner->id}?{$range}"],
            ['PUT', "classes/{$class->id}"],
            ['POST', "classes/{$class->id}/promote"],
            ['PUT', "teachers/{$class->class_teacher_id}"],
            ['POST', "teachers/{$class->class_teacher_id}/reset-password"],
            ['GET', "learners/{$learner->id}"],
            ['PUT', "learners/{$learner->id}"],
            ['POST', "learners/{$learner->id}/transfer"],
            ['POST', "learners/{$learner->id}/left"],
            ['POST', "registers/{$register->id}/unlock"],
            // Whole-school actions, including on their own campus
            ['POST', 'schools'],
            ['PUT', "schools/{$this->kianda->id}"],
            ['POST', "schools/{$this->kianda->id}/logo"],
            ['PATCH', "schools/{$this->kianda->id}/active"],
            ['POST', "schools/{$this->kianda->id}/campuses"],
            ['PUT', "campuses/{$this->karen->id}"],
            ['DELETE', "campuses/{$this->karen->id}"],
            // A school they have nothing to do with
            ['GET', 'schools/'.School::where('code', 'SCH-A')->value('id')],
            ['GET', 'schools/'.School::where('code', 'SCH-A')->value('id').'/learners'],
        ] as [$method, $path]) {
            $this->assertSame(403, $this->json($method, "/api/{$path}")->status(), "{$method} {$path}");
        }

        $this->postJson('/api/holidays', ['date' => '2027-05-05', 'name' => 'X', 'school_id' => $this->kianda->id])->assertForbidden();
        $this->postJson('/api/grades', ['school_id' => $this->kianda->id, 'curriculum_id' => $this->cbc, 'name' => 'Play'])->assertForbidden();

        $base = "/api/schools/{$this->kianda->id}";
        $this->postJson("{$base}/classes", ['campus_id' => $this->thigiri->id, 'grade_id' => $this->grade('Grade 2')])->assertJsonValidationErrors('campus_id');
        $this->postJson("{$base}/teachers", ['campus_id' => $this->thigiri->id, 'name' => 'T', 'phone' => '0722000999', 'staff_no' => 'Z'])->assertJsonValidationErrors('campus_id');
        $this->postJson("{$base}/learners", $this->learnerBody($class->id))->assertJsonValidationErrors('school_class_id');
    }

    public function test_campus_admin_runs_their_own_campus(): void
    {
        $base = "/api/schools/{$this->kianda->id}";
        $class = $this->classAt($this->karen);
        $this->actingAs($this->karenAdmin);

        $this->postJson("{$base}/classes", ['campus_id' => $this->karen->id, 'grade_id' => $this->grade('Year 2')])->assertCreated();
        $this->postJson("{$base}/teachers", ['campus_id' => $this->karen->id, 'name' => 'T', 'phone' => '0722000999', 'staff_no' => 'Z'])->assertCreated();
        $id = $this->postJson("{$base}/learners", $this->learnerBody($class->id))->assertCreated()->json('id');
        $this->putJson("/api/learners/{$id}", $this->learnerBody($class->id, 'NEW-2'))->assertOk();
        $this->getJson("/api/classes/{$class->id}/register")->assertOk()->assertJsonPath('class.campus', 'Karen Campus');
        $this->putJson("/api/classes/{$class->id}", ['campus_id' => $this->thigiri->id])->assertJsonValidationErrors('campus_id');
    }

    public function test_super_admin_assigns_campuses_and_whole_school_wins(): void
    {
        $body = ['name' => 'Karen Admin', 'email' => $this->karenAdmin->email, 'campus_ids' => [$this->thigiri->id, $this->karen->id]];
        $url = "/api/admins/{$this->karenAdmin->id}";

        $this->actingAs($this->super)->putJson($url, $body)->assertOk()->assertJsonCount(2, 'campuses');
        $this->putJson($url, [...$body, 'school_ids' => [$this->kianda->id]])->assertOk()
            ->assertJsonCount(0, 'campuses')->assertJsonCount(1, 'schools');
        $this->actingAs($this->karenAdmin->fresh())->getJson("/api/schools/{$this->kianda->id}/classes")->assertJsonCount(2);
    }

    public function test_teacher_portal_shows_the_campus(): void
    {
        $this->actingAs(User::where('email', 'karenteacher@example.com')->firstOrFail());

        $this->getJson('/api/my/classes')->assertOk()->assertJsonPath('0.campus.name', 'Karen Campus');
        $this->getJson("/api/classes/{$this->classAt($this->thigiri)->id}/register")->assertForbidden();
    }
}
