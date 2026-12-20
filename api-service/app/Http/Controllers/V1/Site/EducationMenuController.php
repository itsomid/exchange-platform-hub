<?php

namespace App\Http\Controllers\V1\Site;

use App\Http\Controllers\Controller;
use App\Services\Site\EducationMenuCache;
use Illuminate\Http\JsonResponse;

class EducationMenuController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'data' => EducationMenuCache::get(),
        ]);
    }
}
