<?php

namespace App\Services;

use App\Models\Organisation;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Provisions the 18 real OrbiTouch team members (Admin, Team Leaders, Recruiters) once safely
 * without ever overwriting existing edited emails, phones, roles, or passwords.
 */
class TeamProvisioningService
{
    public function __construct(private readonly CredentialVaultService $credentialVaultService) {}

    /**
     * @return array<int, array{name: string, phone: string, email: string, role_slug: string, designation: string}>
     */
    public static function companyRoster(): array
    {
        return [
            ['name' => 'Jinendra Jain', 'phone' => '8010264508', 'email' => 'jinendra@orbitouch-hr.com', 'role_slug' => 'super_admin', 'designation' => 'Director & Admin'],
            ['name' => 'Jyoti Shah', 'phone' => '9211711374', 'email' => 'jyoti.shah@orbitouch-hr.com', 'role_slug' => 'team_leader', 'designation' => 'Team Leader'],
            ['name' => 'Kamakshi Kaushik', 'phone' => '9266128957', 'email' => 'kamakshi@orbitouch-hr.com', 'role_slug' => 'team_leader', 'designation' => 'Team Leader'],
            ['name' => 'Kunti Kashyap', 'phone' => '9717744436', 'email' => 'kunti.kashyap@orbitouch-hr.com', 'role_slug' => 'team_leader', 'designation' => 'Team Leader'],
            ['name' => 'Neetu Sharma', 'phone' => '9773895027', 'email' => 'neetu@orbitouch-hr.com', 'role_slug' => 'team_leader', 'designation' => 'Team Leader'],
            ['name' => 'Rani', 'phone' => '9289237364', 'email' => 'rani@orbitouch-hr.com', 'role_slug' => 'team_leader', 'designation' => 'Team Leader'],
            ['name' => 'Shreeparna Acharya', 'phone' => '7827481341', 'email' => 'shriparna@orbitouch-hr.com', 'role_slug' => 'team_leader', 'designation' => 'Team Leader'],
            ['name' => 'Kajal', 'phone' => '9873641292', 'email' => 'kajal.rathore@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Akshita Nayal', 'phone' => '9266128961', 'email' => 'akshita@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Divanshi Gupta', 'phone' => '9211711372', 'email' => 'divanshi@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Gunjan', 'phone' => '7701969169', 'email' => 'gunjan@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Himanshi Arya', 'phone' => '9588740077', 'email' => 'himanshi@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Manshi Agnihotri', 'phone' => '9211711370', 'email' => 'manshi@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Meenu Badol', 'phone' => '9266128960', 'email' => 'meenu@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Munisha Thakur', 'phone' => '9211711367', 'email' => 'munisha@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Pooja Singh', 'phone' => '9211711379', 'email' => 'pooja.singh@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Sakshi Kaur', 'phone' => '9289321002', 'email' => 'sakshi@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
            ['name' => 'Suhani Sisodiya', 'phone' => '9266128956', 'email' => 'suhani@orbitouch-hr.com', 'role_slug' => 'recruiter', 'designation' => 'Recruiter'],
        ];
    }

    /**
     * Provision missing employees once (never overwrites existing accounts or deleted accounts).
     *
     * @return array{created: int, skipped: int}
     */
    public function ensureCompanyTeamRoster(bool $force = false): array
    {
        if (! $force && SystemSetting::getValue('company_team_roster_provisioned') === '1') {
            return ['created' => 0, 'skipped' => count(self::companyRoster())];
        }

        $org = Organisation::first();
        $roles = Role::pluck('id', 'slug');
        $adminPass = (string) (config('ats.initial_admin_password') ?: 'OrbiTouch@2026!');
        $employeeSuffix = (string) config('ats.employee_password_suffix', '1234');

        $created = 0;
        $skipped = 0;

        foreach (self::companyRoster() as $member) {
            $email = strtolower(trim($member['email']));

            // Never recreate or overwrite an account that already exists (even if soft-deleted by Admin)
            if (User::withTrashed()->where('email', $email)->exists()) {
                $skipped++;

                continue;
            }

            $roleId = $roles[$member['role_slug']] ?? $roles['recruiter'] ?? null;
            if (! $roleId) {
                $skipped++;

                continue;
            }

            $firstName = ucfirst(strtolower(explode(' ', trim($member['name']))[0]));
            $plainPassword = $member['role_slug'] === 'super_admin'
                ? $adminPass
                : "{$firstName}@{$employeeSuffix}";

            $user = User::create([
                'employee_code' => CodeGeneratorService::next(User::class, 'employee_code', 'ORB-USR-', 3),
                'organisation_id' => $org?->id,
                'role_id' => $roleId,
                'name' => $member['name'],
                'email' => $email,
                'phone' => $member['phone'],
                'designation' => $member['designation'],
                'email_verified_at' => now(),
                'password' => Hash::make($plainPassword),
                'is_active' => true,
                'daily_sourcing_target' => 10,
                'daily_call_target' => 35,
                'daily_submission_target' => 5,
            ]);

            $this->credentialVaultService->recordIssuedPassword(
                $user,
                $plainPassword,
                'OrbiTouch Team Roster Provisioning'
            );

            $created++;
        }

        SystemSetting::setValue('company_team_roster_provisioned', '1', 'company', 'boolean');

        return ['created' => $created, 'skipped' => $skipped];
    }
}
