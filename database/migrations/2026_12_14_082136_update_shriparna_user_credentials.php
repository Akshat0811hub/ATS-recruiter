<?php

use App\Models\User;
use App\Services\CredentialVaultService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $user = User::withTrashed()
            ->where(function ($query): void {
                $query->whereIn('email', ['shriparna@orbitouch-hr.com', 'shreeparna@orbitouch-hr.com'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['shreeparna%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['shriparna%'])
                    ->orWhere('phone', '7827481341');
            })
            ->first();

        if (! $user) {
            return;
        }

        $employeeSuffix = (string) config('ats.employee_password_suffix', '1234');
        $plainPassword = "Shriparna@{$employeeSuffix}";
        $updatedName = preg_replace('/^shreeparna\b/i', 'Shriparna', trim((string) $user->name));
        if (! is_string($updatedName) || $updatedName === '') {
            $updatedName = 'Shriparna Acharya';
        }

        $targetEmail = 'shriparna@orbitouch-hr.com';
        $emailTakenByAnother = User::withTrashed()
            ->where('email', $targetEmail)
            ->where('id', '!=', $user->id)
            ->exists();

        $user->name = $updatedName;
        if (! $emailTakenByAnother) {
            $user->email = $targetEmail;
        }
        $user->password = Hash::make($plainPassword);
        $user->failed_login_attempts = 0;
        $user->locked_until = null;
        $user->save();

        app(CredentialVaultService::class)->recordIssuedPassword(
            $user,
            $plainPassword,
            'Name, Email & Password Standardization'
        );
    }

    public function down(): void
    {
        // Data standardization migration; no destructive rollback required.
    }
};
