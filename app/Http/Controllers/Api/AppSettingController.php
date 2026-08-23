<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\AppSettingResource;
use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppSettingController extends BaseController
{
    /**
     * Display a listing of settings.
     */
    public function index(Request $request): JsonResponse
    {
        // AppSetting::getAll() returns a flat {key: typed_value} map, built
        // for server-side config reads. The admin Settings screen needs
        // each setting's key/type/description/group to render and validate
        // its input — that's AppSettingResource, matching the frontend's
        // AppSetting type — so a flat map here crashed the page's
        // `.forEach` the moment any row existed (`app_settings` was empty
        // until DiscountSettingSeeder ran, which is why this went unnoticed).
        $query = AppSetting::query();

        if (! $request->user()->isAdmin()) {
            $query->where('is_public', true);
        }

        return $this->sendResponse(
            AppSettingResource::collection($query->get()),
            'Paramètres récupérés avec succès.'
        );
    }

    /**
     * Update settings (admin only).
     */
    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'settings' => 'required|array',
            'settings.*.key' => 'required|string|exists:app_settings,key',
            'settings.*.value' => 'required',
        ]);

        $updated = [];

        foreach ($request->settings as $settingData) {
            $setting = AppSetting::where('key', $settingData['key'])->first();

            if ($setting) {
                $setting->setTypedValue($settingData['value']);
                $setting->save();
                $updated[] = $setting->key;
            }
        }

        return $this->sendResponse(
            ['updated_keys' => $updated],
            'Paramètres mis à jour avec succès.'
        );
    }
}
