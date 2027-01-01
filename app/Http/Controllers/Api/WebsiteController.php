<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SiteContent;
use App\Models\SiteSlide;
use App\Models\SiteTeamMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Company website content (contract: frontend/docs/website-api.md). */
class WebsiteController extends Controller
{
    /** Public: every section plus the active slides and team members. */
    public function show(): JsonResponse
    {
        return response()->json([
            ...SiteContent::sections(),
            'slides' => SiteSlide::where('is_active', true)->ordered()->get()
                ->map(fn (SiteSlide $slide) => $slide->toPublicArray())->values(),
            'team_members' => SiteTeamMember::where('is_active', true)->ordered()->get()
                ->map(fn (SiteTeamMember $member) => $member->toPublicArray())->values(),
        ]);
    }

    /** Replace one section with the object sent. */
    public function update(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(SiteContent::rules($key));

        $old = SiteContent::section($key);
        $content = SiteContent::updateOrCreate(['key' => $key], ['data' => $data]);
        $new = SiteContent::section($key);

        AuditLog::record('website_updated', $content, $old, $new);

        return response()->json($new);
    }

    public function slides(): JsonResponse
    {
        return response()->json(SiteSlide::ordered()->get());
    }

    public function storeSlide(Request $request): JsonResponse
    {
        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'caption' => ['nullable', 'string', 'max:150'],
        ]);

        $slide = SiteSlide::create([
            'image_path' => $request->file('image')->store('slides', 'public'),
            'caption' => $data['caption'] ?? null,
            'sort_order' => (SiteSlide::max('sort_order') ?? -1) + 1,
            'is_active' => true,
        ]);

        AuditLog::record('website_slide_added', $slide, null, ['caption' => $slide->caption, 'image_path' => $slide->image_path]);

        return response()->json($slide->refresh(), 201);
    }

    public function updateSlide(Request $request, SiteSlide $slide): JsonResponse
    {
        $data = $request->validate([
            'caption' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $old = $slide->only(array_keys($data));
        $slide->update($data);

        AuditLog::record('website_slide_updated', $slide, $old, $slide->only(array_keys($data)));

        return response()->json($slide);
    }

    /** Put the slides in the order given; the list must hold every slide id once. */
    public function orderSlides(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct', 'exists:site_slides,id'],
        ]);

        $ids = array_map('intval', $data['ids']);
        $all = SiteSlide::pluck('id')->all();
        if (count($ids) !== count($all) || array_diff($all, $ids)) {
            throw ValidationException::withMessages(['ids' => 'The list must contain every slide once.']);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                SiteSlide::whereKey($id)->update(['sort_order' => $position]);
            }
        });

        AuditLog::record('website_slides_reordered', null, null, ['ids' => $ids]);

        return response()->json(SiteSlide::ordered()->get());
    }

    public function destroySlide(SiteSlide $slide): Response
    {
        Storage::disk('public')->delete($slide->image_path);
        $slide->delete();

        AuditLog::record('website_slide_deleted', $slide, ['caption' => $slide->caption, 'image_path' => $slide->image_path]);

        return response()->noContent();
    }
}
