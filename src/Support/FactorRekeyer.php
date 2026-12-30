<?php

namespace StrontiumCorp\LaravelMfa\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use StrontiumCorp\LaravelMfa\Models\MfaFactor;

/**
 * Moves factors' encrypted columns (TOTP secret, destination) to the
 * current APP_KEY after a rotation (mfa:rekey), or counts what still needs
 * an old key (mfa:doctor, and mfa:rekey --dry-run).
 *
 * Raw values are read and written with the query builder: Eloquent wouldn't
 * save a value that decrypts to the same plain text, and nothing about the
 * factor changes, so no model events. Each write is conditional on the
 * value read, so a factor changed meanwhile is left as it is.
 */
final class FactorRekeyer
{
    private const COLUMNS = ['secret', 'destination'];

    /**
     * Counts factors already on the current key, re-encrypted (or to be,
     * without $write), changed while it ran, and the ids no known key decrypts.
     *
     * @return array{current: int, rekey: int, changed: int, failed: list<int>}
     */
    public function run(bool $write, int $chunk = 500): array
    {
        $encrypter = MfaEncrypter::make();
        $result = ['current' => 0, 'rekey' => 0, 'changed' => 0, 'failed' => []];

        MfaFactor::query()->toBase()->select(['id', ...self::COLUMNS])->chunkById(max(1, $chunk), function ($rows) use ($encrypter, $write, &$result) {
            foreach ($rows as $row) {
                $updates = [];

                try {
                    foreach (self::COLUMNS as $column) {
                        $raw = $row->{$column};

                        if (is_string($raw) && ! $encrypter->isCurrent($raw)) {
                            $updates[$column] = [$raw, $encrypter->encrypt($encrypter->decrypt($raw))];
                        }
                    }
                } catch (DecryptException) {
                    $result['failed'][] = (int) $row->id;

                    continue;
                }

                if ($updates === []) {
                    $result['current']++;
                } elseif (! $write || $this->write((int) $row->id, $updates)) {
                    $result['rekey']++;
                } else {
                    $result['changed']++;
                }
            }
        });

        return $result;
    }

    /** @param array<string, array{0: string, 1: string}> $updates column => [read, re-encrypted] */
    private function write(int $id, array $updates): bool
    {
        $query = MfaFactor::query()->toBase()->where('id', $id);

        foreach ($updates as $column => [$read]) {
            $query->where($column, $read);
        }

        return $query->update(array_map(fn (array $pair) => $pair[1], $updates)) === 1;
    }
}
