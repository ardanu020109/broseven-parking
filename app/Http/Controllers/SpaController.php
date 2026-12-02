<?php

namespace App\Http\Controllers;

use App\Services\WebsiteSettingsService;
use Illuminate\Contracts\View\View;

/**
 * Halaman HTML pertama aplikasi (SPA). Data merek (nama, logo, favicon) ikut
 * tertanam sehingga tidak ada kedipan nama atau logo lama saat halaman dimuat.
 */
class SpaController extends Controller
{
    public function __invoke(WebsiteSettingsService $website): View
    {
        return view('app', ['site' => $website->site()]);
    }
}
