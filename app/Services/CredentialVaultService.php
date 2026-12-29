<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class CredentialVaultService
{
    public const VAULT_PATH = 'vault/credentials/issued_credentials.enc';

    public const LIVE_CSV_PATH = 'vault/credentials/team_login_credentials.csv';

    public const LIVE_TXT_PATH = 'vault/credentials/team_login_credentials.txt';

    /**
     * Generate a readable, high-entropy 12-character temporary password without ambiguous characters.
     */
    public function generateStrongPassword(): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $symbols = '@#$!';

        $chars = [
            'O', 'r', 'b',
            $symbols[random_int(0, strlen($symbols) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
        ];

        return implode('', $chars);
    }

    /**
     * Record an administrator-issued or system-provisioned password in the AES-256 encrypted private vault.
     */
    public function recordIssuedPassword(User $user, string $plainPassword, string $source = 'Admin Provisioned'): void
    {
        $vault = $this->readRawVault();

        $vault[(string) $user->id] = [
            'user_id' => $user->id,
            'email' => $user->email,
            'password' => $plainPassword,
            'status' => 'admin_issued',
            'source' => $source,
            'updated_at' => now()->toDateTimeString(),
            'updated_by' => Auth::id(),
        ];

        $this->writeRawVault($vault);
        $this->syncCredentialsFiles($vault);
    }

    /**
     * Clear any stored admin-issued password once a user sets their own personal password.
     */
    public function markChangedByUser(User $user): void
    {
        $vault = $this->readRawVault();

        $vault[(string) $user->id] = [
            'user_id' => $user->id,
            'email' => $user->email,
            'password' => null,
            'status' => 'changed_by_user',
            'source' => 'Personal Password Set by User',
            'updated_at' => now()->toDateTimeString(),
            'updated_by' => $user->id,
        ];

        $this->writeRawVault($vault);
        $this->syncCredentialsFiles($vault);
    }

    /**
     * Rebuild the live CSV and TXT credentials files on private storage whenever any user is added, edited, or removed.
     *
     * @param  array<string, array<string, mixed>>|null  $vault
     */
    public function syncCredentialsFiles(?array $vault = null): void
    {
        try {
            $vaultMap = $vault ?? $this->readRawVault();
            $users = User::with('role')->orderBy('name')->get();

            $csvStream = fopen('php://temp', 'r+');
            if ($csvStream !== false) {
                fputcsv($csvStream, [
                    'Employee Code',
                    'Name',
                    'Role',
                    'Phone',
                    'Work Email',
                    'Password',
                    'Account Status',
                    'Last Updated',
                ]);

                $txtLines = [
                    '==============================================================================================================',
                    '  ORBITOUCH ATS — LIVE TEAM LOGIN CREDENTIALS DIRECTORY (AUTO-UPDATED)',
                    '  Generated: '.now()->format('d M Y, h:i A').' IST',
                    '==============================================================================================================',
                    '',
                    sprintf('%-26s | %-15s | %-34s | %-20s | %-13s', 'NAME', 'ROLE', 'WORK EMAIL', 'PASSWORD', 'PHONE'),
                    str_repeat('-', 118),
                ];

                foreach ($users as $user) {
                    $entry = $vaultMap[(string) $user->id] ?? null;
                    $password = match ($entry['status'] ?? '') {
                        'changed_by_user' => '[Personal password set by user]',
                        'admin_issued' => '[Protected — Issued via Vault; reset in Admin if needed]',
                        default => '[Protected — Reset in Admin if needed]',
                    };
                    $roleName = $user->role?->name ?? 'User';
                    $status = $user->is_active ? 'Active' : 'Inactive';
                    $updatedAt = (string) ($entry['updated_at'] ?? $user->updated_at?->toDateTimeString() ?? '');

                    fputcsv($csvStream, [
                        $user->employee_code ?? '',
                        $user->name,
                        $roleName,
                        $user->phone ?? '',
                        $user->email,
                        $password,
                        $status,
                        $updatedAt,
                    ]);

                    $txtLines[] = sprintf(
                        '%-26s | %-15s | %-34s | %-20s | %-13s',
                        mb_strimwidth($user->name, 0, 26, '..'),
                        mb_strimwidth($roleName, 0, 15, '..'),
                        mb_strimwidth($user->email, 0, 34, '..'),
                        mb_strimwidth((string) $password, 0, 20, '..'),
                        mb_strimwidth((string) ($user->phone ?? '-'), 0, 13, '..')
                    );
                }

                $txtLines[] = str_repeat('-', 118);
                $txtLines[] = 'Total Users: '.$users->count();
                $txtLines[] = '';

                rewind($csvStream);
                $csvContent = (string) stream_get_contents($csvStream);
                fclose($csvStream);

                Storage::disk('local')->put(self::LIVE_CSV_PATH, $csvContent);
                Storage::disk('local')->put(self::LIVE_TXT_PATH, implode(PHP_EOL, $txtLines));
            }
        } catch (\Throwable) {
            // Never block user creation or updates if private storage is temporarily read-only.
        }
    }

    /**
     * Return absolute local disk path of the live credentials file (csv or txt), regenerating if missing.
     */
    public function getLiveCredentialsFilePath(string $format = 'csv'): string
    {
        $relative = $format === 'txt' ? self::LIVE_TXT_PATH : self::LIVE_CSV_PATH;
        $this->syncCredentialsFiles();

        return Storage::disk('local')->path($relative);
    }

    /**
     * Return decrypted vault metadata keyed by user ID (Super Admin access only).
     *
     * @return array<string, array{user_id:int, email:string, password:?string, status:string, source:string, updated_at:string, updated_by:?int}>
     */
    public function getVaultMap(): array
    {
        return $this->readRawVault();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readRawVault(): array
    {
        try {
            if (! Storage::disk('local')->exists(self::VAULT_PATH)) {
                return [];
            }

            $encrypted = (string) Storage::disk('local')->get(self::VAULT_PATH);
            if ($encrypted === '') {
                return [];
            }

            $decrypted = Crypt::decryptString($encrypted);
            $decoded = json_decode($decrypted, true);

            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $vault
     */
    private function writeRawVault(array $vault): void
    {
        $json = json_encode($vault, JSON_UNESCAPED_UNICODE);
        $encrypted = Crypt::encryptString((string) $json);
        Storage::disk('local')->put(self::VAULT_PATH, $encrypted);
    }
}
