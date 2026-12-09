<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Curriculum;
use App\Models\Grade;
use App\Models\Level;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Curricula, levels, grades and academic years used by the forms. */
class LookupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $schoolId = $request->integer('school_id') ?: null;

        return response()->json([
            'curricula' => Curriculum::orderBy('name')->get(['id', 'name']),
            'levels' => Level::orderBy('sort_order')->get(['id', 'name']),
            'grades' => Grade::availableTo($schoolId)
                ->with(['curriculum:id,name', 'level:id,name'])
                ->orderBy('curriculum_id')->orderBy('sort_order')->orderBy('name')
                ->get(),
            'academic_years' => AcademicYear::orderByDesc('start_date')->get(),
        ]);
    }

    public function storeCurriculum(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100', 'unique:curricula,name']]);
        $curriculum = Curriculum::create($data);
        AuditLog::record('curriculum_created', $curriculum, null, $data);

        return response()->json($curriculum, 201);
    }

    public function storeLevel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:levels,name'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);
        $level = Level::create($data);
        AuditLog::record('level_created', $level, null, $data);

        return response()->json($level, 201);
    }

    /** A custom grade name for one school, on top of the preset ones. */
    public function storeGrade(Request $request): JsonResponse
    {
        $data = $request->validate([
            'school_id' => ['required', 'exists:schools,id'],
            'curriculum_id' => ['required', 'exists:curricula,id'],
            'level_id' => ['nullable', 'exists:levels,id'],
            'name' => ['required', 'string', 'max:50',
                Rule::unique('grades')->where(fn ($q) => $q->where('curriculum_id', $request->input('curriculum_id'))
                    ->where(fn ($q) => $q->whereNull('school_id')->orWhere('school_id', $request->input('school_id')))),
            ],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        Gate::authorize('manage-school', (int) $data['school_id']);

        $grade = Grade::create([...$data, 'is_custom' => true, 'sort_order' => $data['sort_order'] ?? 100]);
        AuditLog::record('grade_created', $grade, null, $data);

        return response()->json($grade->load(['curriculum:id,name', 'level:id,name']), 201);
    }
}
