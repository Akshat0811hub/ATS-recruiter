<?php

namespace App\Http\Controllers;

use App\Models\CandidateDocument;
use App\Models\Client;
use App\Models\ClientSubmission;
use App\Models\JobRequirement;
use App\Models\JoiningRecord;
use App\Models\Offer;
use App\Models\ResumeVersion;
use App\Models\StorageRecord;
use App\Services\AuditService;
use App\Services\RecruitmentAccess;
use App\Services\ResumeParserService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class DocumentController extends Controller
{
    public function preview(StorageRecord $storageRecord)
    {
        $this->authorizeRecord($storageRecord);

        $disk = Storage::disk($storageRecord->disk);
        $ext = strtolower(pathinfo((string) $storageRecord->original_name, PATHINFO_EXTENSION));
        $mime = $storageRecord->mime_type ?: 'application/octet-stream';

        AuditService::log('document.previewed', $storageRecord, $storageRecord->id, null, [
            'original_name' => $storageRecord->original_name,
            'category' => $storageRecord->category,
        ]);

        // Browsers natively render PDF, images, and plain text inline without downloading
        if (in_array($ext, ['pdf', 'txt', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            $content = $disk->get($storageRecord->file_path);

            return response($content, 200, [
                'Content-Type' => $ext === 'pdf' ? 'application/pdf' : ($ext === 'txt' ? 'text/plain; charset=UTF-8' : $mime),
                'Content-Disposition' => 'inline; filename="'.addslashes((string) $storageRecord->original_name).'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        // For DOCX / DOC / RTF, extract clean readable text and render as a clean inline HTML document
        $text = '';
        try {
            $tmpPath = tempnam(sys_get_temp_dir(), 'ats_prev_');
            if ($tmpPath !== false) {
                file_put_contents($tmpPath, $disk->get($storageRecord->file_path));
                $text = app(ResumeParserService::class)->extractTextFromPath($tmpPath, $ext);
                @unlink($tmpPath);
            }
        } catch (\Throwable) {
            $text = '';
        }

        $safeName = e((string) $storageRecord->original_name);
        $safeBody = $text !== ''
            ? nl2br(e($text))
            : 'Preview text could not be extracted from this legacy document format. Please use the Download button above to view it.';

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$safeName.'</title>'
            .'<style>body{font-family:system-ui,-apple-system,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:24px;line-height:1.6;font-size:14px;}'
            .'.sheet{max-width:820px;margin:0 auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:28px 32px;box-shadow:0 1px 3px rgba(0,0,0,.05);}</style>'
            .'</head><body><div class="sheet">'.$safeBody.'</div></body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function download(StorageRecord $storageRecord)
    {
        $this->authorizeRecord($storageRecord);

        AuditService::log('document.downloaded', $storageRecord, $storageRecord->id, null, [
            'original_name' => $storageRecord->original_name,
            'category' => $storageRecord->category,
        ]);

        return Storage::disk($storageRecord->disk)->download(
            $storageRecord->file_path,
            $storageRecord->original_name,
            [
                'Content-Type' => $storageRecord->mime_type,
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    private function authorizeRecord(StorageRecord $storageRecord): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(401);
        }

        // Strict Client Organisation Isolation for document downloads
        if ($user->isClient()) {
            $clientId = (int) $user->client_id;
            $authorized = false;

            if ($storageRecord->category === 'resume') {
                // Client can only download the exact resume version explicitly submitted to their organisation
                $resumeIds = ResumeVersion::where('storage_record_id', $storageRecord->id)->pluck('id');

                $authorized = $resumeIds->isNotEmpty() && ClientSubmission::where('client_id', $clientId)
                    ->whereIn('resume_version_id', $resumeIds)
                    ->exists();
            } elseif ($storageRecord->category === 'jd') {
                $authorized = JobRequirement::where('client_id', $clientId)
                    ->where('jd_storage_id', $storageRecord->id)
                    ->exists();
            } elseif ($storageRecord->category === 'offer_letter') {
                $authorized = Offer::where('client_id', $clientId)
                    ->where('offer_letter_storage_id', $storageRecord->id)
                    ->exists();
            } elseif ($storageRecord->category === 'joining_doc') {
                $authorized = JoiningRecord::where('client_id', $clientId)
                    ->where('joining_document_storage_id', $storageRecord->id)
                    ->exists();
            } elseif ($storageRecord->category === 'agreement') {
                $authorized = Client::where('id', $clientId)
                    ->where('agreement_storage_id', $storageRecord->id)
                    ->exists();
            } elseif ($storageRecord->category === 'other') {
                $docCandidateIds = CandidateDocument::where('storage_record_id', $storageRecord->id)
                    ->where('is_client_visible', true)
                    ->pluck('candidate_id');

                $authorized = $docCandidateIds->isNotEmpty() && ClientSubmission::where('client_id', $clientId)
                    ->whereIn('candidate_id', $docCandidateIds)
                    ->exists();
            }

            if (! $authorized) {
                AuditService::log('document.unauthorised_access_blocked', $storageRecord, $storageRecord->id);
                abort(403, 'Access denied: You are not authorised to access this confidential document.');
            }
        } else {
            if ($storageRecord->category === 'agreement' && ! $user->hasRole(['super_admin', 'manager'])) {
                abort(403, 'Confidential client agreements are restricted to Super Admin and Account Managers.');
            }

            if (! $user->isSuperAdmin()) {
                $allowed = match ($storageRecord->category) {
                    'resume' => ResumeVersion::where('storage_record_id', $storageRecord->id)
                        ->whereHas('candidate', fn ($query) => RecruitmentAccess::scope($query))
                        ->exists(),
                    'jd' => RecruitmentAccess::query(JobRequirement::class)
                        ->where('jd_storage_id', $storageRecord->id)
                        ->exists(),
                    'offer_letter' => RecruitmentAccess::query(Offer::class)
                        ->where('offer_letter_storage_id', $storageRecord->id)
                        ->exists(),
                    'joining_doc' => RecruitmentAccess::query(JoiningRecord::class)
                        ->where('joining_document_storage_id', $storageRecord->id)
                        ->exists(),
                    'agreement' => RecruitmentAccess::query(Client::class)
                        ->where('agreement_storage_id', $storageRecord->id)
                        ->exists(),
                    'other' => CandidateDocument::where('storage_record_id', $storageRecord->id)
                        ->whereHas('candidate', fn ($query) => RecruitmentAccess::scope($query))
                        ->exists(),
                    default => false,
                };
                abort_unless($allowed, 403, 'This document is outside your assigned workspace.');
            }
        }

        if (! Storage::disk($storageRecord->disk)->exists($storageRecord->file_path)) {
            abort(404, 'The requested file is no longer available in the private storage vault.');
        }
    }
}
