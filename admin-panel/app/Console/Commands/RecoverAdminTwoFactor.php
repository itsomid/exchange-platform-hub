<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;

/**
 * Admin 2FA secrets are encrypted with APP_KEY. When the panel starts using another key, every login ends in
 * "The MAC is invalid". This finds the key that still opens the secrets and encrypts them again with the key in use,
 * so admins keep their authenticator app. Keys are never printed, only a short fingerprint.
 */
class RecoverAdminTwoFactor extends Command
{
    protected $signature = 'admin:recover-2fa
                            {path? : Project root holding admin-panel/, api-service/ and env/ (default: this app only)}
                            {--fix : Encrypt the recovered secrets again with the key in use}';

    protected $description = 'Find which APP_KEY opens the admin 2FA secrets and re-encrypt them with the current one';

    private const COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes'];

    public function handle(): int
    {
        $current = Fortify::currentEncrypter();
        $admins = DB::table('admins')->whereNotNull('two_factor_secret')->orderBy('id')->get(['id', ...self::COLUMNS]);
        $broken = $admins->filter(fn ($admin) => $this->open([$current], $admin->two_factor_secret) === null);

        $this->line('Key in use: '.$this->fingerprint($current->getKey()));
        $this->line("Admins with 2FA: {$admins->count()}, not readable with the key in use: {$broken->count()}");

        $candidates = $this->candidates();
        $rows = [];
        foreach ($candidates as $file => $encrypters) {
            foreach ($encrypters as $encrypter) {
                $opens = $admins->filter(fn ($admin) => $this->open([$encrypter], $admin->two_factor_secret) !== null)->count();
                $rows[] = [$file, $this->fingerprint($encrypter->getKey()), $encrypter->getKey() === $current->getKey() ? 'yes' : '', $opens];
            }
        }
        $this->table(['File', 'Key fingerprint', 'In use', 'Admins it opens'], $rows);

        $all = array_merge(...array_values($candidates));
        $updates = [];
        foreach ($broken as $admin) {
            $values = [];
            foreach (self::COLUMNS as $column) {
                $plain = $admin->$column === null ? null : $this->open($all, $admin->$column);
                if ($plain !== null) {
                    $values[$column] = $current->encrypt($plain, false);
                }
            }
            if (isset($values['two_factor_secret'])) {
                $updates[$admin->id] = $values;
            }
        }

        $lost = $broken->pluck('id')->diff(array_keys($updates));
        if ($lost->isNotEmpty()) {
            $this->warn('No key found for admin ids: '.$lost->implode(', '));
        }

        if (! $this->option('fix')) {
            $this->info(count($updates).' admin(s) can be recovered. Nothing was changed; add --fix to apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($updates) {
            foreach ($updates as $id => $values) {
                DB::table('admins')->where('id', $id)->update($values);
            }
        });
        $this->info(count($updates).' admin(s) recovered.');

        return $lost->isEmpty() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Every Laravel key found in env files (commented lines and backups included) and in the cached config.
     *
     * @return array<string, array<int, Encrypter>>
     */
    private function candidates(): array
    {
        $root = $this->argument('path');
        $dirs = $root
            ? [$root, "$root/env", "$root/admin-panel", "$root/api-service"]
            : [base_path()];

        $found = [];
        foreach ($dirs as $dir) {
            $files = array_merge(glob("$dir/.*env*"), glob("$dir/*env*"), glob("$dir/bootstrap/cache/config.php*"));
            foreach (array_filter(array_unique($files), 'is_file') as $file) {
                preg_match_all('~base64:([A-Za-z0-9+/]{43}=)~', (string) file_get_contents($file), $matches);
                foreach (array_unique($matches[1]) as $key) {
                    $found[$file][] = new Encrypter(base64_decode($key), 'AES-256-CBC');
                }
            }
        }

        return $found;
    }

    /** The value stays serialized: nothing from the database is ever unserialized here. */
    private function open(array $encrypters, string $payload): ?string
    {
        foreach ($encrypters as $encrypter) {
            try {
                return $encrypter->decrypt($payload, false);
            } catch (DecryptException) {
                // try the next key
            }
        }

        return null;
    }

    private function fingerprint(string $key): string
    {
        return substr(hash('sha256', $key), 0, 8);
    }
}
