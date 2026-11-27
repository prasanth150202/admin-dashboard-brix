<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Small settings changed in the dashboard (not .env), e.g. who gets support notifications. */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::find($key)?->value ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** @return list<string> the valid addresses in the support notification list */
    public static function notifyEmails(): array
    {
        return collect(preg_split('/[\s,;]+/', (string) static::get('support.notify_emails')))
            ->map(fn ($e) => strtolower(trim($e)))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->unique()->values()->all();
    }
}
