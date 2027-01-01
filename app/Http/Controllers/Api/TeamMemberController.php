<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SiteTeamMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** People on the website's Team page (contract: frontend/docs/website-api.md). */
class TeamMemberController extends Controller
{
    private const PHOTO_RULES = ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

    public function index(): JsonResponse
    {
        return response()->json(SiteTeamMember::ordered()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'role' => ['required', 'string', 'max:150'],
            'bio' => ['nullable', 'string', 'max:5000'],
            'photo' => ['nullable', ...self::PHOTO_RULES],
        ]);

        $member = SiteTeamMember::create([
            'name' => $data['name'],
            'role' => $data['role'],
            'bio' => $data['bio'] ?? null,
            'photo_path' => $request->file('photo')?->store('team', 'public'),
            'sort_order' => (SiteTeamMember::max('sort_order') ?? -1) + 1,
            'is_active' => true,
        ]);

        AuditLog::record('website_team_member_added', $member, null, $member->only(['name', 'role', 'bio', 'photo_path']));

        return response()->json($member->refresh(), 201);
    }

    public function update(Request $request, SiteTeamMember $member): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'role' => ['sometimes', 'required', 'string', 'max:150'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $old = $member->only(array_keys($data));
        $member->update($data);

        AuditLog::record('website_team_member_updated', $member, $old, $member->only(array_keys($data)));

        return response()->json($member);
    }

    /** Add or replace the photo. Its own POST route because PHP does not read uploads on PUT. */
    public function storePhoto(Request $request, SiteTeamMember $member): JsonResponse
    {
        $request->validate(['photo' => ['required', ...self::PHOTO_RULES]]);

        return $this->changePhoto($member, $request->file('photo')->store('team', 'public'));
    }

    public function destroyPhoto(SiteTeamMember $member): JsonResponse
    {
        return $this->changePhoto($member, null);
    }

    /** Put the people in the order given; the list must hold every id once. */
    public function order(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct', 'exists:site_team_members,id'],
        ]);

        $ids = array_map('intval', $data['ids']);
        $all = SiteTeamMember::pluck('id')->all();
        if (count($ids) !== count($all) || array_diff($all, $ids)) {
            throw ValidationException::withMessages(['ids' => 'The list must contain every team member once.']);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                SiteTeamMember::whereKey($id)->update(['sort_order' => $position]);
            }
        });

        AuditLog::record('website_team_members_reordered', null, null, ['ids' => $ids]);

        return response()->json(SiteTeamMember::ordered()->get());
    }

    public function destroy(SiteTeamMember $member): Response
    {
        $member->delete();
        $this->deleteFile($member->photo_path);

        AuditLog::record('website_team_member_deleted', $member, $member->only(['name', 'role', 'bio', 'photo_path']));

        return response()->noContent();
    }

    private function changePhoto(SiteTeamMember $member, ?string $path): JsonResponse
    {
        $old = $member->photo_path;
        $member->update(['photo_path' => $path]);
        $this->deleteFile($old);

        AuditLog::record('website_team_member_updated', $member, ['photo_path' => $old], ['photo_path' => $path]);

        return response()->json($member);
    }

    private function deleteFile(?string $path): void
    {
        if ($path) {
            Storage::disk('public')->delete($path);
        }
    }
}
