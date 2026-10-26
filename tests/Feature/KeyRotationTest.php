<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use StrontiumCorp\LaravelMfa\Enums\FactorType;
use StrontiumCorp\LaravelMfa\Models\MfaFactor;
use StrontiumCorp\LaravelMfa\Models\MfaTrustedBrowser;
use StrontiumCorp\LaravelMfa\Support\CodeHasher;
use StrontiumCorp\LaravelMfa\Support\MfaEncrypter;
use StrontiumCorp\LaravelMfa\Support\RecoveryCodes;
use StrontiumCorp\LaravelMfa\Support\TrustedBrowsers;

/*
 * Rotating APP_KEY (docs/configuration.md "Rotating APP_KEY"): the old key
 * can leave APP_PREVIOUS_KEYS while it stays in MFA_PREVIOUS_KEYS, which
 * only ever verifies and decrypts existing MFA data.
 */

const ROTATED_KEY = 'base64:bm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm4=';

/** Switch to a new APP_KEY, as a deploy would (fresh encrypter and hasher). Returns the old key. */
function rotateAppKey(array $appPrevious = [], array $mfaPrevious = []): string
{
    $old = (string) config('app.key');
    config(['app.key' => ROTATED_KEY, 'app.previous_keys' => $appPrevious, 'mfa.previous_keys' => $mfaPrevious]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    app()->forgetInstance(CodeHasher::class);

    return $old;
}

/** @return array{0: string, 1: string} the trusted-browser cookie's name and token */
function trustBrowserBeforeRotation($test, $user, MfaFactor $factor): array
{
    $test->loginWithSession($user);
    $response = $test->postJson(route('mfa.challenge.verify'), ['factor_id' => $factor->id, 'code' => $test->currentTotpCode($factor), 'remember' => true])
        ->assertOk();
    $name = app(TrustedBrowsers::class)->cookieName('web', $user);

    return [$name, $response->getCookie($name, false)->getValue()];
}

/** A new session for $user on a browser sending $cookies. */
function sessionOnBrowser($test, $user, array $cookies): void
{
    $test->flushSession();
    Auth::forgetGuards();
    $test->loginWithSession($user);
    foreach ($cookies as $name => $value) {
        $test->withUnencryptedCookie($name, $value);
    }
}

function rawFactor(MfaFactor $factor): object
{
    return DB::table(config('mfa.tables.factors'))->where('id', $factor->id)->first();
}

function encryptsWith(string $key, string $payload): bool
{
    try {
        (new Encrypter(base64_decode(substr($key, 7)), config('app.cipher')))->decryptString($payload);

        return true;
    } catch (Throwable) {
        return false;
    }
}

it('reads mfa.previous_keys from a comma-separated MFA_PREVIOUS_KEYS, empty by default', function () {
    expect((require __DIR__.'/../../config/mfa.php')['previous_keys'])->toBe([]);

    putenv('MFA_PREVIOUS_KEYS=base64:one,,base64:two');
    try {
        expect((require __DIR__.'/../../config/mfa.php')['previous_keys'])->toBe(['base64:one', 'base64:two']);
    } finally {
        putenv('MFA_PREVIOUS_KEYS');
    }
});

describe('CodeHasher', function () {
    it('verifies under app.key, then app.previous_keys, then mfa.previous_keys, without duplicates', function () {
        config(['app.key' => 'new', 'app.previous_keys' => ['old', 'new'], 'mfa.previous_keys' => ['older', 'old']]);
        $hasher = CodeHasher::fromConfig(config());

        expect($hasher->candidates('x', 's'))->toBe([
            (new CodeHasher(['new']))->hash('x', 's'),
            (new CodeHasher(['old']))->hash('x', 's'),
            (new CodeHasher(['older']))->hash('x', 's'),
        ])->and($hasher->hash('x', 's'))->toBe((new CodeHasher(['new']))->hash('x', 's'));
    });
});

describe('encrypted factor columns', function () {
    it('still decrypt after the old key left APP_PREVIOUS_KEYS, while it is in MFA_PREVIOUS_KEYS', function () {
        [$user, $factor] = $this->userWithFactor(FactorType::Sms);
        $totp = $this->createMfaFactor($user);
        $secret = $totp->secret;

        rotateAppKey(mfaPrevious: [(string) config('app.key')]);

        expect(MfaFactor::find($factor->id)->destination)->toBe('+15555550100')
            ->and(MfaFactor::find($totp->id)->secret)->toBe($secret);
    });

    it('fails to decrypt with no key that fits, as Laravel does', function () {
        [, $factor] = $this->userWithFactor(FactorType::Sms);
        rotateAppKey();

        MfaFactor::find($factor->id)->destination;
    })->throws(DecryptException::class);

    it('writes new values under the current key only', function () {
        [, $factor] = $this->userWithFactor(FactorType::Sms);
        $old = rotateAppKey(mfaPrevious: [(string) config('app.key')]);

        $factor = MfaFactor::find($factor->id);
        $factor->update(['destination' => '+15555550199']);

        expect(encryptsWith(ROTATED_KEY, rawFactor($factor)->destination))->toBeTrue()
            ->and(encryptsWith($old, rawFactor($factor)->destination))->toBeFalse()
            ->and($factor->fresh()->destination)->toBe('+15555550199');
    });

    it('uses the encrypter set with Model::encryptUsing(), like Laravel\'s encrypted cast', function () {
        $custom = new Encrypter(str_repeat('c', 32), config('app.cipher'));
        Model::encryptUsing($custom);

        try {
            [, $factor] = $this->userWithFactor(FactorType::Sms);

            expect($custom->decryptString(rawFactor($factor)->destination))->toBe('+15555550100')
                ->and(MfaFactor::find($factor->id)->destination)->toBe('+15555550100');
        } finally {
            Model::encryptUsing(null);
        }
    });

    it('signs in with a TOTP factor whose secret only an MFA previous key decrypts', function () {
        [$user, $factor] = $this->userWithFactor();
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);

        $this->loginWithSession($user);
        $this->postJson(route('mfa.challenge.verify'), ['factor_id' => $factor->id, 'code' => $this->currentTotpCode(MfaFactor::find($factor->id))])
            ->assertOk();
    });

    it('MfaEncrypter tells values under the current key from older ones, and ignores keys that cannot be used', function () {
        $legacy = Crypt::encryptString('value');
        rotateAppKey(mfaPrevious: ['not-a-key', (string) config('app.key')]);
        $encrypter = MfaEncrypter::make();

        expect($encrypter->decrypt($legacy))->toBe('value')
            ->and($encrypter->isCurrent($legacy))->toBeFalse()
            ->and($encrypter->isCurrent($encrypter->encrypt('value')))->toBeTrue()
            ->and(MfaEncrypter::invalidPreviousKeys())->toBe([1]);
    });
});

