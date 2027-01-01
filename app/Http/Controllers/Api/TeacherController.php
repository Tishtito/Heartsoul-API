<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Mail\TeacherInvitation;
use App\Models\AuditLog;
use App\Models\ClassTeacherAssignment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TeacherController extends Controller
{
    public function index(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        $teachers = $school->teachers()
            ->visibleTo($request->user())
            ->forCampus($request->integer('campus_id') ?: null)
            ->with(['campus:id,name', 'user:id,name,email,phone,is_active,last_login_at', 'classes.grade'])
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->string('search').'%';
                $q->where(fn ($q) => $q->where('staff_no', 'like', $term)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term)));
            })
            ->get()
            ->sortBy('user.name')
            ->values();

        return response()->json($teachers);
    }

    /**
     * Creates the teacher's login with a temporary password they must change at first sign-in.
     * Teachers with an email address are sent a queued invitation containing it.
     */
    public function store(Request $request, School $school): JsonResponse
    {
        Gate::authorize('access-school', $school);

        $data = $this->validated($request, $school);
        $password = $this->temporaryPassword();

        $teacher = DB::transaction(function () use ($data, $school, $password) {
            $user = User::create([
                'name' => $data['name'],
                'email' => isset($data['email']) ? strtolower($data['email']) : null,
                'phone' => $data['phone'] ?? null,
                'role' => UserRole::Teacher->value,
                'password' => $password,
                'must_change_password' => true,
            ]);

            $teacher = $school->teachers()->create([
                'user_id' => $user->id,
                'campus_id' => $data['campus_id'] ?? null,
                'staff_no' => $data['staff_no'],
                'gender' => $data['gender'] ?? null,
            ]);

            if (! empty($data['class_id'])) {
                self::assignToClass($teacher, (int) $data['class_id']);
            }

            return $teacher;
        });

        AuditLog::record('teacher_created', $teacher, null, $data);

        $emailed = self::sendInvitation($teacher->user, $password);

        return response()->json([
            'teacher' => $teacher->load(['campus:id,name', 'user', 'classes.grade']),
            'temporary_password' => $password,
            'invitation_emailed' => $emailed,
        ], 201);
    }

    public function update(Request $request, Teacher $teacher): JsonResponse
    {
        Gate::authorize('manage-campus', [$teacher->school_id, $teacher->campus_id]);

        $data = $this->validated($request, $teacher->school, $teacher);
        $old = [...$teacher->user->only(['name', 'email', 'phone', 'is_active']), 'staff_no' => $teacher->staff_no, 'campus_id' => $teacher->campus_id];

        $campusId = isset($data['campus_id']) ? (int) $data['campus_id'] : $teacher->campus_id;
        if ($campusId !== $teacher->campus_id && $teacher->classes()->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'campus_id' => 'This teacher still leads a class at their current campus. Move the class, or give it another class teacher first.',
            ]);
        }

        DB::transaction(function () use ($teacher, $data, $campusId) {
            $teacher->user->update([
                'name' => $data['name'],
                'email' => isset($data['email']) ? strtolower($data['email']) : null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'] ?? $teacher->user->is_active,
            ]);
            $teacher->update(['campus_id' => $campusId, 'staff_no' => $data['staff_no'], 'gender' => $data['gender'] ?? null]);

            if (! $teacher->user->is_active) {
                $teacher->user->tokens()->delete();
            }
        });

        AuditLog::record('teacher_updated', $teacher, $old, $data);

        return response()->json($teacher->load(['campus:id,name', 'user', 'classes.grade']));
    }

    public function resetPassword(Teacher $teacher): JsonResponse
    {
        Gate::authorize('manage-campus', [$teacher->school_id, $teacher->campus_id]);

        $password = $this->temporaryPassword();
        $teacher->user->forceFill(['password' => $password, 'must_change_password' => true])->save();
        $teacher->user->tokens()->delete();
        AuditLog::record('password_reset', $teacher->user);

        return response()->json(['temporary_password' => $password]);
    }

    /** Queue the invitation email if the teacher has an email address. Returns whether one was queued. */
    public static function sendInvitation(User $user, string $password): bool
    {
        if (! $user->email) {
            return false;
        }

        Mail::to($user)->queue(new TeacherInvitation($user, $password));

        return true;
    }

    /** Make a teacher the class teacher of a class, keeping a dated history. */
    public static function assignToClass(Teacher $teacher, int $classId): void
    {
        $class = SchoolClass::where('school_id', $teacher->school_id)
            ->where('campus_id', $teacher->campus_id)->findOrFail($classId);

        if ((int) $class->class_teacher_id === $teacher->id) {
            return;
        }

        ClassTeacherAssignment::where('school_class_id', $class->id)->whereNull('to_date')->update(['to_date' => today()]);
        $class->update(['class_teacher_id' => $teacher->id]);
        ClassTeacherAssignment::create([
            'school_class_id' => $class->id,
            'teacher_id' => $teacher->id,
            'from_date' => today(),
        ]);
    }

    private function validated(Request $request, School $school, ?Teacher $teacher = null): array
    {
        $request->merge(['phone' => self::normalisePhone($request->input('phone'))]);

        // Validated first: the class must be at this campus.
        $campusId = $request->validate(['campus_id' => $this->campusRules($school, $request->user(), (bool) $teacher)])['campus_id']
            ?? $teacher?->campus_id;

        return $request->validate([
            'campus_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255', Rule::unique('users', 'email')->ignore($teacher?->user_id)],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($teacher?->user_id)],
            'staff_no' => ['required', 'string', 'max:50',
                Rule::unique('teachers', 'staff_no')->where('school_id', $school->id)->ignore($teacher?->id)],
            'gender' => ['nullable', 'in:male,female'],
            'class_id' => ['nullable', 'integer', Rule::in(SchoolClass::where('school_id', $school->id)->where('campus_id', $campusId)->pluck('id')->all())],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }
}
