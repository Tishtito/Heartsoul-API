<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Sign in with email or phone number plus password.
     * `app` is "admin" (Super Admin / Admin) or "portal" (class teachers).
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'app' => ['required', 'in:admin,portal'],
        ]);

        $login = trim($data['login']);
        $user = str_contains($login, '@')
            ? User::where('email', strtolower($login))->first()
            : User::where('phone', self::normalisePhone($login))->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['login' => 'The email/phone or password is incorrect.']);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages(['login' => 'This account has been deactivated. Contact your administrator.']);
        }

        $allowed = $data['app'] === 'portal'
            ? [UserRole::Teacher]
            : [UserRole::SuperAdmin, UserRole::Admin];

        if (! in_array($user->role, $allowed, true)) {
            throw ValidationException::withMessages([
                'login' => $data['app'] === 'portal'
                    ? 'This portal is for class teachers. Please use the admin site.'
                    : 'This site is for administrators. Please use the teacher portal.',
            ]);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $user->createToken($data['app'])->plainTextToken;

        auth()->setUser($user);
        AuditLog::record('login', $user);

        return response()->json([
            'token' => $token,
            'user' => $this->payload($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->payload($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ]);

        $user = $request->user();
        $user->forceFill([
            'password' => $data['password'],
            'must_change_password' => false,
        ])->save();

        AuditLog::record('password_changed', $user);

        return response()->json(['message' => 'Password changed.', 'user' => $this->payload($user)]);
    }

    private function payload(User $user): array
    {
        $user->loadMissing(['schools:id,name', 'teacher.school:id,name', 'teacher.classes.grade']);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'must_change_password' => $user->must_change_password,
            'schools' => $user->isAdmin() ? $user->schools->map->only(['id', 'name'])->values() : [],
            'teacher' => $user->teacher ? [
                'id' => $user->teacher->id,
                'staff_no' => $user->teacher->staff_no,
                'school' => $user->teacher->school?->only(['id', 'name']),
                'classes' => $user->teacher->classes->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            ] : null,
        ];
    }
}