describe('recovery codes and trusted browsers', function () {
    beforeEach(fn () => config(['mfa.trusted_browsers.enabled' => true]));

    it('accept a recovery code hashed under a key that is only in MFA_PREVIOUS_KEYS', function () {
        [$user, $factor] = $this->userWithFactor();
        $codes = app(RecoveryCodes::class)->generate($user);
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);

        $this->loginWithSession($user);
        $this->postJson(route('mfa.challenge.recover'), ['code' => $codes[0]])->assertOk();
    });

    it('keep a browser trusted, and move its row and cookie to the current key on first use', function () {
        [$user, $factor] = $this->userWithFactor();
        [$name, $cookie] = trustBrowserBeforeRotation($this, $user, $factor);
        $before = MfaTrustedBrowser::query()->sole();
        // The cookie is encrypted by EncryptCookies: Laravel reads it only while the old key is in APP_PREVIOUS_KEYS.
        $old = rotateAppKey(appPrevious: [(string) config('app.key')]);
        $hasher = app(CodeHasher::class);
        $current = app(TrustedBrowsers::class)->cookieName('web', $user);

        sessionOnBrowser($this, $user, [$name => $cookie]);
        $response = $this->get('/dashboard')->assertOk();

        $after = MfaTrustedBrowser::query()->sole();
        $token = (string) $response->getCookie($current)?->getValue();
        expect($current)->not->toBe($name)
            ->and($token)->toHaveLength(64)
            ->and($after->token_hash)->toBe($hasher->hash($token, 'trusted-browser'))
            ->and($after->token_hash)->not->toBe($before->token_hash)
            ->and($after->password_hash)->toBe($hasher->hash((string) $user->getAuthPassword(), 'trusted-browser:password:'.$user->id))
            ->and($after->expires_at->getTimestamp())->toBe($before->expires_at->getTimestamp())
            ->and($response->getCookie($current, false)->getExpiresTime())->toBeLessThanOrEqual($before->expires_at->getTimestamp())
            ->and($response->getCookie($name, false)?->getExpiresTime())->toBeLessThan(time());

        // Once the old key is gone everywhere, the browser is still trusted.
        rotateAppKey();
        sessionOnBrowser($this, $user, [$current => $response->getCookie($current, false)->getValue()]);
        $this->get('/dashboard')->assertOk();
    });

    it('ask again on a browser not used before the old key left APP_PREVIOUS_KEYS (Laravel can no longer read its cookie)', function () {
        [$user, $factor] = $this->userWithFactor();
        [$name, $cookie] = trustBrowserBeforeRotation($this, $user, $factor);
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);

        sessionOnBrowser($this, $user, [$name => $cookie]);
        $this->get('/dashboard')->assertRedirect(route('mfa.challenge'));
    });

    it('leave a browser trusted under the current key as it is', function () {
        [$user, $factor] = $this->userWithFactor();
        [$name, $token] = trustBrowserBeforeRotation($this, $user, $factor);
        $before = MfaTrustedBrowser::query()->sole();

        sessionOnBrowser($this, $user, [$name => $token]);
        $this->get('/dashboard')->assertOk();

        expect(MfaTrustedBrowser::query()->sole()->only(['token_hash', 'password_hash']))->toBe($before->only(['token_hash', 'password_hash']));
    });

});

