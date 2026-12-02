<?php

namespace App\Http\Controllers;

use App\Services\WebsiteSettingsService;
use Illuminate\Http\JsonResponse;

/** Data beranda publik. Tidak butuh login dan tidak memuat data internal. */
class PublicSiteController extends Controller
{
    public function home(WebsiteSettingsService $website): JsonResponse
    {
        return response()->json($website->publicHome());
    }
}
