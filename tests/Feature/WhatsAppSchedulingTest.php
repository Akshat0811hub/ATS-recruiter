<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\JobRequirement;
use App\Models\Role;
use App\Models\ScheduledWhatsAppMessage;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsAppSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(3, 30));
        Http::preventStrayRequests();
    }

    public function test_two_recruiters_messages_send_from_their_own_numbers_as_each_message_becomes_due(): void
    {
        (new DatabaseSeeder)->seedCoreFoundation();
        $first = $this->recruiter('101001101', '+919800001001');
        $second = $this->recruiter('202002202', '+919800001002');
        $firstJob = $this->job($first);
        $secondJob = $this->job($second);
        Http::fake([
            'https://backend.aisensy.com/campaign/t1/api/v2' => Http::response(['success' => true]),
        ]);
        $this->actingAs($first)->post(route('candidates.store'), [
            'full_name' => 'Sample Recruit One',
            'mobile_number' => '9876541201',
            'job_requirement_id' => $firstJob->id,
            'whatsapp_opt_in' => '1',
            'whatsapp_interview_at' => '2026-12-09T14:00',
            'whatsapp_interview_details' => 'Meeting room 2',
            'whatsapp_messages' => [
                ['template' => 'interview_invite', 'send_at' => '2026-12-09T09:15'],
                ['template' => 'interview_reminder', 'send_at' => '2026-12-09T10:00'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($second)->post(route('candidates.store'), $this->followupPayload($secondJob))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('whatsapp.scheduled.index'))->assertOk()->assertSee('Sample Follow-up Candidate')->assertDontSee('Sample Recruit One');
        $firstMessage = ScheduledWhatsAppMessage::where('recruiter_id', $first->id)->firstOrFail();
        $this->delete(route('whatsapp.scheduled.cancel', $firstMessage))->assertNotFound();

        $this->travel(15)->minutes();
        $this->artisan('ats:send-scheduled-whatsapp')->assertSuccessful();
        $this->artisan('ats:send-scheduled-whatsapp')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://backend.aisensy.com/campaign/t1/api/v2'
            && $request['apiKey'] === '101001101'
            && $request['destination'] === '+919876541201'
            && $request['userName'] === 'Sample Recruit One'
            && $request['campaignName'] === 'interview_invite_en'
            && $request['templateParams'] === ['Sample Recruit One', 'Support Engineer', '09 Dec 2026, 2:00 PM IST', 'Meeting room 2']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://backend.aisensy.com/campaign/t1/api/v2'
            && $request['apiKey'] === '202002202'
            && $request['destination'] === '+919876541202'
            && $request['campaignName'] === 'follow_up_en'
            && $request['templateParams'] === ['Sample Follow-up Candidate', 'Support Engineer']);
        $this->assertDatabaseHas('scheduled_whatsapp_messages', ['template_key' => 'interview_reminder', 'status' => 'scheduled']);

        $this->travel(45)->minutes();
        $this->artisan('ats:send-scheduled-whatsapp')->assertSuccessful();

        Http::assertSentCount(3);
        $this->assertDatabaseHas('scheduled_whatsapp_messages', ['campaign_name' => 'interview_reminder_en', 'status' => 'submitted']);
    }

    public function test_candidate_save_requires_opt_in_when_a_message_is_requested(): void
    {
        (new DatabaseSeeder)->seedCoreFoundation();
        $recruiter = $this->recruiter('101001101', '+919800001001');
        $payload = $this->followupPayload($this->job($recruiter));
        unset($payload['whatsapp_opt_in']);

        $this->actingAs($recruiter)->post(route('candidates.store'), $payload)->assertSessionHasErrors('whatsapp_opt_in');

        $this->assertDatabaseMissing('candidates', ['full_name' => 'Sample Follow-up Candidate']);
        $this->assertDatabaseCount('scheduled_whatsapp_messages', 0);
    }

    public function test_remapping_a_sender_does_not_redirect_a_queued_message_to_another_number(): void
    {
        (new DatabaseSeeder)->seedCoreFoundation();
        $recruiter = $this->recruiter('101001101', '+919800001001');
        $this->actingAs($recruiter)->post(route('candidates.store'), $this->followupPayload($this->job($recruiter)))
            ->assertRedirect()->assertSessionHasNoErrors();

        $recruiter->update(['aisensy_api_key' => '222001101', 'aisensy_key_fingerprint' => hash('sha256', '222001101'), 'whatsapp_sender_number' => '+919800002222']);
        $this->travel(15)->minutes();
        $this->artisan('ats:send-scheduled-whatsapp')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertDatabaseHas('scheduled_whatsapp_messages', ['sender_key_fingerprint' => hash('sha256', '101001101'), 'status' => 'cancelled']);
    }

    public function test_existing_permission_is_reused_when_the_candidate_is_attached_to_another_job(): void
    {
        (new DatabaseSeeder)->seedCoreFoundation();
        $recruiter = $this->recruiter('101001101', '+919800001001');
        $firstJob = $this->job($recruiter);
        $this->actingAs($recruiter)->post(route('candidates.store'), $this->followupPayload($firstJob))
            ->assertRedirect()->assertSessionHasNoErrors();
        $secondJob = $firstJob->replicate(['job_code']);
        $secondJob->title = 'Support Supervisor';
        $secondJob->save();
        $payload = $this->followupPayload($secondJob);
        $payload['quick_attach_existing'] = '1';
        unset($payload['whatsapp_opt_in']);

        $this->post(route('candidates.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('scheduled_whatsapp_messages', 2);
    }

    public function test_only_an_admin_can_map_a_sender_and_project_keys_are_encrypted_and_unique(): void
    {
        (new DatabaseSeeder)->seedCoreFoundation();
        $recruiter = $this->recruiter('101001101', '+919800001001');
        $other = $this->recruiter('202002202', '+919800001002');
        $admin = User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
        $url = route('admin.whatsapp.senders.update', $recruiter);
        $data = [
            'whatsapp_sender_number' => '+91 98000 03003',
            'aisensy_api_key' => 'new-project-key',
            'aisensy_campaigns' => ['follow_up' => 'follow_up_en'],
        ];

        $this->actingAs($recruiter)->put($url, $data)->assertForbidden();
        $this->actingAs($admin)->put($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $recruiter->refresh();
        $this->assertSame('new-project-key', $recruiter->aisensy_api_key);
        $this->assertNotSame('new-project-key', $recruiter->getRawOriginal('aisensy_api_key'));
        $this->assertSame('+919800003003', $recruiter->whatsapp_sender_number);

        $data['whatsapp_sender_number'] = '+919800001555';
        $this->put(route('admin.whatsapp.senders.update', $other), $data)->assertSessionHasErrors('aisensy_api_key');
        $this->assertNull(session()->getOldInput('aisensy_api_key'));
    }

    public function test_rejected_submission_is_not_reported_as_delivered_and_is_not_retried(): void
    {
        (new DatabaseSeeder)->seedCoreFoundation();
        $recruiter = $this->recruiter('101001101', '+919800001001');
        Http::fake([
            'https://backend.aisensy.com/campaign/t1/api/v2' => Http::response(['success' => false], 400),
        ]);
        $this->actingAs($recruiter)->post(route('candidates.store'), $this->followupPayload($this->job($recruiter)))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->travel(15)->minutes();
        $this->artisan('ats:send-scheduled-whatsapp')->assertSuccessful();
        $this->artisan('ats:send-scheduled-whatsapp')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertDatabaseHas('scheduled_whatsapp_messages', ['status' => 'failed']);
    }

    private function recruiter(string $apiKey, string $number): User
    {
        return User::factory()->create([
            'role_id' => Role::where('slug', 'recruiter')->value('id'),
            'is_active' => true,
            'aisensy_api_key' => $apiKey,
            'aisensy_key_fingerprint' => hash('sha256', $apiKey),
            'aisensy_campaigns' => [
                'interview_invite' => 'interview_invite_en',
                'interview_reminder' => 'interview_reminder_en',
                'follow_up' => 'follow_up_en',
            ],
            'whatsapp_sender_number' => $number,
        ]);
    }

    private function job(User $owner): JobRequirement
    {
        $client = Client::create([
            'company_name' => 'Sample Employer '.$owner->id,
            'primary_hr_name' => 'Sample Contact',
            'primary_hr_phone' => '+919800000001',
            'primary_hr_email' => 'hr'.$owner->id.'@example.test',
        ]);

        return JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'Support Engineer',
            'openings_count' => 1,
            'location' => 'Delhi',
            'created_by' => $owner->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function followupPayload(JobRequirement $job): array
    {
        return [
            'full_name' => 'Sample Follow-up Candidate',
            'mobile_number' => '9876541202',
            'job_requirement_id' => $job->id,
            'whatsapp_opt_in' => '1',
            'whatsapp_messages' => [
                ['template' => 'follow_up', 'send_at' => '2026-12-09T09:15'],
            ],
        ];
    }
}
