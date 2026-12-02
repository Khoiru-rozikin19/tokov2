<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    use HasFactory;

    private const CACHE_KEY = 'app_settings_map';
    private const CACHE_TTL = 300;

    /**
     * In-request memory cache to avoid repeated cache/DB lookups within one request.
     *
     * @var array<string, ?string>|null
     */
    private static ?array $localCache = null;

    protected $fillable = [
        'key',
        'value',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => self::clearCache());
        static::deleted(fn () => self::clearCache());
    }

    public static function clearCache(): void
    {
        self::$localCache = null;
        Cache::forget(self::CACHE_KEY);
    }

    public static function get(string $key, $default = null): ?string
    {
        if (app()->runningUnitTests()) {
            $setting = self::where('key', $key)->first();
            return $setting ? $setting->value : $default;
        }

        if (self::$localCache === null) {
            self::$localCache = Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
                return self::query()->pluck('value', 'key')->all();
            });
        }

        return array_key_exists($key, self::$localCache) && self::$localCache[$key] !== null
            ? self::$localCache[$key]
            : $default;
    }

    public static function set(string $key, ?string $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
        self::clearCache();
    }
}
