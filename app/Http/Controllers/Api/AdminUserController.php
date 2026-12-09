<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Super Admin only: manage Admin accounts and the schools each one runs. */
class AdminUserController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            User::whereIn('role', [UserRole::Admin->value, UserRole::SuperAdmin->value])
                ->with('schools:id,name')
                ->orderBy('name')
                ->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $password = $this->temporaryPassword();

        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => self::normalisePhone($data['phone'] ?? null),
            'role' => $data['role'] ?? UserRole::Admin->value,
            'password' => $password,
            'must_change_password' => true,
        ]);
        $user->schools()->sync($data['school_ids'] ?? []);

        AuditLog::record('admin_created', $user, null, $user->only(['name', 'email', 'role']));

        return response()->json([
            'user' => $user->load('schools:id,name'),
            'temporary_password' => $password,
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_if($user->isTeacher(), 404);

        $data = $this->validated($request, $user);
        $old = $user->only(['name', 'email', 'phone', 'role', 'is_active']);

        $user->update([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => self::normalisePhone($data['phone'] ?? null),
            'role' => $data['role'] ?? $user->role->value,
            'is_active' => $data['is_active'] ?? $user->is_active,
        ]);
        $user->schools()->sync($data['school_ids'] ?? []);

        if (! $user->is_active) {
            $user->tokens()->delete();
        }

        AuditLog::record('admin_updated', $user, $old, $user->only(array_keys($old)));

        return response()->json($user->load('schools:id,name'));
    }

    public function resetPassword(User $user): JsonResponse
    {
        abort_if($user->isTeacher(), 404);

        $password = $this->temporaryPassword();
        $user->forceFill(['password' => $password, 'must_change_password' => true])->save();
        $user->tokens()->delete();
        AuditLog::record('password_reset', $user);

        return response()->json(['temporary_password' => $password]);
    }

    private function validated(Request $request, ?User $user = null): array
    {
        $request->merge(['phone' => self::normalisePhone($request->input('phone'))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'phone' => ['nullable', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($user?->id)],
            'role' => ['nullable', Rule::in([UserRole::Admin->value, UserRole::SuperAdmin->value])],
            'is_active' => ['nullable', 'boolean'],
            'school_ids' => ['nullable', 'array'],
            'school_ids.*' => ['integer', 'exists:schools,id'],
        ]);
    }
}
