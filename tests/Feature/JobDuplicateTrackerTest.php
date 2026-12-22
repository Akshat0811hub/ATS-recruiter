<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class JobDuplicateTrackerTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $managerA;

    protected User $managerB;

    protected Client $clientA;

    protected Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();
        (new DatabaseSeeder)->seedCoreFoundation();

        $this->superAdmin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $managerRole = Role::where('slug', 'manager')->firstOrFail();

        $this->managerA = User::create([
            'employee_code' => 'ORB-MGR-801',
            'role_id' => $managerRole->id,
            'name' => 'Aarav Manager',
            'email' => 'aarav.mgr@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        $this->managerB = User::create([
            'employee_code' => 'ORB-MGR-802',
            'role_id' => $managerRole->id,
            'name' => 'Sneha Manager',
            'email' => 'sneha.mgr@orbitouch-hr.com',
            'password' => Hash::make('OrbiTouch@2026!'),
            'is_active' => true,
        ]);

        Team::create([
            'code' => 'ORB-TM-801',
            'name' => 'Team Alpha',
            'manager_id' => $this->managerA->id,
            'is_active' => true,
        ]);

        Team::create([
            'code' => 'ORB-TM-802',
            'name' => 'Team Beta',
            'manager_id' => $this->managerB->id,
            'is_active' => true,
        ]);

        $this->clientA = Client::create([
            'company_name' => 'Apex FinTech Solutions',
            'industry' => 'FinTech',
            'primary_hr_name' => 'Pooja Mehta',
            'primary_hr_phone' => '+91 9811100011',
            'primary_hr_email' => 'pooja@apexfintech.example.com',
            'status' => 'active',
        ]);

        $this->clientB = Client::create([
            'company_name' => 'Vanguard Retail Pvt Ltd',
            'industry' => 'Retail',
            'primary_hr_name' => 'Vikram Rao',
            'primary_hr_phone' => '+91 9811100022',
            'primary_hr_email' => 'vikram@vanguard.example.com',
            'status' => 'active',
        ]);
    }

    public function test_live_check_detects_exact_and_similar_job_openings_across_users_and_clients(): void
    {
        $existingJob = JobRequirement::create([
            'job_code' => 'JOB-DUP-001',
            'client_id' => $this->clientA->id,
            'title' => 'Senior Laravel Developer',
            'location' => 'Mumbai',
            'openings_count' => 3,
            'status' => 'assigned',
            'created_by' => $this->managerA->id,
        ]);

        // Another user (Manager B) checks with different casing/punctuation -> exact active match detected!
        $exactResponse = $this->actingAs($this->managerB)
            ->getJson(route('jobs.check-duplicates', [
                'client_id' => $this->clientA->id,
                'title' => 'senior  laravel - developer',
                'location' => 'Mumbai',
            ]))
            ->assertOk()
            ->assertJsonPath('has_exact_active', true)
            ->assertJsonPath('client_active_jobs_count', 1)
            ->assertJsonPath('duplicates.0.job_code', 'JOB-DUP-001')
            ->assertJsonPath('duplicates.0.match_level', 'exact')
            ->assertJsonPath('duplicates.0.created_by_name', 'Aarav Manager');

        $this->assertTrue($exactResponse->json('duplicates.0.is_active'));

        // Similar title for same client -> flagged as similar (not exact)
        $this->actingAs($this->managerB)
            ->getJson(route('jobs.check-duplicates', [
                'client_id' => $this->clientA->id,
                'title' => 'Laravel Developer',
            ]))
            ->assertOk()
            ->assertJsonPath('has_exact_active', false)
            ->assertJsonPath('duplicates.0.job_code', 'JOB-DUP-001')
            ->assertJsonPath('duplicates.0.match_level', 'similar');

        // Typing existing client name in "Add New Client" mode also catches duplicate & warns existing client
        $this->actingAs($this->superAdmin)
            ->getJson(route('jobs.check-duplicates', [
                'client_name' => 'apex fintech solutions',
                'title' => 'Senior Laravel Developer',
            ]))
            ->assertOk()
            ->assertJsonPath('has_exact_active', true)
            ->assertJsonPath('existing_client.id', $this->clientA->id);

        // Same title for a DIFFERENT client is NOT flagged as duplicate
        $this->actingAs($this->superAdmin)
            ->getJson(route('jobs.check-duplicates', [
                'client_id' => $this->clientB->id,
                'title' => 'Senior Laravel Developer',
            ]))
            ->assertOk()
            ->assertJsonPath('has_exact_active', false)
            ->assertJsonCount(0, 'duplicates');

        // Editing the existing job itself excludes its own ID
        $this->actingAs($this->superAdmin)
            ->getJson(route('jobs.check-duplicates', [
                'client_id' => $this->clientA->id,
                'title' => 'Senior Laravel Developer',
                'exclude_job_id' => $existingJob->id,
            ]))
            ->assertOk()
            ->assertJsonPath('has_exact_active', false)
            ->assertJsonCount(0, 'duplicates');
    }

    public function test_store_blocks_exact_active_duplicate_unless_explicitly_confirmed(): void
    {
        JobRequirement::create([
            'job_code' => 'JOB-DUP-002',
            'client_id' => $this->clientA->id,
            'title' => 'Sales Executive',
            'location' => 'Delhi',
            'openings_count' => 2,
            'status' => 'approved',
            'created_by' => $this->superAdmin->id,
        ]);

        // Attempt creating exact duplicate without allow_duplicate_confirm -> blocked!
        $this->actingAs($this->superAdmin)
            ->from(route('jobs.create'))
            ->post(route('jobs.store'), [
                'client_mode' => 'existing',
                'client_id' => $this->clientA->id,
                'title' => 'sales   executive',
                'openings_count' => 1,
                'location' => 'Delhi',
            ])
            ->assertRedirect(route('jobs.create'))
            ->assertSessionHasErrors('title')
            ->assertSessionHas('duplicate_job_matches');

        $this->assertSame(1, JobRequirement::where('client_id', $this->clientA->id)->count());

        // Submitting with explicit allow_duplicate_confirm=1 succeeds
        $this->actingAs($this->superAdmin)
            ->post(route('jobs.store'), [
                'client_mode' => 'existing',
                'client_id' => $this->clientA->id,
                'title' => 'Sales Executive',
                'openings_count' => 1,
                'location' => 'Noida',
                'allow_duplicate_confirm' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, JobRequirement::where('client_id', $this->clientA->id)->count());

        // Manage Job Openings page now displays the Duplicate Opening Tracker banner!
        $this->actingAs($this->superAdmin)
            ->get(route('jobs.index'))
            ->assertOk()
            ->assertSee('Duplicate Opening Tracker:')
            ->assertSee('JOB-DUP-002');
    }

    public function test_closed_opening_with_same_title_does_not_block_new_opening(): void
    {
        JobRequirement::create([
            'job_code' => 'JOB-DUP-003',
            'client_id' => $this->clientA->id,
            'title' => 'QA Automation Engineer',
            'location' => 'Pune',
            'openings_count' => 1,
            'status' => 'successfully_closed',
            'created_by' => $this->superAdmin->id,
        ]);

        $this->actingAs($this->superAdmin)
            ->post(route('jobs.store'), [
                'client_mode' => 'existing',
                'client_id' => $this->clientA->id,
                'title' => 'QA Automation Engineer',
                'openings_count' => 2,
                'location' => 'Pune',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, JobRequirement::where('client_id', $this->clientA->id)->count());
    }
}
