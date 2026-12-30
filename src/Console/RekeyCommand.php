<?php

namespace StrontiumCorp\LaravelMfa\Console;

use Illuminate\Console\Command;
use StrontiumCorp\LaravelMfa\Support\FactorRekeyer;

/**
 * After an APP_KEY rotation: re-encrypt every factor's TOTP secret and
 * destination under the current key, so the old key is no longer needed
 * to read them. Safe to run again; see "Rotating APP_KEY" in the docs.
 */
class RekeyCommand extends Command
{
    protected $signature = 'mfa:rekey
        {--dry-run : Only count what would be re-encrypted}
        {--chunk=500 : Factors read per query}';

    protected $description = 'Re-encrypt MFA factors under the current APP_KEY after a key rotation';

    public function handle(FactorRekeyer $rekeyer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $rekeyer->run(! $dryRun, (int) $this->option('chunk'));

        $this->components->info(sprintf(
            '%d factor(s) %s, %d already on the current key.',
            $result['rekey'], $dryRun ? 'would be re-encrypted' : 're-encrypted', $result['current'],
        ));

        if ($result['changed'] > 0) {
            $this->components->warn("{$result['changed']} factor(s) changed while this ran and were left as they are; run it again.");
        }

        if ($result['failed'] !== []) {
            $this->components->error(sprintf(
                '%d factor(s) could not be decrypted with APP_KEY, APP_PREVIOUS_KEYS or MFA_PREVIOUS_KEYS: %s. Add the key they were encrypted with to MFA_PREVIOUS_KEYS and run this again, or those users must set the factor up again.',
                count($result['failed']), implode(', ', array_map(fn (int $id) => "#{$id}", $result['failed'])),
            ));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
