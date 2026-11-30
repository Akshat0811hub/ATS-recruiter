<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class CredentialVaultService
{
    public const VAULT_PATH = 'vault/credentials/issued_credentials.enc';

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
