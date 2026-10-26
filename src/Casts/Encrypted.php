<?php

namespace StrontiumCorp\LaravelMfa\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use StrontiumCorp\LaravelMfa\Support\MfaEncrypter;

/**
 * Laravel's `encrypted` cast, but reads also fall back to mfa.previous_keys
 * (MfaEncrypter), so an APP_KEY rotation never breaks existing factors.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class Encrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : MfaEncrypter::make()->decrypt((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : MfaEncrypter::make()->encrypt((string) $value);
    }
}
