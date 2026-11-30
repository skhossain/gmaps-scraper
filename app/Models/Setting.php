<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Key/value settings (company name, min delay, VAPID keys, last template per user, ...). */
class Setting extends Model
{
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::find($key)?->value ?? $default;
    }

    public static function put(string $key, string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** All settings as [key => value]. */
    public static function allValues(): array
    {
        return static::pluck('value', 'key')->all();
    }
}
