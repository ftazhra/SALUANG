<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Services\SchoolAccessService;
use App\Services\TeacherMaterialFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MaterialChapterIndexController extends Controller
{
    public function index(
        Request $request,
        SchoolAccessService $schoolAccess,
        TeacherMaterialFeedService $materialFeed
    ): JsonResponse {
        abort_unless(
            $request->user()?->role === 'guru',
            403,
            'Halaman ini hanya untuk Guru.'
        );

        return response()->json(
            $materialFeed->forTeacher($request, $schoolAccess)
        );
    }
}
