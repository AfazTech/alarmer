<?php

namespace App\Modules\Delivery\Application;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ManagedProfiles
{
    public static function get(string $key): ?array
    {
        if (! preg_match('/^[a-z0-9_-]{1,64}$/D', $key)) {
            return null;
        }
        $catalog = config('alarmer.managed_providers', []);
        $profile = is_array($catalog) ? ($catalog[$key] ?? null) : null;
        if (! is_array($profile) || ($profile['enabled'] ?? true) !== true || ! is_string($profile['name'] ?? null) || ! in_array($profile['channel'] ?? null, ProviderInstances::CHANNELS, true) || ! is_int($profile['version'] ?? null) || $profile['version'] < 1 || ! is_int($profile['interval_seconds'] ?? null) || $profile['interval_seconds'] < 1 || $profile['interval_seconds'] > 3600 || ! is_array($profile['configuration'] ?? null)) {
            return null;
        }

        return $profile;
    }

    public static function catalog(): array
    {
        $items = [];
        foreach (array_keys((array) config('alarmer.managed_providers', [])) as $key) {
            if (is_string($key) && ($profile = self::get($key))) {
                $items[] = ['key' => $key, 'name' => $profile['name'], 'channel' => $profile['channel'], 'version' => $profile['version']];
            }
        }

        return $items;
    }

    public static function active(object $instance): bool
    {
        if (! $instance->managed_key) {
            return true;
        }
        $profile = self::get($instance->managed_key);

        return $profile && $profile['channel'] === $instance->channel && $profile['version'] === (int) $instance->managed_version;
    }

    /** Caller holds the workspace lock; this additional slot is global across workspaces. */
    public static function reserve(object $instance): ?Carbon
    {
        if (! $instance->managed_key) {
            return null;
        }
        $profile = self::get($instance->managed_key);
        if (! self::active($instance)) {
            return now()->addMinute();
        }
        DB::table('managed_provider_slots')->insertOrIgnore(['profile_key' => $instance->managed_key]);
        $slot = DB::table('managed_provider_slots')->where('profile_key', $instance->managed_key)->lockForUpdate()->first();
        if ($slot->next_send_at && Carbon::parse($slot->next_send_at)->gt(now())) {
            return Carbon::parse($slot->next_send_at);
        }
        DB::table('managed_provider_slots')->where('profile_key', $instance->managed_key)->update(['next_send_at' => now()->addSeconds($profile['interval_seconds'])]);

        return null;
    }
}
