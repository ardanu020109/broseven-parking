<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class WebsiteSetting extends Model
{
    public const CACHE_KEY = 'website_settings.all';

    public const TYPE_TEXT = 'text';
    public const TYPE_JSON = 'json';
    public const TYPE_IMAGE = 'image';

    protected $fillable = [
        'group',
        'key',
        'value',
        'type',
        'updated_by',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Seluruh pengaturan sebagai array key => value (tipe json otomatis didecode). */
    public static function allAsArray(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            return static::query()->get()->mapWithKeys(function (self $setting) {
                $value = $setting->type === self::TYPE_JSON
                    ? json_decode((string) $setting->value, true)
                    : $setting->value;

                return [$setting->key => $value];
            })->all();
        });
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $all = static::allAsArray();

        return array_key_exists($key, $all) && $all[$key] !== null ? $all[$key] : $default;
    }

    public static function setValue(
        string $key,
        mixed $value,
        string $group = 'general',
        string $type = self::TYPE_TEXT,
        ?int $userId = null
    ): self {
        if ($type === self::TYPE_JSON && ! is_string($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return static::query()->updateOrCreate(
            ['key' => $key],
            ['group' => $group, 'value' => $value, 'type' => $type, 'updated_by' => $userId]
        );
    }
}
