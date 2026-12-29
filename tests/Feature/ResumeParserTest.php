<?php

namespace Tests\Feature;

use App\Http\Controllers\JobRequirementController;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\EmailLog;
use App\Models\JobAssignment;
use App\Models\JobRequirement;
use App\Models\ResumeVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\StorageManagementService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResumeParserTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_upload_reads_fragmented_text_and_resume_fields(): void
    {
        $user = $this->resumeRecruiter();
        $content = <<<'PDF'
        BT
        /F1 20 Tf
        1 0 0 1 45 770 Tm
        [(!lodie) -280 (D'Souza)] TJ
        /F1 11 Tf
        1 0 0 1 45 740 Tm
        (Email: elodie.) Tj [(dsouza) <406578616D706C652E636F6D>] TJ
        0 -16 Td
        (Phone: +91 \(987\) 654-3210) Tj
        0 -16 Td
        (Current Location: Navi Mumbai) Tj
        0 -16 Td
        (Total Experience: 4 years 6 months) Tj
        0 -16 Td
        (Expected CTC: INR 12,50,000) Tj
        0 -16 Td
        (Availability: Immediately) Tj
        0 -16 Td
        (Technical Skills: FMEA, SAP S/4HANA, Python) Tj
        0 -16 Td
        (Education) Tj
        0 -16 Td
        (Bachelor of Engineering) Tj
        ET
        PDF;
        $resume = $this->pdfResume($content);

        $response = $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume]);

        $response->assertOk()->assertJsonPath('data.text_status', 'readable')
            ->assertJsonPath('data.full_name', "Élodie D'Souza")
            ->assertJsonPath('data.email', 'elodie.dsouza@example.com')
            ->assertJsonPath('data.mobile_number', '9876543210')
            ->assertJsonPath('data.current_location', 'Navi Mumbai')
            ->assertJsonPath('data.total_experience', 4.5)
            ->assertJsonPath('data.current_ctc', null)
            ->assertJsonPath('data.expected_ctc', 1250000)
            ->assertJsonPath('data.notice_period_days', 0)
            ->assertJsonPath('data.skills_csv', 'FMEA, SAP S/4HANA, Python');
    }

    public function test_image_only_pdf_does_not_treat_filename_or_metadata_as_candidate_fields(): void
    {
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume('q 400 0 0 400 40 300 cm /Im0 Do Q');

        $response = $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume]);

        $response->assertOk()->assertJsonPath('data.text_status', 'unreadable')
            ->assertJsonPath('data.is_image_only', true)
            ->assertJsonPath('data.full_name', null)
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.detected_fields', []);
        $this->assertNotEmpty($response->json('data.parse_notice'));
    }

    public function test_two_column_interleaved_pdf_extracts_clean_fields_without_mixing_columns(): void
    {
        $user = $this->resumeRecruiter();
        // Left sidebar at x=35 and right main column at x=230 sharing the exact same Y coordinates.
        $content = <<<'PDF'
        BT
        /F1 11 Tf
        1 0 0 1 35 740 Tm (CONTACT) Tj
        1 0 0 1 230 740 Tm /F1 18 Tf (Rohan Sharma) Tj
        /F1 11 Tf
        1 0 0 1 35 720 Tm (Mob: +91-98111-22334) Tj
        1 0 0 1 230 720 Tm (Senior Backend Developer) Tj
        1 0 0 1 35 700 Tm (rohan.dev92@example.com) Tj
        1 0 0 1 230 700 Tm (Total Experience: 3 yrs 6 mos) Tj
        1 0 0 1 35 680 Tm (Location: Gurugram) Tj
        1 0 0 1 230 680 Tm (Current CTC: 8.5 LPA) Tj
        1 0 0 1 35 660 Tm (Immediate Joiner) Tj
        1 0 0 1 230 660 Tm (Expected CTC: INR 12,00,000) Tj
        1 0 0 1 35 640 Tm (Technical Skills) Tj
        1 0 0 1 35 622 Tm (Languages: PHP, Python) Tj
        1 0 0 1 35 604 Tm (Frameworks: Laravel, React) Tj
        ET
        PDF;
        $resume = $this->pdfResume($content);

        $response = $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume]);

        $response->assertOk()
            ->assertJsonPath('data.text_status', 'readable')
            ->assertJsonPath('data.full_name', 'Rohan Sharma')
            ->assertJsonPath('data.mobile_number', '9811122334')
            ->assertJsonPath('data.email', 'rohan.dev92@example.com')
            ->assertJsonPath('data.current_location', 'Gurugram')
            ->assertJsonPath('data.total_experience', 3.5)
            ->assertJsonPath('data.current_ctc', 850000)
            ->assertJsonPath('data.expected_ctc', 1200000)
            ->assertJsonPath('data.notice_period_days', 0)
            ->assertJsonPath('data.skills_csv', 'PHP, Python, Laravel, React');
    }

    public function test_multipage_word_browser_pdf_with_reused_f1_font_names_decodes_both_pages(): void
    {
        $user = $this->resumeRecruiter();

        $cmap1 = <<<'PDF'
        /CIDInit /ProcSet findresource begin
        12 dict begin begincmap
        1 begincodespacerange <20> <7E> endcodespacerange
        1 beginbfrange <20> <7E> <0020> endbfrange
        endcmap CMapName currentdict /CMap defineresource pop end end
        PDF;
        $cmap2 = $cmap1;

        $page1Stream = gzcompress("BT\n/F1 16 Tf\n1 0 0 1 40 750 Tm (Meera Nair) Tj\n/F1 11 Tf\n1 0 0 1 40 725 Tm (Phone: 09876501234) Tj\n1 0 0 1 40 705 Tm (meera.nair@example.com) Tj\nET");
        $page2Stream = gzcompress("BT\n/F1 11 Tf\n1 0 0 1 40 740 Tm (Current Location: Bengaluru) Tj\n1 0 0 1 40 720 Tm (Expected CTC: 15 LPA) Tj\n1 0 0 1 40 700 Tm (Notice Period: 2 months) Tj\nET");

        // Page 1 uses /F1 -> obj 5 (indirect /Resources 4 0 R); Page 2 also uses /F1 -> obj 9 (indirect /Resources 8 0 R).
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 2 /Kids [3 0 R 7 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources 4 0 R /Contents 6 0 R >>',
            '<< /Font << /F1 5 0 R >> >>',
            '<< /Type /Font /Subtype /Type0 /BaseFont /Calibri /ToUnicode 11 0 R >>',
            '<< /Length '.strlen($page1Stream)." /Filter /FlateDecode >>\nstream\n".$page1Stream."\nendstream",
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources 8 0 R /Contents 10 0 R >>',
            '<< /Font << /F1 9 0 R >> >>',
            '<< /Type /Font /Subtype /Type0 /BaseFont /Calibri /ToUnicode 12 0 R >>',
            '<< /Length '.strlen($page2Stream)." /Filter /FlateDecode >>\nstream\n".$page2Stream."\nendstream",
            '<< /Length '.strlen($cmap1)." >>\nstream\n".$cmap1."\nendstream",
            '<< /Length '.strlen($cmap2)." >>\nstream\n".$cmap2."\nendstream",
        ];

        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n{$xref}trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        $resume = UploadedFile::fake()->createWithContent('NotCandidateName.pdf', $pdf);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Meera Nair')
            ->assertJsonPath('data.mobile_number', '9876501234')
            ->assertJsonPath('data.email', 'meera.nair@example.com')
            ->assertJsonPath('data.current_location', 'Bengaluru')
            ->assertJsonPath('data.current_ctc', null)
            ->assertJsonPath('data.expected_ctc', 1500000)
            ->assertJsonPath('data.notice_period_days', 60);
    }

    public function test_pdf_upload_prefers_the_name_supported_by_the_resume_email_over_sidebar_text(): void
    {
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 11 Tf
        35 730 Td
        (Customer Success) Tj
        0 -16 Td
        (Account Management) Tj
        0 -16 Td
        (Salesforce) Tj
        ET
        BT
        /F1 16 Tf
        220 730 Td
        (Ananya Kumar) Tj
        0 -16 Td
        (ananya.kumar@example.com) Tj
        ET
        PDF);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Ananya Kumar');
    }

    public function test_saving_directly_with_a_pdf_keeps_manual_details_and_fills_zero_day_notice(): void
    {
        Storage::fake('local');
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 13 Tf
        45 740 Td
        (Ananya Kumar) Tj
        0 -16 Td
        (Mobile: 9876543210) Tj
        0 -16 Td
        (Current Salary: INR 60,000 per month) Tj
        0 -16 Td
        (Notice Period: Immediate) Tj
        ET
        PDF);

        $this->actingAs($user)->post(route('candidates.store'), [
            'full_name' => 'Ananya Gupta',
            'resume_file' => $resume,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('candidates', [
            'full_name' => 'Ananya Gupta',
            'mobile_number' => '9876543210',
            'current_ctc' => 720000,
            'notice_period_days' => 0,
        ]);
    }

    public function test_parser_ignores_os_noise_like_linux_x_and_matches_reversed_concatenated_email_name(): void
    {
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 11 Tf
        45 760 Td
        (Linux X) Tj
        0 -18 Td
        (Akshat Singh) Tj
        0 -16 Td
        (9599535114) Tj
        0 -16 Td
        (singhakshat875@gmail.com) Tj
        ET
        PDF);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Akshat Singh')
            ->assertJsonPath('data.mobile_number', '9599535114')
            ->assertJsonPath('data.email', 'singhakshat875@gmail.com');
    }

    public function test_binary_pdf_containing_random_short_tag_bytes_in_stream_is_not_falsely_blocked(): void
    {
        Storage::fake('local');
        $storage = app(StorageManagementService::class);
        $pdfWithBinarySeq = "%PDF-1.4\n1 0 obj\n<< /Length 24 >>\nstream\n\x00\xFF<?=randombinary\x01\nendstream\nendobj\n%%EOF\n";
        $file = UploadedFile::fake()->createWithContent('Sonali_Resume.pdf', $pdfWithBinarySeq);

        $record = $storage->storePrivateFile($file, 'resume');
        $this->assertSame('pdf', $record->extension);
    }

    public function test_bgv_report_pdf_never_uses_report_title_or_verifier_and_reads_next_line_candidate_name(): void
    {
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 18 Tf
        45 770 Td
        (Background Verification Report) Tj
        /F1 11 Tf
        0 -20 Td
        (Orbitouch Outsourcing Private Limited) Tj
        0 -16 Td
        (Company Name: Envoys Electronics Pvt. Ltd.) Tj
        0 -16 Td
        (Verified By) Tj
        0 -16 Td
        (Vikram Mehta) Tj
        0 -16 Td
        (Reference Name: Suresh Patel) Tj
        0 -18 Td
        (Candidate Name) Tj
        0 -16 Td
        (Neha Joshi) Tj
        0 -16 Td
        (Mobile: +91 98100 54321) Tj
        0 -16 Td
        (Email: neha.joshi@example.com) Tj
        0 -16 Td
        (Current Location: Noida) Tj
        ET
        PDF);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Neha Joshi')
            ->assertJsonPath('data.mobile_number', '9810054321')
            ->assertJsonPath('data.email', 'neha.joshi@example.com')
            ->assertJsonPath('data.current_location', 'Noida');
    }

    public function test_bgv_report_with_no_reliable_name_leaves_full_name_blank_and_fills_other_details(): void
    {
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 18 Tf
        45 770 Td
        (Background Verification Report) Tj
        /F1 11 Tf
        0 -18 Td
        (Confidential) Tj
        0 -16 Td
        (Company Name: Acme Solutions Pvt. Ltd.) Tj
        0 -16 Td
        (Verified By: Vikram Mehta) Tj
        0 -16 Td
        (Phone: +91 98711 22334) Tj
        0 -16 Td
        (Email: candidate88@example.com) Tj
        0 -16 Td
        (Current Location: Pune) Tj
        ET
        PDF);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', null)
            ->assertJsonPath('data.mobile_number', '9871122334')
            ->assertJsonPath('data.email', 'candidate88@example.com')
            ->assertJsonPath('data.current_location', 'Pune');
    }

    public function test_naukri_and_linkedin_resume_formats_parse_accurately(): void
    {
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 18 Tf
        45 770 Td
        (Deepak Malhotra) Tj
        /F1 11 Tf
        0 -18 Td
        (Mob: +91 98112 33445 | deepak.malhotra@example.com) Tj
        0 -16 Td
        (Current Location: Delhi / NCR) Tj
        0 -16 Td
        (Total Exp: 4 Yr\(s\) 6 Month\(s\)) Tj
        0 -16 Td
        (Annual Salary: Rs. 8.50 Lac\(s\)) Tj
        0 -16 Td
        (Notice Period: 15 Days or less) Tj
        0 -16 Td
        (Top Skills) Tj
        0 -16 Td
        (HR Operations, Payroll, Compliance) Tj
        ET
        PDF);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Deepak Malhotra')
            ->assertJsonPath('data.mobile_number', '9811233445')
            ->assertJsonPath('data.email', 'deepak.malhotra@example.com')
            ->assertJsonPath('data.current_location', 'Delhi / NCR')
            ->assertJsonPath('data.total_experience', 4.5)
            ->assertJsonPath('data.current_ctc', 850000)
            ->assertJsonPath('data.notice_period_days', 15)
            ->assertJsonPath('data.skills_csv', 'HR Operations, Payroll, Compliance');
    }

    public function test_pdf_with_asciihex_flate_filter_chain_and_inherited_pages_resources_is_readable(): void
    {
        $user = $this->resumeRecruiter();
        $streamRaw = "BT\n/F1 16 Tf\n45 760 Td (Sonal Gupta) Tj\n/F1 11 Tf\n0 -18 Td (Phone: +91 98222 11009) Tj\n0 -16 Td (sonal.gupta@example.com) Tj\nET";
        $encoded = strtoupper(bin2hex(gzcompress($streamRaw))).'>';

        // Resources are defined on parent /Pages (obj 2), NOT on /Page (obj 3), and stream uses [/ASCIIHexDecode /FlateDecode].
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] /Resources << /Font << /F1 4 0 R >> >> >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($encoded)." /Filter [/ASCIIHexDecode /FlateDecode] >>\nstream\n".$encoded."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n{$xref}trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        $file = UploadedFile::fake()->createWithContent('Sonal.pdf', $pdf);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $file])
            ->assertOk()
            ->assertJsonPath('data.text_status', 'readable')
            ->assertJsonPath('data.full_name', 'Sonal Gupta')
            ->assertJsonPath('data.mobile_number', '9822211009')
            ->assertJsonPath('data.email', 'sonal.gupta@example.com');
    }

    public function test_duplicate_candidate_on_same_opening_reports_stage_and_dropped_candidate_can_be_restored(): void
    {
        $admin = $this->resumeRecruiter();
        $client = Client::create([
            'company_name' => 'Test Electronics Pvt Ltd',
            'primary_hr_name' => 'HR Lead',
            'primary_hr_email' => 'hr@testelec.example.com',
            'primary_hr_phone' => '9800011223',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        $job = JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'HR Manager',
            'openings_count' => 2,
            'location' => 'Gurugram',
            'status' => 'active',
        ]);
        $cand = Candidate::create([
            'full_name' => 'Sonali Srivastava',
            'mobile_number' => '8942960830',
            'email' => 'sonali.srivastava@example.com',
            'assigned_recruiter_id' => $admin->id,
            'created_by' => $admin->id,
        ]);
        $app = CandidateApplication::create([
            'candidate_id' => $cand->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $admin->id,
            'pipeline_stage' => 'screened',
        ]);

        // Re-adding the same candidate to the same opening reports exact opening + stage
        $this->actingAs($admin)->post(route('candidates.store'), [
            'full_name' => 'Sonali Srivastava',
            'mobile_number' => '8942960830',
            'email' => 'sonali.srivastava@example.com',
            'job_requirement_id' => $job->id,
            'quick_attach_existing' => '1',
        ])->assertRedirect()
            ->assertSessionHas('duplicate_warning', fn (string $msg) => str_contains($msg, 'Already exists in this opening') && str_contains($msg, 'Screened'));

        // Drop the candidate, then restore back to Internal Screening (screened)
        $this->actingAs($admin)->postJson(route('applications.transition', $app), [
            'target_stage' => 'dropped_out',
            'lock_version' => $app->lock_version,
        ])->assertOk()->assertJsonPath('new_stage', 'dropped_out');

        $this->actingAs($admin)->get(route('jobs.show', $job))
            ->assertOk()
            ->assertSee('Dropped / Hold');

        $this->actingAs($admin)->postJson(route('applications.transition', $app), [
            'target_stage' => 'screened',
            'lock_version' => $app->fresh()->lock_version,
            'reason' => 'Restored to active pipeline',
        ])->assertOk()->assertJsonPath('new_stage', 'screened');

        $this->assertTrue((bool) $app->fresh()->is_active);
    }

    public function test_recruiter_can_rename_resume_enter_free_decimal_ctc_and_share_view_splits_unshared_above_shared(): void
    {
        Storage::fake('local');
        $admin = $this->resumeRecruiter();
        $client = Client::create([
            'company_name' => 'Rainbow Creative',
            'primary_hr_name' => 'HR',
            'primary_hr_email' => 'hr@rainbow.example.com',
            'primary_hr_phone' => '9800099887',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        $job = JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'HR Executive',
            'openings_count' => 3,
            'location' => 'Bhiwadi',
            'status' => 'active',
        ]);
        $cand1 = Candidate::create([
            'full_name' => 'Priya Yadav',
            'mobile_number' => '8950344746',
            'email' => 'priya.yadav@example.com',
            'assigned_recruiter_id' => $admin->id,
            'created_by' => $admin->id,
        ]);
        $storage = app(StorageManagementService::class)->storePrivateFile($this->pdfResume("BT\n/F1 12 Tf 40 750 Td (Priya Yadav) Tj\nET"), 'resume', Candidate::class, $cand1->id);
        $rv = ResumeVersion::create([
            'candidate_id' => $cand1->id,
            'version_number' => 1,
            'storage_record_id' => $storage->id,
            'original_filename' => 'PRIYA RESUME.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => $storage->size_bytes,
            'sha256_checksum' => $storage->sha256_checksum,
            'is_primary' => true,
            'uploaded_by' => $admin->id,
        ]);

        // Rename resume PDF + enter free decimal CTC (even expected < current)
        $this->actingAs($admin)->put(route('candidates.update', $cand1), [
            'full_name' => 'Priya Yadav',
            'mobile_number' => '8950344746',
            'email' => 'priya.yadav@example.com',
            'current_ctc_lakhs' => '3.75',
            'expected_ctc_lakhs' => '2.50',
            'resume_display_name' => 'Priya_Yadav_HR_Executive',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Priya_Yadav_HR_Executive.pdf', $rv->fresh()->original_filename);
        $this->assertSame('Priya_Yadav_HR_Executive.pdf', $storage->fresh()->original_name);
        $this->assertEquals(375000, (int) $cand1->fresh()->current_ctc);
        $this->assertEquals(250000, (int) $cand1->fresh()->expected_ctc);

        // Share view: none pre-selected (selectedIds: []), unshared candidate appears ABOVE already-shared candidate
        $cand2 = Candidate::create([
            'full_name' => 'Aarti Unshared',
            'mobile_number' => '9811100022',
            'assigned_recruiter_id' => $admin->id,
            'created_by' => $admin->id,
        ]);
        $appShared = CandidateApplication::create([
            'candidate_id' => $cand1->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $admin->id,
            'pipeline_stage' => 'submitted',
        ]);
        ClientSubmission::create([
            'candidate_application_id' => $appShared->id,
            'candidate_id' => $cand1->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $admin->id,
            'snapshot_candidate_name' => 'Priya Yadav',
            'screening_summary' => 'Shared via Client Email',
            'submitted_at' => now(),
        ]);
        CandidateApplication::create([
            'candidate_id' => $cand2->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $admin->id,
            'pipeline_stage' => 'screened',
        ]);

        $shareResponse = $this->actingAs($admin)->get(route('jobs.share', $job))->assertOk();
        $shareResponse->assertSee('selectedIds: []', false);
        $shareResponse->assertSeeInOrder(['Not Shared Yet (1)', 'Aarti Unshared', 'Already Shared with Client (1)', 'Priya Yadav']);
        $shareResponse->assertSee('{{candidates_table}}', false);

        // Profile column always shows the job's title ("HR Executive"), even if candidate had a different previous designation
        $cand1->update(['current_designation' => 'Assistant Executive - HR']);
        $this->assertSame('HR Executive', JobRequirementController::resolveTableColumnValue('{{designation}}', $appShared->fresh(['candidate', 'jobRequirement']), 1));
    }

    public function test_pdf_resume_autofetches_work_history_previous_companies_dates_education_and_links(): void
    {
        Storage::fake('local');
        $user = $this->resumeRecruiter();
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 18 Tf
        45 770 Td
        (Priya Yadav) Tj
        /F1 11 Tf
        0 -16 Td
        (Phone: +91 89503 44746 | yadavpriya2565@gmail.com) Tj
        0 -16 Td
        (Current Location: Rewari | Preferred Location: Bhiwadi) Tj
        0 -16 Td
        (LinkedIn: linkedin.com/in/priya-yadav-hr) Tj
        0 -18 Td
        (Work Experience) Tj
        0 -16 Td
        (Assistant Executive - HR | Uttam Strips Limited) Tj
        0 -16 Td
        (Mar 2025 - Present) Tj
        0 -16 Td
        (HR Executive | Apex Industries Pvt. Ltd.) Tj
        0 -16 Td
        (Jan 2023 - Feb 2025) Tj
        0 -18 Td
        (Education) Tj
        0 -16 Td
        (MBA, Maharshi Dayanand University, 2022) Tj
        ET
        PDF);

        $response = $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume]);

        $response->assertOk()
            ->assertJsonPath('data.full_name', 'Priya Yadav')
            ->assertJsonPath('data.current_employer', 'Uttam Strips Limited')
            ->assertJsonPath('data.current_designation', 'Assistant Executive - HR')
            ->assertJsonPath('data.preferred_location', 'Bhiwadi')
            ->assertJsonPath('data.linkedin_url', 'https://linkedin.com/in/priya-yadav-hr')
            ->assertJsonPath('data.experiences.0.company', 'Uttam Strips Limited')
            ->assertJsonPath('data.experiences.0.from', '2025-03')
            ->assertJsonPath('data.experiences.0.until', '')
            ->assertJsonPath('data.experiences.1.company', 'Apex Industries Pvt. Ltd.')
            ->assertJsonPath('data.experiences.1.from', '2023-01')
            ->assertJsonPath('data.experiences.1.until', '2025-02')
            ->assertJsonPath('data.academics.0.education', 'MBA')
            ->assertJsonPath('data.academics.0.passing_year', '2022');

        // Saving the candidate automatically persists structured experiences & education into the profile
        $this->actingAs($user)->post(route('candidates.store'), [
            'full_name' => 'Priya Yadav',
            'mobile_number' => '8950344746',
            'resume_file' => $resume,
            'resume_autofilled' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $saved = Candidate::where('mobile_number', '8950344746')->firstOrFail();
        $this->assertSame('Uttam Strips Limited', $saved->current_employer);
        $this->assertSame('Assistant Executive - HR', $saved->current_designation);
        $this->assertCount(2, $saved->custom_fields_data['experiences'] ?? []);
        $this->assertSame('2025-03', $saved->custom_fields_data['experiences'][0]['from']);
    }

    public function test_screening_feedback_schedule_round_modal_schedules_interview_and_sends_formatted_candidate_email(): void
    {
        Mail::fake();
        $admin = $this->resumeRecruiter();
        $client = Client::create([
            'company_name' => 'Rainbow Creative',
            'primary_hr_name' => 'Jinendra',
            'primary_hr_email' => 'jinendra@rainbow.example.com',
            'primary_hr_phone' => '9800099111',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        $job = JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'HR Executive',
            'openings_count' => 2,
            'location' => 'Bhiwadi',
            'status' => 'active',
        ]);
        $cand = Candidate::create([
            'full_name' => 'Richa Singh',
            'mobile_number' => '7380933237',
            'email' => 'singhricha9565@gmail.com',
            'assigned_recruiter_id' => $admin->id,
            'created_by' => $admin->id,
        ]);
        $app = CandidateApplication::create([
            'candidate_id' => $cand->id,
            'job_requirement_id' => $job->id,
            'client_id' => $client->id,
            'recruiter_id' => $admin->id,
            'pipeline_stage' => 'submitted',
        ]);

        // Job Tracker page shows Schedule button & modal
        $this->actingAs($admin)->get(route('jobs.show', $job))
            ->assertOk()
            ->assertSee('Schedule Round')
            ->assertSee('Notify Candidate');

        // Schedule Round submits date + time slot + custom editable template with placeholders
        $this->actingAs($admin)->post(route('applications.interviews.schedule', $app), [
            'comment' => 'Virtual round with HR panel',
            'interview_date' => '2026-12-12',
            'interview_time' => '14:30',
            'mode' => 'video',
            'meeting_link' => 'https://meet.google.com/abc-defg-hij',
            'notify_candidate' => '1',
            'to_email' => 'singhricha9565@gmail.com',
            'email_subject' => 'Interview Invitation - {{schedule_datetime}}',
            'email_body' => "Dear {{candidate_name}},\n\nInterview Details:\nDate: {{schedule_datetime}}\n\nBest Regards,\nTeam orbitouch outsourcing private limited",
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('interview_scheduled', $app->fresh()->pipeline_stage);
        $this->assertDatabaseHas('interview_records', [
            'candidate_application_id' => $app->id,
            'interview_time' => '14:30',
            'mode' => 'video',
        ]);
        $log = EmailLog::where('recipient_email', 'singhricha9565@gmail.com')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('12 Dec 2026, 2:30 PM IST', $log->subject);
        $this->assertStringContainsString('Dear Richa Singh,', $log->body_preview);
        $this->assertStringContainsString('https://meet.google.com/abc-defg-hij', $log->body_preview);
    }

    public function test_recruiter_adding_candidate_from_view_candidates_redirects_back_to_job_without_403(): void
    {
        $admin = $this->resumeRecruiter();
        $recruiterRole = Role::where('slug', 'recruiter')->firstOrFail();
        $recruiter = User::create([
            'name' => 'Pooja Singh',
            'email' => 'pooja.recruiter@orbitouch-hr.com',
            'password' => Hash::make('Secret@123'),
            'role_id' => $recruiterRole->id,
            'is_active' => true,
        ]);

        $client = Client::create([
            'company_name' => 'Rainbow Creative',
            'primary_hr_name' => 'Jinendra',
            'primary_hr_email' => 'hr@rainbow.example.com',
            'primary_hr_phone' => '9800099112',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        $job = JobRequirement::create([
            'client_id' => $client->id,
            'title' => 'HR Executive',
            'openings_count' => 2,
            'location' => 'Bhiwadi',
            'status' => 'active',
        ]);
        JobAssignment::create([
            'job_requirement_id' => $job->id,
            'recruiter_id' => $recruiter->id,
            'assigned_by' => $admin->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        // Even while Admin uses "View As" for Pooja, adding from View Candidates attributes ownership to Pooja & stays on jobs.show without 403
        $response = $this->actingAs($admin)
            ->withSession(['view_as_user_id' => $recruiter->id])
            ->followingRedirects()
            ->post(route('candidates.store'), [
                'full_name' => 'Sandhya Singh',
                'mobile_number' => '9135088671',
                'email' => 'sandhya@example.com',
                'job_requirement_id' => $job->id,
                'quick_attach_existing' => '1',
            ]);

        $response->assertOk()
            ->assertSee('Sandhya Singh')
            ->assertSee('added to this job opening');

        $cand = Candidate::where('mobile_number', '9135088671')->firstOrFail();
        $this->assertSame($recruiter->id, (int) $cand->assigned_recruiter_id);

        // And opening candidate profile directly as recruiter works even with View As active
        $this->actingAs($recruiter)->get(route('candidates.show', $cand))->assertOk();
    }

    public function test_pdf_with_tf_before_bt_and_unbommed_utf16be_decodes_cleanly(): void
    {
        $user = $this->resumeRecruiter();
        $utf16Hex = fn (string $s): string => strtoupper(bin2hex(mb_convert_encoding($s, 'UTF-16BE', 'UTF-8')));
        // Tf placed BEFORE BT, and strings encoded in un-BOMmed UTF-16BE hex
        $streamRaw = "/F1 16 Tf\nBT\n45 770 Td <".$utf16Hex('Ritu Chauhan')."> Tj\n0 -18 Td <".$utf16Hex('Mob: +91 98111 44556')."> Tj\n0 -16 Td <".$utf16Hex('ritu.chauhan@example.com')."> Tj\n0 -16 Td <".$utf16Hex('C.T.C: 5.5 LPA')."> Tj\nET";
        $encoded = gzcompress($streamRaw);
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type0 /BaseFont /Arial >>',
            '<< /Length '.strlen($encoded)." /Filter /FlateDecode >>\nstream\n".$encoded."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n{$xref}trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        $file = UploadedFile::fake()->createWithContent('Ritu.pdf', $pdf);
        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $file])
            ->assertOk()
            ->assertJsonPath('data.text_status', 'readable')
            ->assertJsonPath('data.full_name', 'Ritu Chauhan')
            ->assertJsonPath('data.mobile_number', '9811144556')
            ->assertJsonPath('data.email', 'ritu.chauhan@example.com')
            ->assertJsonPath('data.current_ctc', 550000);
    }

    public function test_parser_sums_all_companies_experience_returns_latest_company_and_clean_academics(): void
    {
        $user = $this->resumeRecruiter();

        // Chronological (oldest first), letter-spaced name, PUA icon glyphs, DD Mon YYYY dates,
        // overlapping/sequential companies, and lowercase "be"/"me"/"ca" in summary that must NOT false-match academics.
        $text = implode("\n", [
            'S A S I K A N T H   K O T I P A L L I',
            "\u{F095} +91 6281668056 | \u{F0E0} sashikotipalli@gmail.com | Hyderabad, Telangana",
            'P R O F I L E   S U M M A R Y',
            'Driven professional eager to be part of growth teams where me and my peers can scale docs.',
            'Work Experience',
            'Content Associate | Vertex Media Pvt. Ltd.',
            '01 Jan 2022 - 31 Dec 2023',
            'Technical Content Writer | Loginsoft Consulting Services Pvt Ltd',
            '01 Jan 2024 - 31 Dec 2025',
            'Education',
            'B.Tech (Computer Science) - JNTU Hyderabad (2017 - 2021)',
        ]);

        $resume = UploadedFile::fake()->createWithContent('sasi_resume.txt', $text);

        $response = $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume]);

        // Jan 2022..Dec 2023 (24m) + Jan 2024..Dec 2025 (24m) = 48 months = 4.0 years total!
        // Latest experience must be Loginsoft (2024-01..2025-12), NOT the older Vertex Media entry.
        $response->assertOk()
            ->assertJsonPath('data.full_name', 'Sasikanth Kotipalli')
            ->assertJsonPath('data.mobile_number', '6281668056')
            ->assertJsonPath('data.email', 'sashikotipalli@gmail.com')
            ->assertJsonPath('data.current_location', 'Hyderabad')
            ->assertJsonPath('data.total_experience', 4)
            ->assertJsonPath('data.latest_experience.company', 'Loginsoft Consulting Services Pvt Ltd')
            ->assertJsonPath('data.latest_experience.title', 'Technical Content Writer')
            ->assertJsonPath('data.latest_experience.from', '2024-01')
            ->assertJsonPath('data.latest_experience.until', '2025-12')
            ->assertJsonPath('data.academics.0.education', 'B.Tech (Computer Science)')
            ->assertJsonPath('data.academics.0.college', 'JNTU Hyderabad')
            ->assertJsonPath('data.academics.0.passing_year', '2021');

        $this->assertCount(1, $response->json('data.academics'));
    }

    public function test_resume_with_right_aligned_dates_fills_all_roles_and_pairs_latest_company_with_its_location(): void
    {
        $this->travelTo(now()->setDate(2025, 12, 16));
        $resume = $this->pdfResume(<<<'PDF'
        BT
        /F1 14 Tf
        1 0 0 1 45 770 Tm (APPLICATION FORM) Tj
        /F1 10 Tf
        1 0 0 1 45 750 Tm (Candidate Name: Priya Rao) Tj
        1 0 0 1 45 735 Tm (Current Location: Noida) Tj
        1 0 0 1 45 710 Tm (PROFESSIONAL EXPERIENCE) Tj
        1 0 0 1 45 690 Tm (Maple LLP, Pune) Tj
        1 0 0 1 425 690 Tm (July 2025 - Present) Tj
        1 0 0 1 45 675 Tm (Designation: Analyst) Tj
        1 0 0 1 45 655 Tm (Cedar Services - Research Associate) Tj
        1 0 0 1 425 655 Tm (January 2024 - July 2025) Tj
        1 0 0 1 45 610 Tm (Elm Technologies) Tj
        1 0 0 1 45 595 Tm (Designation: Intern) Tj
        1 0 0 1 425 595 Tm (June 2023 - July 2023) Tj
        1 0 0 1 45 565 Tm (ACADEMIC PROJECTS Drone) Tj
        1 0 0 1 45 550 Tm (Lab: Student Research) Tj
        1 0 0 1 425 550 Tm (January 2020 - December 2022) Tj
        ET
        PDF);

        $this->actingAs($this->resumeRecruiter())
            ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Priya Rao')
            ->assertJsonPath('data.current_location', 'Noida')
            ->assertJsonPath('data.current_employer', 'Maple LLP')
            ->assertJsonPath('data.current_designation', 'Analyst')
            ->assertJsonPath('data.latest_experience.from', '2025-07')
            ->assertJsonPath('data.latest_experience.location', 'Pune')
            ->assertJsonPath('data.experiences.1.company', 'Cedar Services')
            ->assertJsonPath('data.experiences.2.company', 'Elm Technologies')
            ->assertJsonPath('data.experiences.2.title', 'Intern')
            ->assertJsonCount(3, 'data.experiences')
            ->assertJsonPath('data.total_experience', 2.2);
    }

    public function test_application_form_heading_and_reference_name_leave_an_unidentified_candidate_name_blank(): void
    {
        $resume = UploadedFile::fake()->createWithContent('form.txt', <<<'TEXT'
        Employment Application Form
        Applicant Name
        Application Form
        Reference Name: Alok Jain
        Phone: 9812345678
        TEXT);

        $this->actingAs($this->resumeRecruiter())
            ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', null)
            ->assertJsonPath('data.mobile_number', '9812345678');
    }

    public function test_resume_uses_candidate_identity_and_collects_supported_optional_details(): void
    {
        Storage::fake('local');
        $resume = UploadedFile::fake()->createWithContent('application.txt', <<<'TEXT'
        Candidate Application Form
        Full Name: Ananya Shah
        Mobile: 9812345678 | Alternate Phone: 9912345678
        Personal Email: ananya.shah@example.com
        Preferred Locations: Pune, Mumbai
        Relevant Experience: 2 years 6 months
        Expected CTC: 8–10 LPA
        Portfolio: https://ananya.example.com/work
        Work Experience
        Analyst | Maple Services
        Office Location: Bengaluru
        Jan 2022 - Dec 2024
        Technical Skills: SQL, Power BI
        Soft Skills: Public Speaking
        Notice Period: 30 days
        Professional References
        Full Name: Rajat Shah
        Mobile: 9712345678
        Email: rajat.shah@example.com
        TEXT);
        $user = $this->resumeRecruiter();

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Ananya Shah')
            ->assertJsonPath('data.email', 'ananya.shah@example.com')
            ->assertJsonPath('data.mobile_number', '9812345678')
            ->assertJsonPath('data.alternate_number', '9912345678')
            ->assertJsonPath('data.current_location', null)
            ->assertJsonPath('data.preferred_location', 'Pune, Mumbai')
            ->assertJsonPath('data.latest_experience.location', 'Bengaluru')
            ->assertJsonPath('data.total_experience', 3)
            ->assertJsonPath('data.relevant_experience', 2.5)
            ->assertJsonPath('data.expected_ctc', null)
            ->assertJsonPath('data.portfolio_url', 'https://ananya.example.com/work')
            ->assertJsonPath('data.notice_period_days', 30)
            ->assertJsonPath('data.skills_csv', 'SQL, Power BI, Public Speaking');

        $this->actingAs($user)->post(route('candidates.store'), [
            'resume_file' => $resume,
            'portfolio_url' => 'https://ananya.example.com/reviewed',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $saved = Candidate::where('mobile_number', '9812345678')->firstOrFail();
        $this->assertSame('9912345678', $saved->alternate_number);
        $this->assertSame('2.5', $saved->relevant_experience);
        $this->assertSame('https://ananya.example.com/reviewed', $saved->custom_fields_data['portfolio_url']);
        $this->assertNull($saved->expected_ctc);
    }

    public function test_resume_leaves_conflicting_identity_and_reference_contacts_blank(): void
    {
        Storage::fake('local');
        $resume = UploadedFile::fake()->createWithContent('candidate.txt', <<<'TEXT'
        Full Name: Nitin Shah
        Full Name: Nitin Rao
        Mobile: 9812345678
        Mobile: 9712345678
        Relevant Experience: 18 months
        References
        Reference Name: Rajat Rao
        Phone: 9912345678
        Email: rajat.rao@example.com
        TEXT);
        $user = $this->resumeRecruiter();

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', null)
            ->assertJsonPath('data.mobile_number', null)
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.total_experience', null)
            ->assertJsonPath('data.relevant_experience', 1.5);

        $this->actingAs($user)->post(route('candidates.store'), [
            'resume_file' => $resume,
            'full_name' => 'Nitin Rao',
            'mobile_number' => '9712345678',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $saved = Candidate::where('mobile_number', '9712345678')->firstOrFail();
        $this->assertNull($saved->total_experience);
        $this->assertSame('1.5', $saved->relevant_experience);
    }

    public function test_header_word_match_cannot_override_candidate_name_or_fill_ambiguous_header(): void
    {
        $resume = UploadedFile::fake()->createWithContent('candidate.txt', <<<'TEXT'
        Account Growth
        Alina Rao
        Alina Shah
        Email: alina26@example.com
        Mobile: 9812345678
        TEXT);

        $this->actingAs($this->resumeRecruiter())
            ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', null)
            ->assertJsonPath('data.email', 'alina26@example.com');
    }

    public function test_role_heading_and_conflicting_compensation_and_notice_stay_blank(): void
    {
        $resume = UploadedFile::fake()->createWithContent('resume.txt', <<<'TEXT'
        Technical Support
        Email: agent25@example.com
        Mobile: 9823112345
        Expected CTC: 9 LPA
        Expected CTC: 11 LPA
        Current CTC: 8 LPA
        Annual Salary: INR 800,000
        Notice Period: Immediate
        Notice Period: 30 days
        Total Experience: 2 years
        Total Experience: 4 years
        TEXT);

        $this->actingAs($this->resumeRecruiter())
            ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', null)
            ->assertJsonPath('data.email', 'agent25@example.com')
            ->assertJsonPath('data.mobile_number', '9823112345')
            ->assertJsonPath('data.expected_ctc', null)
            ->assertJsonPath('data.current_ctc', 800000)
            ->assertJsonPath('data.notice_period_days', null)
            ->assertJsonPath('data.total_experience', null);
    }

    public function test_legacy_word_resume_keeps_ansi_body_when_unicode_metadata_is_present(): void
    {
        $metadata = mb_convert_encoding(str_repeat("Microsoft Office Word 97 Document\r\n", 8), 'UTF-16LE', 'UTF-8');
        $body = implode("\r\n", [
            'Candidate Name: Nisha Anand',
            'Mobile: 9817745266',
            'Email: nisha.anand@example.com',
            'Total Experience: 3 years',
            'Technical Skills: SQL, Python',
        ]);
        $resume = UploadedFile::fake()->createWithContent('resume.doc', $metadata."\x00\x01".$body);

        $this->actingAs($this->resumeRecruiter())
            ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Nisha Anand')
            ->assertJsonPath('data.mobile_number', '9817745266')
            ->assertJsonPath('data.email', 'nisha.anand@example.com')
            ->assertJsonPath('data.total_experience', 3)
            ->assertJsonPath('data.skills_csv', 'SQL, Python');
    }

    public function test_inverted_y_ctm_pdf_extracts_top_to_bottom_reading_order_accurately(): void
    {
        $user = $this->resumeRecruiter();

        // Chrome / Canva / Skia style inverted-Y CTM (1 0 0 -1 0 842 cm) where visual top is y=60 and bottom is y=400.
        $resume = $this->pdfResume(<<<'PDF'
        q
        1 0 0 -1 0 842 cm
        BT
        /F1 18 Tf
        1 0 0 -1 40 60 Tm
        (SUNAINA BAJPAI) Tj
        /F1 11 Tf
        1 0 0 -1 40 82 Tm
        (Gurgaon, Haryana | +91 6388515446 | sunainabajpai@gmail.com) Tj
        1 0 0 -1 40 130 Tm
        (Work Experience) Tj
        1 0 0 -1 40 150 Tm
        (HR Executive | Katoosh Interiors Pvt Ltd) Tj
        1 0 0 -1 40 168 Tm
        (Jun 2023 - Jun 2025) Tj
        1 0 0 -1 40 240 Tm
        (Education) Tj
        1 0 0 -1 40 260 Tm
        (MBA | Lucknow University | 2023) Tj
        ET
        Q
        PDF);

        $this->actingAs($user)->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Sunaina Bajpai')
            ->assertJsonPath('data.mobile_number', '6388515446')
            ->assertJsonPath('data.email', 'sunainabajpai@gmail.com')
            ->assertJsonPath('data.current_location', 'Gurgaon')
            ->assertJsonPath('data.latest_experience.company', 'Katoosh Interiors Pvt Ltd')
            ->assertJsonPath('data.latest_experience.title', 'HR Executive')
            ->assertJsonPath('data.latest_experience.from', '2023-06')
            ->assertJsonPath('data.latest_experience.until', '2025-06')
            ->assertJsonPath('data.academics.0.education', 'MBA')
            ->assertJsonPath('data.academics.0.college', 'Lucknow University')
            ->assertJsonPath('data.academics.0.passing_year', '2023');
    }

    public function test_candidate_store_saves_reviewed_latest_experience_and_academic_details(): void
    {
        $user = $this->resumeRecruiter();

        $this->actingAs($user)->post(route('candidates.store'), [
            'full_name' => 'Sasikanth Kotipalli',
            'mobile_number' => '6281668056',
            'email' => 'sashikotipalli@gmail.com',
            'current_location' => 'Hyderabad',
            'total_experience' => '4.0',
            'resume_autofilled' => '1',
            'experiences' => [
                [
                    'company' => 'Loginsoft',
                    'title' => 'Technical Content Writer',
                    'location' => 'Secunderabad',
                    'from' => '2025-11',
                    'until' => '2026-03',
                ],
            ],
            'academics' => [
                [
                    'education' => 'B.Tech (ECE)',
                    'college' => 'JNTU Hyderabad',
                    'passing_year' => '2021',
                ],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $candidate = Candidate::where('mobile_number', '6281668056')->firstOrFail();
        $this->assertSame('Hyderabad', $candidate->current_location);
        $this->assertEquals(4.0, (float) $candidate->total_experience);
        $this->assertSame('Loginsoft', $candidate->current_employer);
        $this->assertSame('Technical Content Writer', $candidate->current_designation);
        $this->assertSame('B.Tech (ECE) — JNTU Hyderabad', $candidate->qualifications);
        $this->assertCount(1, $candidate->custom_fields_data['experiences'] ?? []);
        $this->assertSame('Loginsoft', $candidate->custom_fields_data['experiences'][0]['company']);
        $this->assertSame('2025-11', $candidate->custom_fields_data['experiences'][0]['from']);
        $this->assertSame('Secunderabad', $candidate->custom_fields_data['experiences'][0]['location']);
        $this->assertCount(1, $candidate->custom_fields_data['academics'] ?? []);
        $this->assertSame('JNTU Hyderabad', $candidate->custom_fields_data['academics'][0]['college']);
        $this->assertSame('2021', $candidate->custom_fields_data['academics'][0]['passing_year']);
    }

    public function test_parser_handles_dual_phone_line_sme_employers_work_history_dotted_degrees_and_docx_fallback(): void
    {
        $user = $this->resumeRecruiter();

        $tmpDocx = tempnam(sys_get_temp_dir(), 'ats_docx_').'.docx';
        $zip = new \ZipArchive;
        $zip->open($tmpDocx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $documentXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">
  <w:body>
    <mc:AlternateContent>
      <mc:Choice Requires="wps">
        <w:p><w:r><w:t>Karan Mehta</w:t></w:r></w:p>
        <w:p><w:r><w:t>Mobile: +91 98765 43210 / 91234 56789 | karan.mehta@example.com</w:t></w:r></w:p>
      </mc:Choice>
      <mc:Fallback>
        <w:p><w:r><w:t>Karan Mehta</w:t></w:r></w:p>
        <w:p><w:r><w:t>Mobile: +91 98765 43210 / 91234 56789 | karan.mehta@example.com</w:t></w:r></w:p>
      </mc:Fallback>
    </mc:AlternateContent>
    <w:p><w:r><w:t>Gross Salary: 9.5 LPA | 30 Days Notice</w:t></w:r></w:p>
    <w:p><w:r><w:t>Work History</w:t></w:r></w:p>
    <w:p><w:r><w:t>Kalyani Forge</w:t></w:r></w:p>
    <w:p><w:r><w:t>Senior Production Engineer</w:t></w:r></w:p>
    <w:p><w:r><w:t>Jan 2023 - Dec 2025</w:t></w:r></w:p>
    <w:p><w:r><w:t>Zoho</w:t></w:r></w:p>
    <w:p><w:r><w:t>Operations Executive</w:t></w:r></w:p>
    <w:p><w:r><w:t>Jan 2021 - Dec 2022</w:t></w:r></w:p>
    <w:p><w:r><w:t>Personal Details</w:t></w:r></w:p>
    <w:p><w:r><w:t>Address: Plot 14, Sector 62, Noida, UP 201309</w:t></w:r></w:p>
    <w:p><w:r><w:t>Education</w:t></w:r></w:p>
    <w:p><w:r><w:t>M.B.A. (Operations) - NMIMS, 2020</w:t></w:r></w:p>
    <w:p><w:r><w:t>B.C.A. - Galgotias University, 2018</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        $resume = new UploadedFile($tmpDocx, 'karan_resume.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);

        try {
            $this->actingAs($user)
                ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
                ->assertOk()
                ->assertJsonPath('data.full_name', 'Karan Mehta')
                ->assertJsonPath('data.mobile_number', '9876543210')
                ->assertJsonPath('data.alternate_number', '9123456789')
                ->assertJsonPath('data.email', 'karan.mehta@example.com')
                ->assertJsonPath('data.current_location', 'Noida')
                ->assertJsonPath('data.current_ctc', 950000)
                ->assertJsonPath('data.notice_period_days', 30)
                ->assertJsonPath('data.total_experience', 5)
                ->assertJsonPath('data.latest_experience.company', 'Kalyani Forge')
                ->assertJsonPath('data.latest_experience.title', 'Senior Production Engineer')
                ->assertJsonPath('data.experiences.1.company', 'Zoho')
                ->assertJsonPath('data.academics.0.education', 'M.B.A (Operations)')
                ->assertJsonPath('data.academics.0.college', 'NMIMS')
                ->assertJsonPath('data.academics.0.passing_year', '2020')
                ->assertJsonPath('data.academics.1.education', 'B.C.A')
                ->assertJsonPath('data.academics.1.college', 'Galgotias University');
        } finally {
            @unlink($tmpDocx);
        }
    }

    public function test_parser_handles_adjacent_unknown_startup_company_and_parenthesized_days_notice(): void
    {
        $user = $this->resumeRecruiter();
        $resume = UploadedFile::fake()->createWithContent('startup_resume.txt', <<<'TEXT'
        Riya Kapoor
        Phone: 9811122334 | riya.kapoor@example.com
        Location: Delhi NCR
        Notice Period (Days): 45
        Job History
        PixelCraft
        Senior Product Designer
        Feb 2022 - Jan 2025
        TEXT);

        $this->actingAs($user)
            ->postJson(route('candidates.parse-resume'), ['resume_file' => $resume])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Riya Kapoor')
            ->assertJsonPath('data.current_location', 'Delhi / NCR')
            ->assertJsonPath('data.notice_period_days', 45)
            ->assertJsonPath('data.latest_experience.company', 'PixelCraft')
            ->assertJsonPath('data.latest_experience.title', 'Senior Product Designer')
            ->assertJsonPath('data.total_experience', 3);
    }

    private function resumeRecruiter(): User
    {
        (new DatabaseSeeder)->seedCoreFoundation();

        return User::where('email', 'admin@orbitouch-hr.com')->firstOrFail();
    }

    private function pdfResume(string $pageContent): UploadedFile
    {
        $cmap = <<<'PDF'
        /CIDInit /ProcSet findresource begin
        12 dict begin begincmap
        /CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def
        /CMapName /ResumeMap def /CMapType 2 def
        1 begincodespacerange <20> <7E> endcodespacerange
        1 beginbfrange <20> <7E> <0020> endbfrange
        1 beginbfchar <21> <00C9> endbfchar
        endcmap CMapName currentdict /CMap defineresource pop end end
        PDF;
        $stream = gzcompress($pageContent);
        $image = "\x20\x40\x60";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> /XObject << /Im0 7 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 6 0 R >>',
            '<< /Length '.strlen($stream)." /Filter /FlateDecode >>\nstream\n".$stream."\nendstream",
            '<< /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream",
            '<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Length 3 >>'."\nstream\n".$image."\nendstream",
            '<< /Title (Random Applicant) /Author (designer@example.com) >>',
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n{$xref}trailer\n<< /Size {$size} /Root 1 0 R /Info 8 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return UploadedFile::fake()->createWithContent('Different Person.pdf', $pdf);
    }
}