describe('mfa:rekey', function () {
    it('re-encrypts every factor under the current key, and is idempotent', function () {
        [$user, $sms] = $this->userWithFactor(FactorType::Sms);
        $totp = $this->createMfaFactor($user);
        $secret = $totp->secret;
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);
        $this->createMfaFactor($this->makeUser(), FactorType::Email);

        $this->artisan('mfa:rekey', ['--dry-run' => true])->assertSuccessful()
            ->expectsOutputToContain('2 factor(s) would be re-encrypted, 1 already on the current key');
        expect(encryptsWith(ROTATED_KEY, rawFactor($sms)->destination))->toBeFalse();

        $this->artisan('mfa:rekey', ['--chunk' => 1])->assertSuccessful()
            ->expectsOutputToContain('2 factor(s) re-encrypted');

        expect(encryptsWith(ROTATED_KEY, rawFactor($sms)->destination))->toBeTrue()
            ->and(encryptsWith(ROTATED_KEY, rawFactor($totp)->secret))->toBeTrue()
            ->and(rawFactor($totp)->destination)->toBeNull();

        // Now nothing needs the old key.
        rotateAppKey();
        expect(MfaFactor::find($sms->id)->destination)->toBe('+15555550100')
            ->and(MfaFactor::find($totp->id)->secret)->toBe($secret);

        $this->artisan('mfa:rekey')->assertSuccessful()->expectsOutputToContain('0 factor(s) re-encrypted, 3 already on the current key');
    });

    it('reports rows no known key decrypts, and fails', function () {
        [, $factor] = $this->userWithFactor(FactorType::Sms);
        rotateAppKey();

        $this->artisan('mfa:rekey')->assertFailed()
            ->expectsOutputToContain("1 factor(s) could not be decrypted with APP_KEY, APP_PREVIOUS_KEYS or MFA_PREVIOUS_KEYS: #{$factor->id}.");
        expect(encryptsWith(ROTATED_KEY, rawFactor($factor)->destination))->toBeFalse();
    });

    it('leaves a factor that changed while it ran as it is', function () {
        [, $factor] = $this->userWithFactor(FactorType::Sms);
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);
        // Someone changes the destination right after mfa:rekey read it.
        $changed = false;
        DB::listen(function ($query) use ($factor, &$changed) {
            if (! $changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, config('mfa.tables.factors'))) {
                $changed = true;
                MfaFactor::find($factor->id)->update(['destination' => '+15555550111']);
            }
        });

        $this->artisan('mfa:rekey')->assertSuccessful()
            ->expectsOutputToContain('1 factor(s) changed while this ran');

        expect(MfaFactor::find($factor->id)->destination)->toBe('+15555550111');
    });
});

describe('mfa:doctor', function () {
    beforeEach(fn () => config(['session.driver' => 'database', 'mfa.factors.sms.enabled' => false]));

    it('warns while factors need an old key, and says to run mfa:rekey', function () {
        $this->userWithFactor(FactorType::Email);
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);

        $this->artisan('mfa:doctor')->assertSuccessful()
            ->expectsOutputToContain('1 factor(s) are encrypted under an old APP_KEY — run php artisan mfa:rekey');
    });

    it('warns about factors no known key decrypts', function () {
        $this->userWithFactor(FactorType::Email);
        rotateAppKey();

        $this->artisan('mfa:doctor')->assertSuccessful()
            ->expectsOutputToContain("1 factor(s) can't be decrypted");
    });

    it('warns when MFA_PREVIOUS_KEYS is set but no factor needs it any more', function () {
        rotateAppKey(mfaPrevious: [(string) config('app.key')]);
        $this->userWithFactor(FactorType::Email);

        $this->artisan('mfa:doctor')->assertSuccessful()
            ->expectsOutputToContain('MFA_PREVIOUS_KEYS holds 1 key(s) no factor needs');
    });

    it('fails on an MFA_PREVIOUS_KEYS entry that is not a valid key', function () {
        config(['mfa.previous_keys' => ['short']]);

        $this->artisan('mfa:doctor')->assertFailed()
            ->expectsOutputToContain('MFA_PREVIOUS_KEYS entry 1 is a valid key');
    });

    it('says nothing about keys when there is nothing to rotate', function () {
        $this->userWithFactor(FactorType::Email);

        $this->artisan('mfa:doctor')->assertSuccessful()
            ->doesntExpectOutputToContain('old APP_KEY')
            ->doesntExpectOutputToContain('MFA_PREVIOUS_KEYS');
    });
});
