<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\UpdateWebsiteSettingsRequest;
use App\Http\Requests\SuperAdmin\UploadWebsiteImageRequest;
use App\Services\WebsiteSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebsiteSettingController extends Controller
{
    public function show(WebsiteSettingsService $website): JsonResponse
    {
        return response()->json($website->adminPayload());
    }

    /** Hanya kolom yang dikirim yang diubah, dan hanya yang lolos validasi. */
    public function update(UpdateWebsiteSettingsRequest $request, WebsiteSettingsService $website): JsonResponse
    {
        $website->update($request->user(), $request->validated());

        return response()->json($website->adminPayload());
    }

    public function uploadImage(UploadWebsiteImageRequest $request, string $kind, WebsiteSettingsService $website): JsonResponse
    {
        $website->storeImage($request->user(), $kind, $request->file('image'));

        return response()->json($website->adminPayload());
    }

    public function removeImage(Request $request, string $kind, WebsiteSettingsService $website): JsonResponse
    {
        $website->removeImage($request->user(), $kind);

        return response()->json($website->adminPayload());
    }
}
