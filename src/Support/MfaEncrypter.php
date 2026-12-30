<?php

namespace StrontiumCorp\LaravelMfa\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;

/**
 * Encryption for MFA columns (TOTP secrets, destinations; Casts\Encrypted).
 *
 * Writes use the app's encrypter, as Laravel's `encrypted` cast does, so
 * always the current APP_KEY. Reads try the app's encrypter (APP_KEY and
 * APP_PREVIOUS_KEYS) and, only when that fails, mfa.previous_keys: an
 * APP_KEY rotation can drop the old key from APP_PREVIOUS_KEYS without
 * breaking MFA. Built per use from the live config (nothing is kept between
 * requests); fallback encrypters are only built when a read needs them.
 */
final class MfaEncrypter
{
    private function __construct(
        private readonly EncrypterContract $app,
        private readonly string $key,
        private readonly string $cipher,
        /** @var list<string> */
        private readonly array $previousKeys,
    ) {}

    public static function make(): self
    {
        $config = Container::getInstance()->make('config');

        return new self(
            self::modelEncrypter() ?? Container::getInstance()->make('encrypter'),
            self::parse((string) $config->get('app.key')),
            (string) $config->get('app.cipher'),
            self::usablePreviousKeys(),
        );
    }

    /**
     * The encrypter set with Model::encryptUsing(), which Laravel's own
     * `encrypted` cast uses; Model::currentEncrypter() isn't public on 11.
     */
    private static function modelEncrypter(): ?EncrypterContract
    {
        /** @var EncrypterContract|null */
        return \Closure::bind(static fn () => Model::$encrypter, null, Model::class)();
    }

    public function encrypt(string $value): string
    {
        return $this->app->encrypt($value, false);
    }

    /** @throws DecryptException when no known key decrypts it */
    public function decrypt(string $payload): string
    {
        try {
            return $this->app->decrypt($payload, false);
        } catch (DecryptException $e) {
            foreach ($this->previousKeys as $key) {
                try {
                    return (new Encrypter($key, $this->cipher))->decryptString($payload);
                } catch (DecryptException) {
                    // try the next one
                }
            }

            throw $e;
        }
    }

    /** Whether the current APP_KEY alone decrypts $payload (no previous key needed). */
    public function isCurrent(string $payload): bool
    {
        try {
            (new Encrypter($this->key, $this->cipher))->decryptString($payload);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Positions (1-based) of mfa.previous_keys entries that aren't keys for
     * app.cipher. They are skipped; mfa:doctor reports them.
     *
     * @return list<int>
     */
    public static function invalidPreviousKeys(): array
    {
        $cipher = (string) config('app.cipher');
        $invalid = [];

        foreach (self::configuredPreviousKeys() as $i => $key) {
            if (! Encrypter::supported(self::parse($key), $cipher)) {
                $invalid[] = $i + 1;
            }
        }

        return $invalid;
    }

    /** @return list<string> */
    public static function configuredPreviousKeys(): array
    {
        $keys = config('mfa.previous_keys');

        return array_values(array_filter(is_array($keys) ? array_map('strval', $keys) : []));
    }

    /** @return list<string> raw keys from mfa.previous_keys that fit app.cipher */
    private static function usablePreviousKeys(): array
    {
        $cipher = (string) config('app.cipher');

        return array_values(array_filter(
            array_map(self::parse(...), self::configuredPreviousKeys()),
            fn (string $key) => Encrypter::supported($key, $cipher),
        ));
    }

    private static function parse(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key;
    }
}
