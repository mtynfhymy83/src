<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Traits\CacheInvalidationTrait;
use App\Database\Cache;

class SettingController extends Controller
{
    use CacheInvalidationTrait;

    /**
     * Get all settings
     * GET /v1/admin/api/settings
     */
    public function index($request = null): array
    {
        // Aggressive caching - 30 minutes
        $cacheKey = 'admin_settings_all';
        $settings = Cache::get($cacheKey);

        if ($settings === null) {
            $settingsData = $this->queryBuilder->table('settings')
                ->cache(1800) // 30 minutes
                ->getAll()
                ->execute();

            // Convert to key-value array for easier access
            $settings = [];
            if ($settingsData && is_array($settingsData)) {
                foreach ($settingsData as $setting) {
                    $settings[$setting->key] = $setting->value;
                }
            }

            Cache::set($cacheKey, $settings, 1800);
        }

        return $this->sendResponse($settings, "تنظیمات با موفقیت دریافت شد");
    }

    /**
     * Get specific setting
     * GET /v1/admin/api/settings/{key}
     */
    public function show($key, $request = null): array
    {
        $cacheKey = "admin_setting_{$key}";
        $setting = Cache::get($cacheKey);

        if ($setting === null) {
            $setting = $this->queryBuilder->table('settings')
                ->where('key', '=', $key)
                ->cache(1800) // 30 minutes
                ->get()
                ->execute();

            if ($setting) {
                Cache::set($cacheKey, $setting, 1800);
            }
        }

        if (!$setting) {
            return $this->sendResponse(null, "تنظیمات یافت نشد", true, 404);
        }

        return $this->sendResponse($setting, "تنظیمات با موفقیت دریافت شد");
    }

    /**
     * Update setting
     * PUT /v1/admin/api/settings/{key}
     */
    public function update($key, $request): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }

        $this->validate([
            'value||required',
        ], $request);

        // Check if setting exists
        $setting = $this->queryBuilder->table('settings')
            ->where('key', '=', $key)
            ->get()
            ->execute();

        if (!$setting) {
            return $this->sendResponse(null, "تنظیمات یافت نشد", true, 404);
        }

        $updateData = [
            'value' => $request->value,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $success = $this->queryBuilder->table('settings')
            ->where('key', '=', $key)
            ->update($updateData)
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در به‌روزرسانی تنظیمات", true, 500);
        }

        // Get updated setting
        $updatedSetting = $this->queryBuilder->table('settings')
            ->where('key', '=', $key)
            ->get()
            ->execute();

        // Invalidate cache
        Cache::delete("admin_setting_{$key}");
        Cache::delete('admin_settings_all');
        $this->clearAdminCache();

        return $this->sendResponse($updatedSetting, "تنظیمات با موفقیت به‌روزرسانی شد");
    }

    /**
     * Create/update multiple settings
     * POST /v1/admin/api/settings
     */
    public function store($request): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }

        $this->validate([
            'settings||required|array',
        ], $request);

        $settings = is_array($request->settings) ? $request->settings : [];
        $updated = [];
        $created = [];

        foreach ($settings as $key => $value) {
            // Check if setting exists
            $existing = $this->queryBuilder->table('settings')
                ->where('key', '=', $key)
                ->get()
                ->execute();

            if ($existing) {
                // Update existing
                $this->queryBuilder->table('settings')
                    ->where('key', '=', $key)
                    ->update([
                        'value' => $value,
                        'updated_at' => date('Y-m-d H:i:s')
                    ])
                    ->execute();
                $updated[] = $key;
            } else {
                // Create new
                $this->queryBuilder->table('settings')->insert([
                    'key' => $key,
                    'value' => $value,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s')
                ])->execute();
                $created[] = $key;
            }

            // Invalidate cache for this key
            Cache::delete("admin_setting_{$key}");
        }

        // Invalidate all settings cache
        Cache::delete('admin_settings_all');
        $this->clearAdminCache();

        return $this->sendResponse([
            'updated' => $updated,
            'created' => $created,
            'total' => count($settings)
        ], "تنظیمات با موفقیت ذخیره شدند");
    }
}

