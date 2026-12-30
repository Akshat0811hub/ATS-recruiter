@extends('layouts.app')
@section('title', 'Applicant Tracker - ' . $job->title . ' @ ' . ($job->client?->company_name ?? '') . ' (' . $job->job_code . ')')
@section('hide_page_header', true)

@section('content')
@php
    $effUser = $effectiveUser ?? auth()->user();
    $canMoveStage = $effUser->canMovePipelineStages();
    $canTransferCandidate = $effUser->hasRole(['super_admin', 'team_leader']);
    $round1Def = $job->interviewRoundDefinitions->firstWhere('round_number', 1) ?? $job->interviewRoundDefinitions->get(0);
    $round2Def = $job->interviewRoundDefinitions->firstWhere('round_number', 2) ?? $job->interviewRoundDefinitions->get(1);
    $round1Label = $round1Def?->round_name ?: 'Round - 1 (Interview)';
    $round2Label = $round2Def?->round_name ?: 'Round - 2 (Interview)';
    $stageColumns = [
        ['key' => 'leads', 'label' => 'Candidate Leads', 'stages' => ['sourced', 'called', 'contacted', 'interested'], 'drop_stage' => 'sourced', 'next' => 'screened', 'prev' => null, 'prev_label' => null],
        ['key' => 'internal', 'label' => 'Internal Screening', 'stages' => ['screened'], 'drop_stage' => 'screened', 'next' => 'submitted', 'prev' => 'sourced', 'prev_label' => 'Candidate Leads'],
        ['key' => 'screening', 'label' => 'Screening (Client)', 'stages' => ['submitted', 'client_shortlisted'], 'drop_stage' => 'submitted', 'next' => 'interview_scheduled', 'prev' => 'screened', 'prev_label' => 'Internal Screening'],
        ['key' => 'round_1', 'label' => $round1Label, 'stages' => ['interview_scheduled'], 'drop_stage' => 'interview_scheduled', 'next' => 'interview_in_progress', 'prev' => 'submitted', 'prev_label' => 'Screening (Client)'],
        ['key' => 'round_2', 'label' => $round2Label, 'stages' => ['interview_in_progress', 'selected', 'offer_released', 'offer_accepted', 'joining_pending'], 'drop_stage' => 'interview_in_progress', 'next' => 'joined', 'prev' => 'interview_scheduled', 'prev_label' => $round1Label],
        ['key' => 'joined', 'label' => 'Joined', 'stages' => ['joined', 'resigned'], 'drop_stage' => 'joined', 'next' => 'joined', 'prev' => 'interview_in_progress', 'prev_label' => $round2Label],
        ['key' => 'job-status', 'label' => 'Job Status', 'stages' => [], 'drop_stage' => '', 'next' => '', 'prev' => null, 'prev_label' => null],
    ];
    $inactiveStages = array_merge(array_keys(\App\Models\CandidateApplication::ALTERNATIVE_STATES), [
        'internal_rejected', 'client_rejected', 'interview_failed', 'offer_declined', 'candidate_dropped',
    ]);
    $scheduleClient = $job->client?->company_name ?? 'our client';
    $scheduleEmailBody = "Dear {{candidate_name}},\n\nYour interview for {$job->title} at {$scheduleClient} has been scheduled.\n\nInterview Details:\nDate & Time: {{schedule_datetime}}\n\nBest Regards,\nTeam orbitouch outsourcing private limited";

    $buildCandidateEditPayload = function ($cand) {
        if (! $cand) {
            return null;
        }
        $custom = is_array($cand->custom_fields_data) ? $cand->custom_fields_data : [];
        $curLacs = $cand->current_ctc ? round(((float) $cand->current_ctc) / 100000, 2) : '';
        $expLacs = $cand->expected_ctc ? round(((float) $cand->expected_ctc) / 100000, 2) : '';
        $hike = $custom['hike_percent'] ?? (($curLacs > 0 && $expLacs > 0) ? round((($expLacs - $curLacs) / $curLacs) * 100) : '');
        $normalizeMonth = function ($raw) {
            $raw = trim((string) $raw);
            if ($raw === '' || preg_match('/^\d{4}-\d{2}$/', $raw)) {
                return $raw;
            }
            if (preg_match('/^(0?[1-9]|1[0-2])[\/\-](\d{4})$/', $raw, $m)) {
                return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
            }
            if (preg_match('/^(\d{4})$/', $raw, $m)) {
                return $m[1].'-01';
            }

            return '';
        };
        $experiences = ! empty($custom['experiences'])
            ? array_map(fn ($e) => [
                'company' => $e['company'] ?? '',
                'title' => $e['title'] ?? '',
                'location' => $e['location'] ?? '',
                'from' => $normalizeMonth($e['from'] ?? ''),
                'until' => $normalizeMonth($e['until'] ?? ''),
            ], $custom['experiences'])
            : [
                ['company' => $cand->current_employer ?? '', 'title' => $cand->current_designation ?? '', 'location' => $cand->current_location ?? '', 'from' => '', 'until' => ''],
            ];
        $academics = ! empty($custom['academics']) ? $custom['academics'] : [
            ['education' => $cand->qualifications ?? '', 'college' => '', 'passing_year' => ''],
        ];

        return [
            'id' => $cand->id,
            'full_name' => $cand->full_name,
            'mobile_number' => $cand->mobile_number,
            'alternate_number' => $cand->alternate_number ?? '',
            'email' => $cand->email ?? '',
            'current_location' => $cand->current_location ?? '',
            'preferred_location' => $cand->preferred_location ?? '',
            'total_experience' => $cand->total_experience ?? '',
            'relevant_experience' => $cand->relevant_experience ?? '',
            'notice_period_days' => $cand->notice_period_days ?? '',
            'currency' => $cand->currency ?: 'INR',
            'pay_duration' => $custom['pay_duration'] ?? 'Yearly',
            'current_ctc_lakhs' => $curLacs,
            'expected_ctc_lakhs' => $expLacs,
            'hike_percent' => $hike,
            'skills_csv' => $cand->skills?->pluck('skill_name')->implode(', ') ?? '',
            'may_also_know' => $custom['may_also_know'] ?? '',
            'labels' => $custom['labels'] ?? '',
            'experiences' => $experiences,
            'academics' => $academics,
            'offer_in_hand' => $custom['offer_in_hand'] ?? '',
            'naukri_url' => $custom['naukri_url'] ?? '',
            'linkedin_url' => $custom['linkedin_url'] ?? '',
            'portfolio_url' => $custom['portfolio_url'] ?? '',
            'source' => $cand->source ?: 'By Recruiter',
            'last_working_date' => $cand->last_working_date?->format('Y-m-d') ?? '',
            'gender' => $custom['gender'] ?? '',
            'age' => $custom['age'] ?? '',
            'resume_url' => $cand->primaryResume ? route('documents.download', $cand->primaryResume->storage_record_id) : null,
            'resume_filename' => $cand->primaryResume?->original_filename,
            'new_resume_name' => '',
        ];
    };

    $allTrackedApplications = $job->applications->concat($rejectedHistoryApps ?? collect());
    $sharedStagesSet = [
        'submitted', 'client_shortlisted', 'interview_scheduled', 'interview_in_progress',
        'selected', 'offer_released', 'offer_accepted', 'joining_pending', 'joined', 'client_rejected',
    ];
    $jobSubmissionMap = $job->submissions->sortByDesc('submitted_at')->keyBy('candidate_application_id');

    $appCards = $allTrackedApplications->map(function ($app) use ($buildCandidateEditPayload, $stageColumns, $inactiveStages, $job, $sharedStagesSet, $jobSubmissionMap) {
        $cand = $app->candidate;
        $isTrashed = method_exists($app, 'trashed') && $app->trashed();
        $isRejected = $isTrashed || in_array($app->pipeline_stage, ['rejected', 'internal_rejected', 'client_rejected'], true);
        $subRecord = $jobSubmissionMap->get($app->id);
        $isShared = $subRecord !== null || in_array($app->pipeline_stage, $sharedStagesSet, true);
        $sharedAtLabel = $subRecord?->submitted_at
            ? \Illuminate\Support\Carbon::parse($subRecord->submitted_at)->timezone('Asia/Kolkata')->format('j M')
            : ($isShared && $app->stage_updated_at ? \Illuminate\Support\Carbon::parse($app->stage_updated_at)->timezone('Asia/Kolkata')->format('j M') : '');
        $col = collect($stageColumns)->first(fn ($c) => in_array($app->pipeline_stage, $c['stages'], true));
        $pipelineColumn = $col['key'] ?? 'leads';
        $joining = $app->joiningRecord;
        $isResigned = $app->pipeline_stage === 'resigned'
            || in_array($joining?->status, ['left_after_joining', 'replacement_required'], true);
        $joiningCompleted = $app->pipeline_stage === 'joined'
            && $joining !== null
            && $joining->actual_joining_date !== null
            && $joining->final_salary !== null
            && in_array($joining->status, ['joined', 'placement_completed'], true);

        $feedbackHistory = $app->statusHistory->map(function ($sh) use ($app) {
            $label = \App\Models\CandidateApplication::allStages()[$sh->to_status]
                ?? ucfirst(str_replace('_', ' ', (string) $sh->to_status));

            return [
                'title' => $label,
                'timestamp' => $sh->created_at?->timezone('Asia/Kolkata')->format('j M Y, g:i A') ?? '',
                'by' => $sh->changer?->name ?? ($app->recruiter?->name ?? 'System'),
                'note' => $sh->reason ?? '',
            ];
        })->values()->all();

        $feedbackHistory[] = [
            'title' => 'Added to this job',
            'timestamp' => $app->created_at?->timezone('Asia/Kolkata')->format('j M Y, g:i A') ?? '',
            'by' => $app->recruiter?->name ?? $cand?->assignedRecruiter?->name ?? 'System',
            'note' => 'Candidate added to ' . $job->title,
        ];

        $jobStatus = array_replace([
            'in_column' => false,
            'offered_salary' => $app->offer?->offered_salary,
            'currency' => $app->offer?->currency ?? $app->currency ?? 'INR',
            'offered_designation' => $app->offer?->offered_designation ?? $job->title,
            'offer_status' => $app->offer?->status,
            'joining_date' => $app->offer?->expected_joining_date?->toDateString(),
            'notes' => $app->offer?->negotiation_notes,
        ], $app->job_status_details ?? []);

        $isActiveCard = ! $isTrashed && ! in_array($app->pipeline_stage, $inactiveStages, true);
        $prevStage = $col['prev'] ?? null;
        $prevLabel = $col['prev_label'] ?? null;

        if (! $isActiveCard) {
            $lastActiveFrom = $app->statusHistory
                ->first(fn ($sh) => $sh->from_status && ! in_array($sh->from_status, $inactiveStages, true));
            $restoreStage = $lastActiveFrom?->from_status ?: 'sourced';
            $restoreCol = collect($stageColumns)->first(fn ($c) => in_array($restoreStage, $c['stages'], true));
            $prevStage = $restoreStage;
            $prevLabel = $restoreCol['label'] ?? (\App\Models\CandidateApplication::allStages()[$restoreStage] ?? 'Candidate Leads');
            if ($isRejected && $restoreCol) {
                $pipelineColumn = $restoreCol['key'];
            }
        }

        $activityTime = $app->deleted_at ?? $app->stage_updated_at ?? $app->updated_at ?? $app->created_at;

        return [
            'app_id' => $app->id,
            'lock_version' => (int) ($app->lock_version ?? 1),
            'stage' => $app->pipeline_stage,
            'stage_label' => $app->stageLabel(),
            'next_stage' => $col['next'] ?? 'screened',
            'prev_stage' => $prevStage,
            'prev_label' => $prevLabel,
            'column' => (! $isRejected && $jobStatus['in_column']) ? 'job-status' : $pipelineColumn,
            'pipeline_column' => $pipelineColumn,
            'is_active' => $isActiveCard,
            'is_rejected' => $isRejected,
            'is_trashed' => $isTrashed,
            'is_shared' => $isShared,
            'shared_at_label' => $sharedAtLabel,
            'rejected_label' => $isRejected ? ($activityTime?->timezone('Asia/Kolkata')->format('jS M') ?? '') : '',
            'rejected_full' => $isRejected ? ($activityTime?->timezone('Asia/Kolkata')->format('j M Y, g:i A') ?? '') : '',
            'rejection_reason' => $app->rejection_reason ?? '',
            'restore_url' => route('applications.restore', $app),
            'created_timestamp' => $app->created_at?->getTimestampMs() ?? 0,
            'activity_timestamp' => $activityTime?->getTimestampMs() ?? 0,
            'job_status' => $jobStatus,
            'job_status_url' => route('applications.job-status.update', $app),
            'joining_completed' => $joiningCompleted,
            'is_resigned' => $isResigned,
            'joining' => [
                'final_salary' => $joining?->final_salary !== null ? (float) $joining->final_salary : '',
                'final_salary_formatted' => $joining?->final_salary !== null ? '₹' . number_format((float) $joining->final_salary, 0) : '',
                'currency' => $joining?->currency ?? $app->currency ?? 'INR',
                'joining_datetime' => $joining?->actual_joining_at?->format('Y-m-d\TH:i')
                    ?? ($joining?->actual_joining_date ? $joining->actual_joining_date->format('Y-m-d') . 'T10:00' : ''),
                'joining_display' => $joining?->actual_joining_at?->format('j M Y, g:i A')
                    ?? ($joining?->actual_joining_date?->format('j M Y') ?? ''),
                'joining_short' => $joining?->actual_joining_at?->format('jS M, g:i A')
                    ?? ($joining?->actual_joining_date?->format('jS M') ?? ''),
                'resigned_at' => $joining?->resigned_at?->format('Y-m-d') ?? '',
                'resigned_display' => $joining?->resigned_at?->format('j M Y') ?? '',
                'resignation_reason' => $joining?->resignation_reason ?? '',
                'resignation_feedback' => $joining?->resignation_feedback ?? '',
                'remarks' => $joining?->remarks ?? '',
            ],
            'feedback_history' => $feedbackHistory,
            'recruiter_id' => (int) ($app->recruiter_id ?? 0),
            'recruiter_name' => $app->recruiter?->name ?? $cand?->assignedRecruiter?->name ?? 'Unassigned',
            'created_label' => $app->created_at?->format('jS M') ?? '',
            'created_full' => $app->created_at?->format('j M Y, g:i A') ?? '',
            'candidate_id' => $cand?->id,
            'candidate_code' => $cand?->candidate_code ?? '',
            'full_name' => $cand?->full_name ?? 'Candidate',
            'phone' => $cand?->mobile_number ?? '',
            'email' => $cand?->email ?? '',
            'source' => $cand?->source ?: 'By Recruiter',
            'location' => $cand?->current_location ?: '—',
            'designation' => $cand?->current_designation ?: '—',
            'employer' => $cand?->current_employer ?: '—',
            'experience' => $cand?->total_experience !== null ? $cand->total_experience . ' Yrs' : '—',
            'current_ctc' => $cand?->current_ctc ? '₹' . number_format(((float) $cand->current_ctc) / 100000, 2) . ' L' : '—',
            'expected_ctc' => $cand?->expected_ctc ? '₹' . number_format(((float) $cand->expected_ctc) / 100000, 2) . ' L' : '—',
            'notice' => $cand?->notice_period_days !== null ? $cand->notice_period_days . ' Days' : '—',
            'resume_url' => $cand?->primaryResume
                ? route('documents.download', $cand->primaryResume->storage_record_id)
                : (is_array($cand?->custom_fields_data) ? ($cand->custom_fields_data['external_resume_url'] ?? null) : null),
            'resume_preview_url' => $cand?->primaryResume
                ? route('documents.preview', $cand->primaryResume->storage_record_id)
                : (is_array($cand?->custom_fields_data) ? ($cand->custom_fields_data['external_resume_url'] ?? null) : null),
            'resume_is_external' => ! $cand?->primaryResume && ! empty($cand?->custom_fields_data['external_resume_url']),
            'resume_filename' => $cand?->primaryResume?->original_filename ?? (! empty($cand?->custom_fields_data['external_resume_url']) ? 'External Resume Link' : null),
            'profile_url' => $cand ? route('candidates.show', $cand) : '#',
            'edit_payload' => $buildCandidateEditPayload($cand),
        ];
    })->values();
@endphp

<div x-data="{
    apps: @js($appCards),
    selectedApp: null,
    jobStatusBusy: false,
    showAddDrawer: @js((bool) old('quick_attach_existing') && (int) old('job_requirement_id') === $job->id && ($errors->any() || session()->has('duplicate_warning'))),
    showJobSpec: @js((bool) session('open_job_info', request()->boolean('open_job_info'))),
    showDroppedPanel: false,
    onlyActive: true,
    filterRecruiter: '',
    shareFilter: '',
    dateFilter: @js(in_array(request()->query('date_filter'), ['7d', '14d', '1m', '12m'], true) ? request()->query('date_filter') : ''),
    editCandidate: null,
    resumeModal: null,
    deleteCandidateTarget: null,
    scheduleModal: null,
    transferModal: null,
    followUpModal: null,
    joiningFormAppId: null,
    resignFormAppId: null,
    jobStatusFormAppId: null,
    editingJoining: false,
    joiningForm: {
        final_salary: '',
        joining_datetime: '',
        remarks: '',
    },
    resignForm: {
        feedback: '',
        resigned_at: '',
        reason: '',
    },
    scheduleTimeSlots: [
        { val: '10:00', label: '10:00 AM' },
        { val: '10:30', label: '10:30 AM' },
        { val: '11:00', label: '11:00 AM' },
        { val: '11:30', label: '11:30 AM' },
        { val: '12:00', label: '12:00 PM' },
        { val: '12:30', label: '12:30 PM' },
        { val: '14:00', label: '02:00 PM' },
        { val: '14:30', label: '02:30 PM' },
        { val: '15:00', label: '03:00 PM' },
        { val: '15:30', label: '03:30 PM' },
        { val: '16:00', label: '04:00 PM' },
        { val: '16:30', label: '04:30 PM' },
        { val: '17:00', label: '05:00 PM' },
        { val: '17:30', label: '05:30 PM' },
        { val: '18:00', label: '06:00 PM' },
    ],

    openTransferModal(app) {
        if (!app) return;
        this.transferModal = {
            app_id: app.app_id,
            full_name: app.full_name,
            stage_label: app.stage_label,
            recruiter_id: app.recruiter_id,
            recruiter_name: app.recruiter_name,
            target_user_id: '',
            reason: '',
        };
    },

    openFollowUpModal(app) {
        if (!app) return;
        this.followUpModal = {
            app_id: app.app_id,
            candidate_id: app.candidate_id,
            full_name: app.full_name,
            title: 'Follow-up with ' + app.full_name,
            task_type: 'call_candidate',
            priority: 'high',
            due_date: @js(now('Asia/Kolkata')->toDateString()),
            due_time: @js(now('Asia/Kolkata')->addMinutes(30)->format('H:i')),
            first_preset: '15',
            custom_minutes: '15',
            second_preset: '5',
            description: '',
        };
    },

    openScheduleModal(app) {
        if (!app) return;
        this.scheduleModal = {
            app_id: app.app_id,
            full_name: app.full_name,
            email: app.email || '',
            comment: '',
            interview_date: '',
            interview_time: '',
            mode: 'video',
            meeting_link: '',
            notify_candidate: true,
            cc_emails: '',
            email_subject: 'Interview Invitation - @{{schedule_datetime}}',
            email_body: @js($scheduleEmailBody),
        };
    },

    formattedSchedulePreview() {
        if (!this.scheduleModal || !this.scheduleModal.interview_date) return '';
        const dt = new Date(this.scheduleModal.interview_date + 'T' + (this.scheduleModal.interview_time || '10:00'));
        if (isNaN(dt.getTime())) return this.scheduleModal.interview_date;
        const dateStr = dt.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
        if (!this.scheduleModal.interview_time) return dateStr + ' (Select time slot below)';
        const timeStr = dt.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true }).toUpperCase();
        return dateStr + ', ' + timeStr + ' IST';
    },

    // Stage controls & toast / copy state (card drag-and-drop disabled for easy text copying)
    canMoveStage: @js($canMoveStage),
    copiedKey: '',
    toastMessage: '',
    toastType: 'success',

    init() {
        // Keep the right-side candidate pop-up closed until the user explicitly clicks a candidate card.
        // Only re-open if a Job Status form submission returned with validation errors.
        const validationFailedAppId = @js($errors->any() ? (int) old('job_status_application_id', 0) : 0);
        if (validationFailedAppId > 0) {
            const match = this.apps.find(a => Number(a.app_id) === Number(validationFailedAppId));
            if (match) {
                this.openJobStatusForm(match);
            }
        }
    },

    selectCard(card) {
        this.selectedApp = card;
        this.editingJoining = false;
        this.joiningFormAppId = null;
        this.resignFormAppId = null;
        this.jobStatusFormAppId = null;

        if (!card) return;

        this.resignForm = {
            feedback: card.is_resigned ? (card.joining?.resignation_feedback || '') : '',
            resigned_at: card.is_resigned ? (card.joining?.resigned_at || '') : '',
            reason: card.is_resigned ? (card.joining?.resignation_reason || '') : '',
        };
    },

    openJoiningForm(card) {
        if (!card) return;
        this.selectedApp = card;
        this.joiningFormAppId = card.app_id;
        this.resignFormAppId = null;
        this.jobStatusFormAppId = null;
        this.editingJoining = true;
        this.joiningForm = {
            final_salary: card.joining?.final_salary !== undefined && card.joining?.final_salary !== '' ? card.joining.final_salary : '',
            joining_datetime: card.joining?.joining_datetime || '',
            remarks: '',
        };
    },

    openResignForm(card) {
        if (!card) return;
        this.selectedApp = card;
        this.resignFormAppId = card.app_id;
        this.joiningFormAppId = null;
        this.jobStatusFormAppId = null;
        this.editingJoining = false;
        this.resignForm = {
            feedback: '',
            resigned_at: '',
            reason: '',
        };
    },

    openJobStatusForm(card) {
        if (!card) return;
        this.selectedApp = card;
        this.jobStatusFormAppId = card.app_id;
        this.joiningFormAppId = null;
        this.resignFormAppId = null;
        this.editingJoining = false;
    },

    closeJoiningForm() {
        this.joiningFormAppId = null;
        this.editingJoining = false;
    },

    closeResignForm() {
        this.resignFormAppId = null;
    },

    closeJobStatusForm() {
        this.jobStatusFormAppId = null;
    },

    dateFilterCutoffMs() {
        const dayMs = 24 * 60 * 60 * 1000;
        const daysMap = { '7d': 7, '14d': 14, '1m': 30, '12m': 365 };
        const days = daysMap[this.dateFilter] || null;
        return days ? (Date.now() - (days * dayMs)) : null;
    },

    matchesDateFilter(card) {
        const cutoff = this.dateFilterCutoffMs();
        if (cutoff === null) {
            return !card.is_trashed;
        }
        const ts = Math.max(Number(card.created_timestamp || 0), Number(card.activity_timestamp || 0));
        return ts >= cutoff;
    },

    filteredByCol(colKey) {
        const usingDateFilter = this.dateFilter !== '';
        return this.apps.filter(a => {
            if (a.column !== colKey) return false;
            if (this.filterRecruiter && String(a.recruiter_id) !== String(this.filterRecruiter)) return false;
            if (this.shareFilter === 'shared' && !a.is_shared) return false;
            if (this.shareFilter === 'not_shared' && (a.is_shared || a.is_rejected)) return false;
            if (!this.matchesDateFilter(a)) return false;
            if (!usingDateFilter && this.onlyActive && !a.is_active && colKey !== 'job-status') return false;
            return true;
        });
    },

    shareStats() {
        const usingDateFilter = this.dateFilter !== '';
        const visible = this.apps.filter(a => {
            if (this.filterRecruiter && String(a.recruiter_id) !== String(this.filterRecruiter)) return false;
            if (!this.matchesDateFilter(a)) return false;
            if (!usingDateFilter && this.onlyActive && !a.is_active && a.column !== 'job-status') return false;
            return true;
        });
        const shared = visible.filter(a => a.is_shared).length;
        const notShared = visible.filter(a => !a.is_shared && !a.is_rejected).length;
        return { total: visible.length, shared, notShared };
    },

    dateFilterStats() {
        const matching = this.apps.filter(a => {
            if (this.filterRecruiter && String(a.recruiter_id) !== String(this.filterRecruiter)) return false;
            return this.matchesDateFilter(a);
        });
        const rejected = matching.filter(a => a.is_rejected).length;
        return {
            total: matching.length,
            active: matching.length - rejected,
            rejected: rejected,
        };
    },

    inactiveCards() {
        return this.apps.filter(a => {
            if (a.is_trashed || a.is_active || a.column === 'job-status') return false;
            if (this.filterRecruiter && String(a.recruiter_id) !== String(this.filterRecruiter)) return false;
            return true;
        });
    },

    showToast(msg, type = 'success') {
        this.toastMessage = msg;
        this.toastType = type;
        clearTimeout(this._toastTimer);
        this._toastTimer = setTimeout(() => { this.toastMessage = ''; }, 3200);
    },

    handleCardClick(card) {
        if (window.getSelection && window.getSelection().toString().trim().length > 0) {
            return;
        }
        this.selectCard(card);
    },

    async copyCardText(value, label, key) {
        const text = String(value || '').trim();
        if (!text) return;

        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
            } else {
                const area = document.createElement('textarea');
                area.value = text;
                area.setAttribute('readonly', '');
                area.style.position = 'fixed';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.select();
                document.execCommand('copy');
                document.body.removeChild(area);
            }
            this.copiedKey = key;
            clearTimeout(this._copyTimer);
            this._copyTimer = setTimeout(() => {
                if (this.copiedKey === key) this.copiedKey = '';
            }, 1600);
            this.showToast(label + ' copied: ' + text, 'success');
        } catch (err) {
            this.showToast('Could not copy ' + label.toLowerCase(), 'error');
        }
    },

    async moveJobStatus(card, inColumn) {
        if (!this.canMoveStage || this.jobStatusBusy) return;
        this.jobStatusBusy = true;

        try {
            const response = await fetch(card.job_status_url, {
                method: 'PATCH',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                },
                body: JSON.stringify({ in_column: inColumn, lock_version: card.lock_version }),
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Could not update job status.');

            card.job_status.in_column = inColumn;
            card.column = inColumn ? 'job-status' : card.pipeline_column;
            card.lock_version = data.lock_version;
            this.selectedApp = null;
            this.jobStatusFormAppId = null;
            this.showToast(inColumn ? 'Moved to Job Status' : 'Returned to pipeline');
        } catch (error) {
            this.showToast(error.message || 'Could not update job status.', 'error');
        } finally {
            this.jobStatusBusy = false;
        }
    },

}" class="space-y-4">

    {{-- Top IntelloHire Applicant Tracker Header Bar --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-2xs">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <a href="{{ route('jobs.index') }}" class="font-semibold text-violet-700 hover:underline">← Manage Job Openings</a>
                <span class="text-slate-300">|</span>
                <h1 class="truncate text-sm font-bold text-slate-900 sm:text-base">
                    Applicant Tracker - {{ $job->title }} @ {{ $job->client?->company_name }} ({{ $job->job_code }})
                </h1>
            </div>
            <div class="mt-1 flex flex-wrap items-center gap-3 text-[11px] text-slate-500">
                <button type="button" @click="onlyActive = !onlyActive" class="font-semibold text-sky-600 hover:underline" x-text="onlyActive ? '• Only active candidates' : '• Showing all candidates (incl. rejected/hold/resigned)'"></button>
                <span>• {{ $job->location }} ({{ strtoupper($job->work_mode) }})</span>
                <span>• Openings: <strong class="text-slate-800">{{ $job->openings_count }}</strong> · Joined: <strong class="text-emerald-700">{{ $effUser->isRecruiter() ? $job->joinings->whereIn('status', ['joined', 'placement_completed'])->count() : $job->joined_count }}</strong> · Open: <strong class="text-violet-700">{{ $job->remaining_count }}</strong></span>
                <select x-model="filterRecruiter" class="rounded border border-slate-200 bg-slate-50 px-2 py-0.5 text-[11px] font-medium text-sky-700">
                    <option value="">All Recruiters</option>
                    @foreach($job->assignments as $asgn)
                        @if($asgn->recruiter)
                            <option value="{{ $asgn->recruiter->id }}">{{ $asgn->recruiter->name }}</option>
                        @endif
                    @endforeach
                </select>
                <select x-model="dateFilter"
                        aria-label="Filter candidates by time period"
                        class="rounded border border-violet-200 bg-violet-50 px-2.5 py-0.5 text-[11px] font-semibold text-violet-800">
                    <option value="">📅 Current Job Candidates</option>
                    <option value="7d">📅 Past 7 Days (Active + Rejected)</option>
                    <option value="14d">📅 Past 2 Weeks (Active + Rejected)</option>
                    <option value="1m">📅 Past 1 Month (Active + Rejected)</option>
                    <option value="12m">📅 Past 12 Months (Active + Rejected)</option>
                </select>
                <span x-show="dateFilter !== ''" x-cloak class="inline-flex items-center gap-1.5 rounded-full border border-violet-200 bg-violet-50 px-2.5 py-0.5 text-[10px] font-bold text-violet-800">
                    <span x-text="'Total: ' + dateFilterStats().total"></span>
                    <span class="text-slate-300">·</span>
                    <span class="text-emerald-700" x-text="'Active: ' + dateFilterStats().active"></span>
                    <span class="text-slate-300">·</span>
                    <span class="text-rose-700" x-text="'Rejected: ' + dateFilterStats().rejected"></span>
                </span>
            </div>
            {{-- Live Company Client-Sharing Status Strip (Shared vs Not Shared Filter) --}}
            <div class="mt-2 flex flex-wrap items-center gap-1.5 text-[11px]">
                <span class="font-semibold text-slate-600">🏢 {{ $job->client?->company_name ?? 'Client' }}:</span>
                <button type="button"
                        @click="shareFilter = ''"
                        :class="shareFilter === '' ? 'bg-slate-800 text-white border-slate-800' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'"
                        class="rounded-full border px-2.5 py-0.5 font-semibold transition"
                        x-text="'All (' + shareStats().total + ')'"></button>
                <button type="button"
                        @click="shareFilter = shareFilter === 'shared' ? '' : 'shared'"
                        :class="shareFilter === 'shared' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-indigo-50 text-indigo-800 border-indigo-200 hover:bg-indigo-100'"
                        class="rounded-full border px-2.5 py-0.5 font-bold transition"
                        x-text="'✓ Shared to Company (' + shareStats().shared + ')'"></button>
                <button type="button"
                        @click="shareFilter = shareFilter === 'not_shared' ? '' : 'not_shared'"
                        :class="shareFilter === 'not_shared' ? 'bg-amber-500 text-white border-amber-500' : 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100'"
                        class="rounded-full border px-2.5 py-0.5 font-bold transition"
                        x-text="'⏳ Not Shared Yet (' + shareStats().notShared + ')'"></button>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button" @click="showAddDrawer = true" class="inline-flex items-center gap-1.5 rounded-lg bg-violet-600 px-4 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-violet-700">
                + Candidate
            </button>
            <button type="button"
                    x-show="inactiveCards().length > 0"
                    x-cloak
                    @click="showDroppedPanel = !showDroppedPanel"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-bold text-amber-800 transition hover:bg-amber-100"
                    title="View & restore accidentally dropped, rejected, or on-hold candidates">
                <span>↺ Dropped / Hold</span>
                <span class="rounded-full bg-amber-600 px-1.5 py-0.5 text-[10px] font-bold text-white tabular-nums" x-text="inactiveCards().length"></span>
            </button>
            <a href="{{ route('jobs.table', $job) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-violet-50 hover:text-violet-800" title="Switch to Table View">
                ▦ Table View
            </a>
            <a href="{{ route('jobs.share', $job) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white" title="Share Selected Candidates with Client via Email">
                ➤ Share with Client
            </a>
            <button type="button" @click="showJobSpec = !showJobSpec" class="btn-secondary text-xs">
                <span x-text="showJobSpec ? 'Hide Job Info' : 'Job Info'"></span>
            </button>
            @if($effUser->isSuperAdmin() || $effUser->hasPermission('jobs.update'))
                <a href="{{ route('jobs.edit', ['job' => $job, 'return_to' => 'show']) }}" class="btn-secondary text-xs">Edit Job</a>
            @endif
        </div>
    </div>

    @if(session('duplicate_warning'))
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900 shadow-2xs">
            ⚠ {{ session('duplicate_warning') }}
        </div>
    @endif

    {{-- Restore Accidentally Dropped / Rejected / On Hold Candidates Panel --}}
    <div x-show="showDroppedPanel && inactiveCards().length > 0" x-cloak class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 text-xs shadow-2xs">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-amber-950">Dropped, Rejected & On-Hold Candidates</h2>
                <p class="text-[11px] text-amber-800">Accidentally dropped a candidate? Choose a stage and click <strong>Restore</strong> to bring them back into the active Kanban pipeline.</p>
            </div>
            <button type="button" @click="showDroppedPanel = false" class="rounded-lg border border-amber-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100">Close</button>
        </div>

        <div class="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-3">
            <template x-for="card in inactiveCards()" :key="'dropped-' + card.app_id">
                <div class="flex flex-col justify-between gap-2.5 rounded-lg border border-amber-200 bg-white p-3 shadow-2xs">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <span class="truncate font-bold text-slate-900" x-text="card.full_name"></span>
                            <span class="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800" x-text="card.stage_label"></span>
                        </div>
                        <div class="mt-1 text-[11px] text-slate-600" x-text="'📞 ' + card.phone + (card.email ? ' · ✉ ' + card.email : '')"></div>
                        <div class="mt-0.5 text-[10px] text-slate-400" x-text="'Recruiter: ' + card.recruiter_name"></div>
                    </div>

                    @if($canMoveStage)
                        <form method="POST" :action="'{{ url('/applications') }}/' + card.app_id + '/transition'" class="flex items-center gap-1.5 border-t border-slate-100 pt-2">
                            @csrf
                            <input type="hidden" name="lock_version" :value="card.lock_version">
                            <input type="hidden" name="reason" value="Restored to active pipeline">
                            <select name="target_stage" class="flex-1 rounded-md border border-slate-300 bg-slate-50 px-2 py-1 text-[11px] font-medium text-slate-800">
                                <option value="sourced">Candidate Leads</option>
                                <option value="screened">Internal Screening</option>
                                <option value="submitted">Screening (Client)</option>
                                <option value="interview_scheduled">Round - 1</option>
                                <option value="interview_in_progress">Round - 2</option>
                            </select>
                            <button type="submit" class="shrink-0 rounded-md bg-emerald-600 px-3 py-1 text-[11px] font-bold text-white transition hover:bg-emerald-700">
                                ↺ Restore
                            </button>
                        </form>
                    @endif
                </div>
            </template>
        </div>
    </div>

    {{-- Structured, Clean Job Info Panel (Auto-Formatted Headings & Bullets) --}}
    @php
        $formattedJd = $job->formattedDescription();
        $reqSkillsList = is_array($job->required_skills) ? array_filter($job->required_skills) : [];
    @endphp
    <div x-show="showJobSpec" x-cloak class="overflow-hidden rounded-xl border border-slate-200 bg-white text-xs shadow-sm">
        {{-- Top Key Specs Grid --}}
        <div class="grid grid-cols-2 gap-3 border-b border-slate-100 bg-gradient-to-r from-violet-50/70 via-white to-indigo-50/50 p-4 sm:grid-cols-3 lg:grid-cols-6">
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Client Company</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->client?->company_name ?: '—' }}</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Location & Mode</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->location }} · {{ strtoupper($job->work_mode) }}</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Experience</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->min_experience }}–{{ $job->max_experience ?? '+' }} Years</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">CTC Range</div>
                <div class="mt-0.5 font-bold text-emerald-700">
                    {{ $job->min_salary ? '₹' . number_format(((float)$job->min_salary)/100000, 2) . 'L' : '—' }} – {{ $job->max_salary ? '₹' . number_format(((float)$job->max_salary)/100000, 2) . 'L' : '—' }}
                </div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Notice Period</div>
                <div class="mt-0.5 font-bold text-slate-900">{{ $job->notice_period_preference ?: 'Any' }}</div>
            </div>
            <div class="rounded-lg border border-slate-200/80 bg-white px-3 py-2.5">
                <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Assigned Team</div>
                <div class="mt-0.5 font-bold text-violet-700">{{ $job->assignments->where('status', 'active')->count() }} Recruiter(s)</div>
            </div>
        </div>

        {{-- Extra Chips: Working Days, Website, Education, Skills --}}
        @if(!empty($formattedJd['meta']) || $job->required_education || !empty($reqSkillsList))
            <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 bg-slate-50/60 px-4 py-2.5">
                @foreach($formattedJd['meta'] as $mLabel => $mVal)
                    <span class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px]">
                        <span class="font-semibold text-slate-500">{{ $mLabel }}:</span>
                        <span class="font-bold text-slate-800">{{ $mVal }}</span>
                    </span>
                @endforeach
                @if($job->required_education)
                    <span class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px]">
                        <span class="font-semibold text-slate-500">Education:</span>
                        <span class="font-bold text-slate-800">{{ $job->required_education }}</span>
                    </span>
                @endif
                @foreach($reqSkillsList as $sk)
                    <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-[11px] font-semibold text-violet-800">{{ $sk }}</span>
                @endforeach
            </div>
        @endif

        {{-- Attached JD PDF / Document Bar (View Inline or Download) + Latest Update Timestamp --}}
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-white px-5 py-3">
            @if($job->jdStorage)
                <div class="flex min-w-0 flex-wrap items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-rose-50 text-base text-rose-600 ring-1 ring-rose-200">📄</span>
                    <div class="min-w-0">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Attached JD Document</div>
                        <div class="truncate text-xs font-bold text-slate-900" title="{{ $job->jdStorage->original_name }}">
                            {{ $job->jdStorage->original_name }}
                            @if($job->jdStorage->size_bytes)
                                <span class="ml-1 font-normal text-slate-400">({{ number_format($job->jdStorage->size_bytes / 1024, 1) }} KB)</span>
                            @endif
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button"
                                @click="resumeModal = { title: @js('Job Description — ' . $job->title), filename: @js($job->jdStorage->original_name), preview_url: @js(route('documents.preview', $job->jdStorage->id)), download_url: @js(route('documents.download', $job->jdStorage->id)) }"
                                class="inline-flex items-center gap-1 rounded-lg border border-violet-300 bg-violet-50 px-3 py-1.5 text-[11px] font-bold text-violet-800 transition hover:bg-violet-600 hover:text-white">
                            <span>👁</span>
                            <span>View PDF</span>
                        </button>
                        <a href="{{ route('documents.download', $job->jdStorage->id) }}"
                           class="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-[11px] font-bold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                            <span>⬇</span>
                            <span>Download</span>
                        </a>
                    </div>
                </div>
            @else
                <div class="text-[11px] text-slate-500">
                    <span class="font-semibold text-slate-600">JD PDF:</span> Not attached yet.
                    @if($effUser->isSuperAdmin() || $effUser->hasPermission('jobs.update'))
                        <a href="{{ route('jobs.edit', ['job' => $job, 'return_to' => 'show']) }}" class="ml-1 font-bold text-violet-700 hover:underline">+ Attach JD PDF</a>
                    @endif
                </div>
            @endif

            <div class="text-[10px] font-medium text-slate-400">
                Last updated: <strong class="text-slate-600">{{ $job->updated_at?->timezone('Asia/Kolkata')->format('j M Y, g:i A') }} IST</strong>
            </div>
        </div>

        {{-- Structured Job Description Sections (Headings + Clean Bullet Points) --}}
        @if(!empty($formattedJd['sections']))
            <div class="space-y-4 p-5">
                @foreach($formattedJd['sections'] as $sec)
                    <div class="space-y-1.5">
                        <h3 class="flex items-center gap-2 text-sm font-bold text-violet-900">
                            <span class="h-4 w-1 rounded-full bg-violet-600"></span>
                            <span>{{ $sec['heading'] }}</span>
                        </h3>
                        @if($sec['is_bullets'])
                            <ul class="ml-3 list-disc space-y-1.5 pl-3 leading-relaxed text-slate-700 marker:text-violet-500">
                                @foreach($sec['items'] as $bullet)
                                    <li>{{ $bullet }}</li>
                                @endforeach
                            </ul>
                        @else
                            <div class="space-y-1.5 pl-3 leading-relaxed text-slate-700">
                                @foreach($sec['items'] as $para)
                                    <p>{{ $para }}</p>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @elseif(!$job->jdStorage)
            <div class="p-5 text-center text-xs text-slate-400">No job description text added yet.</div>
        @endif

        {{-- Interview Rounds Footer Strip --}}
        @if($job->interviewRoundDefinitions->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 bg-slate-50/70 px-5 py-3">
                <span class="text-[11px] font-bold uppercase text-slate-500">Interview Process:</span>
                @foreach($job->interviewRoundDefinitions as $rd)
                    <span class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-800">
                        {{ $rd->round_name }} ({{ ucfirst(str_replace('_', ' ', $rd->interview_mode)) }})
                    </span>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Floating Drag & Drop Status Toast --}}
    <div x-show="toastMessage"
         x-cloak
         x-transition
         class="fixed bottom-5 right-5 z-50 rounded-xl px-4 py-2.5 text-xs font-bold text-white shadow-xl"
         :class="toastType === 'error' ? 'bg-rose-600' : 'bg-emerald-600'"
         x-text="toastMessage"></div>

    {{-- Main Layout: Full-Width Candidate Kanban Columns (Fixed Right-Side Pop-Up Panel opens right in view at any scroll position!) --}}
    <div class="relative">
        {{-- Kanban Columns --}}
        <div :class="selectedApp ? 'xl:pr-[476px]' : ''" class="overflow-x-auto pb-2 transition-all duration-200">
            <div class="flex min-w-full gap-4">
                @foreach($stageColumns as $col)
                    <div class="flex min-w-[270px] flex-1 flex-col rounded-xl border border-slate-200/90 bg-white/90 shadow-2xs transition">
                        <div class="border-b border-slate-100 px-4 py-3 text-center">
                            <div class="truncate text-xs font-bold text-slate-800">{{ $col['label'] }}</div>
                            <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600"
                                  x-text="filteredByCol('{{ $col['key'] }}').length">{{ $appCards->where('column', $col['key'])->filter(fn ($card) => ! $card['is_trashed'] && ($card['is_active'] || $col['key'] === 'job-status'))->count() }}</span>
                        </div>

                        <div class="min-h-[420px] space-y-3 p-3">
                            <template x-for="card in filteredByCol('{{ $col['key'] }}')" :key="card.app_id">
                                <div draggable="false"
                                     @click="handleCardClick(card)"
                                     class="w-full cursor-pointer rounded-lg border-t-2 p-3.5 text-left text-xs shadow-xs transition hover:shadow-md"
                                     :class="[
                                        (card.is_rejected || card.is_resigned) ? 'border-t-rose-500' : 'border-t-emerald-500',
                                        card.is_rejected ? 'bg-rose-50/40' : 'bg-white',
                                        selectedApp && selectedApp.app_id === card.app_id
                                            ? 'border-x border-b border-violet-400 bg-violet-50/40 ring-1 ring-violet-300'
                                            : (card.is_rejected ? 'border-x border-b border-rose-200' : 'border-x border-b border-slate-200')
                                     ]">
                                    <div x-show="card.is_rejected" x-cloak class="mb-2 inline-flex items-center gap-1 rounded border border-rose-200 bg-rose-100 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-rose-700">
                                        <span>✕ REJECTED</span>
                                        <span x-show="card.rejected_label" x-text="'· ' + card.rejected_label" class="font-semibold"></span>
                                    </div>
                                    <div class="flex items-center justify-between gap-1.5">
                                        <div class="min-w-0 truncate select-text font-bold text-slate-900"
                                             x-text="card.full_name"
                                             :title="card.full_name"></div>
                                        <button type="button"
                                                @click.stop="copyCardText(card.full_name, 'Name', 'name-' + card.app_id)"
                                                class="inline-flex shrink-0 items-center gap-0.5 rounded border px-1.5 py-0.5 text-[10px] font-semibold transition"
                                                :class="copiedKey === 'name-' + card.app_id ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'border-slate-200 bg-slate-50 text-slate-600 hover:border-violet-300 hover:bg-violet-50 hover:text-violet-700'"
                                                title="Copy candidate name">
                                            <span x-show="copiedKey !== 'name-' + card.app_id">📋</span>
                                            <span x-show="copiedKey === 'name-' + card.app_id" x-cloak>✓</span>
                                            <span x-text="copiedKey === 'name-' + card.app_id ? 'Copied' : 'Copy'"></span>
                                        </button>
                                    </div>
                                    <div class="mt-1 flex flex-wrap items-center justify-between gap-1 text-[11px]">
                                        <span class="font-medium text-slate-500" x-text="card.stage_label"></span>
                                        <span x-show="card.is_shared" class="inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 text-[9px] font-bold text-indigo-700 ring-1 ring-indigo-200" x-text="'✓ Shared' + (card.shared_at_label ? ' · ' + card.shared_at_label : '')"></span>
                                        <span x-show="!card.is_shared && !card.is_rejected" class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[9px] font-bold text-amber-800 ring-1 ring-amber-200">⏳ Not Shared</span>
                                    </div>
                                    @if($col['key'] === 'job-status')
                                        <div class="mt-1 text-[11px] font-semibold text-emerald-700"
                                             x-show="card.job_status.offered_salary !== null"
                                             x-text="card.job_status.currency + ' ' + Number(card.job_status.offered_salary).toLocaleString('en-IN') + ' / year'"></div>
                                    @endif
                                    <div class="mt-1 truncate select-text text-[11px] text-slate-600" x-text="'📞 ' + card.phone"></div>
                                    <div class="mt-0.5 flex items-center justify-between gap-1.5" x-show="card.email">
                                        <div class="min-w-0 truncate select-text text-[11px] text-slate-500"
                                             x-text="'✉ ' + card.email"
                                             :title="card.email"></div>
                                        <button type="button"
                                                @click.stop="copyCardText(card.email, 'Email', 'email-' + card.app_id)"
                                                class="inline-flex shrink-0 items-center gap-0.5 rounded border px-1.5 py-0.5 text-[10px] font-semibold transition"
                                                :class="copiedKey === 'email-' + card.app_id ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'border-slate-200 bg-slate-50 text-slate-600 hover:border-violet-300 hover:bg-violet-50 hover:text-violet-700'"
                                                title="Copy candidate email">
                                            <span x-show="copiedKey !== 'email-' + card.app_id">📋</span>
                                            <span x-show="copiedKey === 'email-' + card.app_id" x-cloak>✓</span>
                                            <span x-text="copiedKey === 'email-' + card.app_id ? 'Copied' : 'Copy'"></span>
                                        </button>
                                    </div>
                                    <div x-show="card.is_resigned" x-cloak class="mt-1.5 inline-flex items-center gap-1 rounded bg-rose-50 px-2 py-0.5 text-[10px] font-bold text-rose-700">
                                        <span x-text="'Resigned' + (card.joining?.resigned_display ? ' · ' + card.joining.resigned_display : '')"></span>
                                    </div>
                                    <div x-show="!card.is_resigned && card.joining_completed" x-cloak class="mt-1.5 inline-flex items-center gap-1 rounded bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700">
                                        <span x-text="(card.joining?.final_salary_formatted || '') + (card.joining?.joining_short ? ' · ' + card.joining.joining_short : '')"></span>
                                    </div>
                                    <div x-show="!card.is_resigned && card.stage === 'joined' && !card.joining_completed" x-cloak class="mt-1.5 inline-flex items-center gap-1 rounded bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-700">
                                        <span>+ Add Salary &amp; Joining Date</span>
                                    </div>
                                    <div class="mt-2 flex items-center justify-between text-[10px] text-slate-400">
                                        <span x-text="'📅 ' + card.created_label"></span>
                                        <span class="truncate max-w-24 font-medium text-violet-700" x-text="card.recruiter_name.split(' ')[0]"></span>
                                    </div>
                                </div>
                            </template>

                            <div x-show="filteredByCol('{{ $col['key'] }}').length === 0"
                                 class="rounded-lg border border-dashed border-transparent py-10 text-center text-[11px] text-slate-300 transition">
                                No candidates
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Mobile / Tablet Backdrop when Right-Side Candidate Pop-Up Panel is open --}}
        <div x-show="selectedApp !== null"
             x-cloak
             x-transition.opacity
             @click="selectedApp = null"
             class="fixed inset-0 z-30 bg-slate-900/25 xl:hidden"></div>

        {{-- Floating Fixed Right-Side Candidate Detail & Actions Pop-Up Panel (Always visible at current scroll position — no scrolling back up!) --}}
        <div x-show="selectedApp !== null"
             x-cloak
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="translate-x-6 opacity-0"
             x-transition:enter-end="translate-x-0 opacity-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="translate-x-0 opacity-100"
             x-transition:leave-end="translate-x-6 opacity-0"
             @keydown.escape.window="if (selectedApp && !resumeModal && !editCandidate && !scheduleModal && !followUpModal && !transferModal && !deleteCandidateTarget) selectedApp = null"
             class="fixed right-3 top-16 bottom-3 z-40 w-[min(460px,calc(100vw-1.5rem))] overflow-y-auto overscroll-contain rounded-2xl border border-violet-200/90 bg-white p-5 text-xs shadow-2xl ring-1 ring-slate-900/5">
            <template x-if="selectedApp">
                <div class="space-y-4">
                    {{-- Candidate Header --}}
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="flex size-11 shrink-0 items-center justify-center rounded-full border-2 border-violet-200 bg-violet-50 text-sm font-bold text-violet-700"
                                 x-text="(selectedApp.full_name || 'C').charAt(0).toUpperCase()"></div>
                            <div class="min-w-0">
                                <div class="truncate text-sm font-bold uppercase text-slate-900" x-text="selectedApp.full_name"></div>
                                <div class="text-[11px] text-slate-500" x-text="'Sourced by: ' + selectedApp.recruiter_name"></div>
                                <div class="text-[11px] text-slate-500" x-text="'Sourced from: ' + selectedApp.source"></div>
                            </div>
                        </div>
                        <div class="flex shrink-0 items-center gap-1.5">
                            <a :href="'https://wa.me/91' + (selectedApp.phone || '').replace(/\D/g, '').slice(-10)" target="_blank"
                               class="flex size-7 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 hover:bg-emerald-600 hover:text-white" title="WhatsApp">💬</a>
                            <a x-show="selectedApp.email" :href="'mailto:' + selectedApp.email"
                               class="flex size-7 items-center justify-center rounded-full bg-amber-100 text-amber-700 hover:bg-amber-600 hover:text-white" title="Email">✉</a>
                            <button type="button" @click="selectedApp = null" class="flex size-7 items-center justify-center rounded-full bg-slate-100 text-slate-500 hover:bg-slate-200 hover:text-slate-800" title="Close panel">✕</button>
                        </div>
                    </div>

                    {{-- Quick Action Links Strip (VIEW RESUME Inline / EDIT PROFILE / FULL PROFILE / DELETE) --}}
                    <div class="flex flex-wrap items-center justify-between gap-2 border-y border-slate-100 py-2.5 text-[11px] font-bold uppercase">
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button"
                                    x-show="selectedApp.resume_preview_url && !selectedApp.resume_is_external"
                                    @click="resumeModal = { title: selectedApp.full_name + ' — Resume', filename: selectedApp.resume_filename, preview_url: selectedApp.resume_preview_url, download_url: selectedApp.resume_url }"
                                    class="text-violet-700 hover:underline">
                                👁 VIEW RESUME
                            </button>
                            <a x-show="selectedApp.resume_preview_url && selectedApp.resume_is_external"
                               :href="selectedApp.resume_preview_url"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="text-violet-700 hover:underline">
                                👁 VIEW RESUME ↗
                            </a>
                            <span x-show="!selectedApp.resume_preview_url" class="text-slate-300">NO RESUME</span>
                            <button type="button"
                                    @click="editCandidate = JSON.parse(JSON.stringify(selectedApp.edit_payload))"
                                    class="text-emerald-600 hover:underline">
                                EDIT PROFILE
                            </button>
                            <a :href="selectedApp.profile_url" class="text-sky-600 hover:underline">FULL PROFILE</a>
                            @if($effUser->hasPermission('tasks.manage'))
                                <button type="button"
                                        x-show="!selectedApp.is_rejected"
                                        @click="openFollowUpModal(selectedApp)"
                                        class="text-amber-600 hover:underline">
                                    🔔 FOLLOW-UP
                                </button>
                            @endif
                            @if($canTransferCandidate)
                                <button type="button"
                                        x-show="!selectedApp.is_rejected"
                                        @click="openTransferModal(selectedApp)"
                                        class="text-indigo-600 hover:underline">
                                    ⇄ TRANSFER
                                </button>
                            @endif
                        </div>
                        <div class="flex items-center gap-2.5">
                            @if($canMoveStage)
                                <form x-show="!selectedApp.is_rejected" method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" value="on_hold">
                                    <button type="submit" class="text-[10px] font-bold text-amber-600 hover:underline">ON HOLD</button>
                                </form>
                            @endif
                            @if($effUser->isSuperAdmin() || $effUser->hasPermission(\App\Models\Permission::CANDIDATES_DELETE))
                                <button type="button"
                                        @click="deleteCandidateTarget = { id: selectedApp.candidate_id, name: selectedApp.full_name, code: selectedApp.candidate_code }"
                                        class="text-[10px] font-bold text-rose-600 hover:underline">
                                    DELETE
                                </button>
                            @endif
                        </div>
                    </div>

                    {{-- Job Status Section (Only available after card is Joined or already in Job Status; form opens only on button click) --}}
                    <template x-if="selectedApp.column === 'job-status'">
                        <div class="space-y-3 rounded-lg border border-slate-200 p-3 text-xs">
                            <div class="flex items-center justify-between gap-2">
                                <h2 class="font-bold text-slate-900">Job Status</h2>
                                @if($canMoveStage)
                                    <button type="button" :disabled="jobStatusBusy" @click="moveJobStatus(selectedApp, false)"
                                            class="font-semibold text-violet-700 hover:underline">Return to pipeline</button>
                                @endif
                            </div>

                            <div x-show="jobStatusFormAppId !== selectedApp.app_id" class="space-y-2.5">
                                <div x-show="selectedApp.job_status?.offered_salary || selectedApp.job_status?.offer_status || selectedApp.job_status?.joining_date"
                                     class="space-y-1 rounded-lg bg-slate-50 p-2.5 text-[11px]">
                                    <div x-show="selectedApp.job_status?.offered_salary" class="flex justify-between gap-2">
                                        <span class="text-slate-500">Offered Package</span>
                                        <span class="font-bold text-slate-900" x-text="(selectedApp.job_status?.currency || 'INR') + ' ' + selectedApp.job_status.offered_salary"></span>
                                    </div>
                                    <div x-show="selectedApp.job_status?.offered_designation" class="flex justify-between gap-2">
                                        <span class="text-slate-500">Designation</span>
                                        <span class="font-semibold text-slate-900" x-text="selectedApp.job_status.offered_designation"></span>
                                    </div>
                                    <div x-show="selectedApp.job_status?.joining_date" class="flex justify-between gap-2">
                                        <span class="text-slate-500">Expected Joining</span>
                                        <span class="font-semibold text-slate-900" x-text="selectedApp.job_status.joining_date"></span>
                                    </div>
                                </div>
                                @if($canMoveStage)
                                    <button type="button"
                                            @click="openJobStatusForm(selectedApp)"
                                            class="btn-primary w-full text-xs">
                                        <span x-text="selectedApp.job_status?.offered_salary ? 'Edit Job Status' : 'Update Job Status'"></span>
                                    </button>
                                @endif
                            </div>

                            <form x-show="jobStatusFormAppId === selectedApp.app_id" x-cloak method="POST" :action="selectedApp.job_status_url" class="space-y-3">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="in_column" value="1">
                                <input type="hidden" name="job_status_application_id" :value="selectedApp.app_id">
                                <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                <fieldset class="grid grid-cols-2 gap-2" @disabled(! $canMoveStage)>
                                    <label class="space-y-1">
                                        <span class="font-medium">Offered annual package</span>
                                        <input type="number" name="details[offered_salary]" min="0" max="9999999999999.99" step="0.01" required
                                               :value="selectedApp.job_status.offered_salary" placeholder="e.g. 850000" class="field">
                                    </label>
                                    <label class="space-y-1">
                                        <span class="font-medium">Currency</span>
                                        <input type="text" name="details[currency]" maxlength="3" pattern="[A-Z]{3}" required
                                               :value="selectedApp.job_status.currency" class="field">
                                    </label>
                                    <label class="col-span-2 space-y-1">
                                        <span class="font-medium">Offered designation</span>
                                        <input type="text" name="details[offered_designation]" maxlength="160"
                                               :value="selectedApp.job_status.offered_designation" class="field">
                                    </label>
                                    <label class="space-y-1">
                                        <span class="font-medium">Offer status</span>
                                        <select name="details[offer_status]" :value="selectedApp.job_status.offer_status" class="field">
                                            <option value="">Select status</option>
                                            @foreach(\App\Models\Offer::STATUSES as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label class="space-y-1">
                                        <span class="font-medium">Expected joining date</span>
                                        <input type="date" name="details[joining_date]" :value="selectedApp.job_status.joining_date" class="field">
                                    </label>
                                    <label class="col-span-2 space-y-1">
                                        <span class="font-medium">Notes</span>
                                        <textarea name="details[notes]" rows="2" maxlength="3000" :value="selectedApp.job_status.notes" class="field"></textarea>
                                    </label>
                                </fieldset>
                                @if($canMoveStage)
                                    <div class="flex items-center gap-2">
                                        <button type="submit" :disabled="jobStatusBusy" class="btn-primary flex-1 text-xs">Save Job Status</button>
                                        <button type="button" @click="closeJobStatusForm()" class="btn-secondary text-xs">Cancel</button>
                                    </div>
                                @endif
                            </form>
                        </div>
                    </template>

                    {{-- Rejected Candidate Banner & 1-Click Restore (Visible when viewing rejected history via Date Filter) --}}
                    <div x-show="selectedApp.is_rejected" x-cloak class="space-y-3 rounded-xl border border-rose-200 bg-rose-50/70 p-3.5 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1 rounded-full bg-rose-600 px-2.5 py-0.5 text-[10px] font-bold uppercase text-white">✕ Rejected</span>
                            <span x-show="selectedApp.rejected_full" class="text-[11px] font-medium text-rose-700" x-text="selectedApp.rejected_full"></span>
                        </div>
                        <p class="text-[11px] text-rose-800">
                            This candidate was rejected from this job and stays saved in the ATS Talent Pool. You can restore them back into this job anytime.
                        </p>
                        <div x-show="selectedApp.rejection_reason" class="rounded-lg border border-rose-200 bg-white/80 px-2.5 py-2 text-[11px] text-slate-700">
                            <span class="font-bold text-rose-700">Reason:</span>
                            <span x-text="selectedApp.rejection_reason"></span>
                        </div>
                        @if($canMoveStage)
                            <form method="POST" :action="selectedApp.restore_url" class="flex flex-wrap items-center gap-2">
                                @csrf
                                <input type="hidden" name="target_stage" :value="selectedApp.prev_stage || 'sourced'">
                                <button type="submit"
                                        class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                                    <span>↺ Restore Candidate to Job</span>
                                    <span x-show="selectedApp.prev_label" class="font-medium opacity-90" x-text="'(' + selectedApp.prev_label + ')'"></span>
                                </button>
                            </form>
                        @endif
                    </div>

                    {{-- Screening Feedback 1-Click Buttons (Leads / Internal / Client Screening / Round 1 / Round 2) --}}
                    @if($canMoveStage)
                        <div x-show="selectedApp.column !== 'job-status' && selectedApp.column !== 'joined' && !selectedApp.is_resigned && !selectedApp.is_rejected" class="space-y-2">
                            <div class="text-xs font-bold text-slate-800">Screening Feedback</div>
                            <div class="flex flex-wrap items-center gap-2">
                                <template x-if="selectedApp.column === 'round_2'">
                                    <button type="button"
                                            @click="openJoiningForm(selectedApp)"
                                            class="rounded-md border border-emerald-400 bg-emerald-50 px-3.5 py-1.5 text-xs font-bold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                                        Shortlisted
                                    </button>
                                </template>
                                <template x-if="selectedApp.column !== 'round_2'">
                                    <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                        @csrf
                                        <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                        <input type="hidden" name="target_stage" :value="selectedApp.next_stage">
                                        <button type="submit" class="rounded-md border border-emerald-400 bg-emerald-50 px-3.5 py-1.5 text-xs font-bold text-emerald-700 transition hover:bg-emerald-600 hover:text-white">
                                            Shortlisted
                                        </button>
                                    </form>
                                </template>

                                <form method="POST"
                                      :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'"
                                      onsubmit="return confirm('Reject this candidate from this job? They will be removed from the active job board, while remaining in ATS Talent Pool and restorable via Date Filters.');">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" value="rejected">
                                    <button type="submit" class="rounded-md border border-rose-400 bg-rose-50 px-3.5 py-1.5 text-xs font-bold text-rose-700 transition hover:bg-rose-600 hover:text-white">
                                        Rejected
                                    </button>
                                </form>

                                <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                    @csrf
                                    <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                    <input type="hidden" name="target_stage" value="dropped_out">
                                    <button type="submit" class="rounded-md border border-amber-400 bg-amber-50 px-3.5 py-1.5 text-xs font-bold text-amber-700 transition hover:bg-amber-500 hover:text-white">
                                        Dropped
                                    </button>
                                </form>

                                @if($effUser->isSuperAdmin() || $effUser->hasPermission('interviews.schedule'))
                                    <button type="button"
                                            @click="openScheduleModal(selectedApp)"
                                            class="inline-flex items-center gap-1 rounded-md border border-orange-400 bg-orange-50 px-3 py-1.5 text-xs font-bold text-orange-600 transition hover:bg-orange-500 hover:text-white"
                                            title="Schedule Interview Round & Notify Candidate">
                                        <span>🕒</span>
                                        <span>Schedule</span>
                                    </button>
                                @endif

                                <template x-if="selectedApp.prev_stage">
                                    <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                        @csrf
                                        <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                        <input type="hidden" name="target_stage" :value="selectedApp.prev_stage">
                                        <input type="hidden" name="reason" :value="'Moved back to ' + selectedApp.prev_label">
                                        <button type="submit"
                                                class="inline-flex items-center gap-1 rounded-md border border-slate-300 bg-slate-50 px-3 py-1.5 text-xs font-bold text-slate-700 transition hover:bg-slate-700 hover:text-white"
                                                :title="'Move back to ' + selectedApp.prev_label">
                                            <span>← Back</span>
                                            <span class="font-semibold opacity-80" x-text="'(' + selectedApp.prev_label + ')'"></span>
                                        </button>
                                    </form>
                                </template>
                            </div>
                        </div>

                        {{-- Quick Jump to Any Pipeline Stage Forward or Back (Super Admin & Team Leader) --}}
                        @if($effUser->hasRole(['super_admin', 'team_leader']))
                            <form x-show="!selectedApp.is_rejected && joiningFormAppId !== selectedApp.app_id"
                                  x-cloak
                                  method="POST"
                                  :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'"
                                  class="rounded-xl border border-violet-200/80 bg-violet-50/40 p-2.5">
                                @csrf
                                <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                <input type="hidden" name="leave_job_status" value="1">
                                <label class="mb-1.5 block text-[11px] font-bold text-violet-900">Move to Any Stage (Forward / Back)</label>
                                <div class="flex items-center gap-2">
                                    <select name="target_stage" :value="selectedApp.stage" class="field h-8 flex-1 bg-white py-1 text-xs">
                                        <option value="sourced">Leads (Sourced)</option>
                                        <option value="screened">Internal Screening</option>
                                        <option value="submitted">Screening (Client)</option>
                                        <option value="interview_scheduled">{{ $round1Label }}</option>
                                        <option value="interview_in_progress">{{ $round2Label }}</option>
                                        <option value="selected">Selected</option>
                                        <option value="offer_released">Offer Released</option>
                                        <option value="joining_pending">Joining Pending</option>
                                        <option value="joined">Joined</option>
                                        <option value="on_hold">On Hold</option>
                                        <option value="dropped_out">Dropped Out</option>
                                    </select>
                                    <button type="submit" class="h-8 shrink-0 rounded-lg bg-violet-700 px-3 text-xs font-bold text-white transition hover:bg-violet-800">
                                        Move
                                    </button>
                                </div>
                            </form>
                        @endif

                        {{-- Joined Card Action Buttons (Only buttons shown initially; forms open on click; Move to Job Status only after Joined) --}}
                        <div x-show="selectedApp.stage === 'joined' && selectedApp.column !== 'job-status' && !selectedApp.is_resigned && joiningFormAppId !== selectedApp.app_id" x-cloak class="space-y-3">
                            <div x-show="selectedApp.joining_completed" class="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3 space-y-1.5">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-600 px-2 py-0.5 text-[10px] font-bold text-white">✓ Joined</span>
                                    <button type="button" @click="openJoiningForm(selectedApp)" class="text-[11px] font-bold text-emerald-800 hover:underline">Edit Joining</button>
                                </div>
                                <div class="flex justify-between text-[11px]">
                                    <span class="text-slate-600">Final Salary</span>
                                    <span class="font-bold text-slate-900" x-text="selectedApp.joining?.final_salary_formatted || '—'"></span>
                                </div>
                                <div class="flex justify-between text-[11px]">
                                    <span class="text-slate-600">Joining Date &amp; Time</span>
                                    <span class="font-semibold text-slate-900" x-text="selectedApp.joining?.joining_display || '—'"></span>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                <button type="button"
                                        x-show="!selectedApp.joining_completed"
                                        @click="openJoiningForm(selectedApp)"
                                        class="rounded-md border border-emerald-500 bg-emerald-600 px-3.5 py-1.5 text-xs font-bold text-white shadow-2xs transition hover:bg-emerald-700">
                                    + Add Joining Details
                                </button>

                                <button type="button"
                                        x-show="selectedApp.joining_completed && resignFormAppId !== selectedApp.app_id"
                                        @click="openResignForm(selectedApp)"
                                        class="rounded-md border border-orange-400 bg-orange-50 px-3.5 py-1.5 text-xs font-bold text-orange-600 transition hover:bg-orange-500 hover:text-white">
                                    Mark Resigned
                                </button>

                                <button type="button"
                                        :disabled="jobStatusBusy"
                                        @click="moveJobStatus(selectedApp, true)"
                                        class="rounded-md border border-violet-300 bg-violet-50 px-3.5 py-1.5 text-xs font-bold text-violet-700 transition hover:bg-violet-600 hover:text-white">
                                    Move to Job Status
                                </button>

                                <template x-if="selectedApp.prev_stage">
                                    <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/transition'">
                                        @csrf
                                        <input type="hidden" name="lock_version" :value="selectedApp.lock_version">
                                        <input type="hidden" name="target_stage" :value="selectedApp.prev_stage">
                                        <input type="hidden" name="reason" :value="'Moved back to ' + selectedApp.prev_label">
                                        <button type="submit"
                                                class="inline-flex items-center gap-1 rounded-md border border-slate-300 bg-slate-50 px-3 py-1.5 text-xs font-bold text-slate-700 transition hover:bg-slate-700 hover:text-white"
                                                :title="'Move back to ' + selectedApp.prev_label">
                                            <span>← Back</span>
                                            <span class="font-semibold opacity-80" x-text="'(' + selectedApp.prev_label + ')'"></span>
                                        </button>
                                    </form>
                                </template>
                            </div>
                        </div>

                        {{-- Compact Joining Details Form (Opens on clicking Shortlisted in Round 2, + Add Joining Details, or Edit Joining) --}}
                        <div x-show="joiningFormAppId === selectedApp.app_id" x-cloak class="rounded-xl border border-emerald-200 bg-emerald-50/40 p-3.5 space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <h3 class="text-xs font-bold text-emerald-900" x-text="selectedApp.joining_completed ? 'Edit Joining Details' : 'Joining Details (Confirm Joining)'"></h3>
                                    <p class="text-[10px] text-emerald-700">Enter final salary and joining date &amp; time.</p>
                                </div>
                                <button type="button"
                                        @click="closeJoiningForm()"
                                        class="rounded px-2 py-0.5 text-[11px] font-semibold text-slate-500 hover:bg-white hover:text-slate-800">
                                    Cancel
                                </button>
                            </div>

                            <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/join'" class="space-y-2.5">
                                @csrf
                                <div>
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-700">
                                        Final Salary (<span x-text="selectedApp.joining?.currency || 'INR'"></span>) <span class="text-rose-600">*</span>
                                    </label>
                                    <div class="flex items-center rounded-lg border border-slate-300 bg-white focus-within:border-emerald-500 focus-within:ring-1 focus-within:ring-emerald-300">
                                        <span class="flex h-9 items-center border-r border-slate-200 bg-slate-50 px-2.5 text-xs font-bold text-slate-600">₹</span>
                                        <input type="number"
                                               name="final_salary"
                                               x-model="joiningForm.final_salary"
                                               min="0"
                                               step="0.01"
                                               required
                                               placeholder="Enter manual salary (e.g. 600000)"
                                               class="h-9 w-full rounded-r-lg bg-transparent px-2.5 text-xs text-slate-900 focus:outline-none">
                                    </div>
                                </div>

                                <div>
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-700">
                                        Joining Date &amp; Time <span class="text-rose-600">*</span>
                                    </label>
                                    <div class="flex items-center rounded-lg border border-slate-300 bg-white focus-within:border-emerald-500 focus-within:ring-1 focus-within:ring-emerald-300">
                                        <button type="button"
                                                @click="$refs.joiningDatetimeInput?.showPicker ? $refs.joiningDatetimeInput.showPicker() : $refs.joiningDatetimeInput?.focus()"
                                                class="flex h-9 w-9 shrink-0 items-center justify-center border-r border-slate-200 bg-slate-50 text-slate-600 hover:bg-emerald-50 hover:text-emerald-700"
                                                title="Pick joining date and time"
                                                aria-label="Open joining date and time calendar">
                                            <x-icon name="calendar" class="size-4" />
                                        </button>
                                        <input x-ref="joiningDatetimeInput"
                                               type="datetime-local"
                                               name="joining_datetime"
                                               x-model="joiningForm.joining_datetime"
                                               required
                                               aria-label="Joining Date and Time"
                                               class="h-9 w-full rounded-r-lg bg-transparent px-2.5 text-xs text-slate-900 focus:outline-none">
                                    </div>
                                </div>

                                <div>
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-700">Feedback / Remarks</label>
                                    <textarea name="remarks"
                                              x-model="joiningForm.remarks"
                                              rows="2"
                                              placeholder="Joining notes (optional)"
                                              class="field min-h-[56px] text-xs"></textarea>
                                </div>

                                <button type="submit" class="w-full rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700" x-text="selectedApp.joining_completed ? 'Update Joining Details' : 'Confirm & Mark Joined'"></button>
                            </form>
                        </div>

                        {{-- Resign / Terminated Form (Opens ONLY after clicking Mark Resigned button) --}}
                        <div x-show="resignFormAppId === selectedApp.app_id && selectedApp.stage === 'joined' && !selectedApp.is_resigned" x-cloak class="rounded-xl border border-orange-200 bg-orange-50/40 p-3.5 space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-xs font-bold text-orange-900">Mark Resigned / Terminated</h3>
                                <button type="button" @click="closeResignForm()" class="rounded px-2 py-0.5 text-[11px] font-semibold text-slate-500 hover:bg-white hover:text-slate-800">Cancel</button>
                            </div>

                            <form method="POST" :action="'{{ url('/applications') }}/' + selectedApp.app_id + '/resign'" class="space-y-2.5">
                                @csrf
                                <div>
                                    <textarea name="feedback"
                                              x-model="resignForm.feedback"
                                              rows="3"
                                              placeholder="Feedback"
                                              aria-label="Resignation feedback"
                                              class="field text-xs"></textarea>
                                </div>

                                <div>
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">Resigned/Terminated at <span class="text-rose-600">*</span></label>
                                    <div class="flex items-center rounded-lg border border-slate-300 bg-white focus-within:border-orange-500 focus-within:ring-1 focus-within:ring-orange-300">
                                        <button type="button"
                                                @click="$refs.resignedAtInput?.showPicker ? $refs.resignedAtInput.showPicker() : $refs.resignedAtInput?.focus()"
                                                class="flex h-9 w-9 shrink-0 items-center justify-center border-r border-slate-200 bg-slate-50 text-slate-500 hover:bg-orange-50 hover:text-orange-600"
                                                title="Pick resigned/terminated date"
                                                aria-label="Open resigned date calendar">
                                            <x-icon name="calendar" class="size-4" />
                                        </button>
                                        <input x-ref="resignedAtInput"
                                               type="date"
                                               name="resigned_at"
                                               x-model="resignForm.resigned_at"
                                               required
                                               aria-label="Resigned/Terminated at"
                                               class="h-9 w-full rounded-r-lg bg-transparent px-2.5 text-xs text-slate-900 focus:outline-none">
                                    </div>
                                </div>

                                <div>
                                    <select name="reason"
                                            x-model="resignForm.reason"
                                            required
                                            aria-label="Select reason"
                                            class="field text-xs text-slate-700">
                                        <option value="">Select reason</option>
                                        @foreach(\App\Models\JoiningRecord::RESIGNATION_REASONS as $resReason)
                                            <option value="{{ $resReason }}">{{ $resReason }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <button type="submit" class="w-full rounded-lg border border-orange-400 bg-white px-4 py-2 text-xs font-bold text-orange-600 transition hover:bg-orange-500 hover:text-white">
                                    Mark Resigned
                                </button>
                            </form>
                        </div>
                    @endif

                    {{-- Resigned / Terminated Summary Card --}}
                    <div x-show="selectedApp.is_resigned" x-cloak class="rounded-xl border border-rose-200 bg-rose-50/70 p-3.5 space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center gap-1 rounded-full bg-rose-600 px-2.5 py-0.5 text-[10px] font-bold text-white">Resigned / Terminated</span>
                            <span class="text-[11px] font-bold text-rose-800" x-text="selectedApp.joining?.resigned_display || ''"></span>
                        </div>
                        <div class="space-y-1 text-[11px]">
                            <div class="flex justify-between gap-2">
                                <span class="text-slate-600">Reason</span>
                                <span class="text-right font-bold text-slate-900" x-text="selectedApp.joining?.resignation_reason || '—'"></span>
                            </div>
                            <div x-show="selectedApp.joining?.resignation_feedback" class="rounded-lg border border-rose-100 bg-white/80 p-2 text-slate-700">
                                <span class="font-semibold text-slate-500">Feedback: </span>
                                <span x-text="selectedApp.joining?.resignation_feedback"></span>
                            </div>
                            <div x-show="selectedApp.joining?.final_salary_formatted || selectedApp.joining?.joining_display" class="flex justify-between gap-2 border-t border-rose-100 pt-1.5 text-[10px] text-slate-500">
                                <span x-text="'Salary: ' + (selectedApp.joining?.final_salary_formatted || '—')"></span>
                                <span x-text="'Joined: ' + (selectedApp.joining?.joining_display || '—')"></span>
                            </div>
                        </div>
                    </div>

                    {{-- Previous Feedbacks Timeline --}}
                    <div class="space-y-2.5 border-t border-slate-100 pt-3">
                        <div class="text-xs font-bold text-slate-900">Previous Feedbacks</div>
                        <div class="max-h-60 space-y-2.5 overflow-y-auto pr-1">
                            <template x-for="(fb, idx) in (selectedApp.feedback_history || [])" :key="idx">
                                <div class="relative pl-4">
                                    <span class="absolute left-0 top-1.5 size-2 rounded-full bg-slate-600"></span>
                                    <div class="flex flex-wrap items-baseline gap-x-1.5 text-[11px]">
                                        <span class="font-bold text-slate-900" x-text="fb.title"></span>
                                        <span class="text-[10px] text-slate-400" x-text="fb.timestamp + (fb.by ? ' by ' + fb.by : '')"></span>
                                    </div>
                                    <div x-show="fb.note" class="mt-0.5 text-[11px] leading-snug text-slate-600" x-text="fb.note"></div>
                                </div>
                            </template>
                        </div>
                    </div>

                    {{-- Clean Profile Snapshot --}}
                    <div class="space-y-2 border-t border-slate-100 pt-3">
                        <div class="flex justify-between"><span class="text-slate-500">Current Stage</span><span class="font-bold text-violet-700" x-text="selectedApp.stage_label"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current Designation</span><span class="font-semibold text-slate-900" x-text="selectedApp.designation"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current Company</span><span class="font-semibold text-slate-900" x-text="selectedApp.employer"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current City</span><span class="font-semibold text-slate-900" x-text="selectedApp.location"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Experience</span><span class="font-semibold text-slate-900" x-text="selectedApp.experience"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Current / Expected CTC</span><span class="font-semibold text-emerald-700" x-text="selectedApp.current_ctc + ' → ' + selectedApp.expected_ctc"></span></div>
                        <div class="flex justify-between"><span class="text-slate-500">Notice Period</span><span class="font-semibold text-slate-900" x-text="selectedApp.notice"></span></div>
                    </div>
                </div>
            </template>
        </div>
    </div>

    {{-- Confirm Delete Candidate Modal --}}
    <div x-show="deleteCandidateTarget !== null" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="deleteCandidateTarget = null" class="dialog-backdrop">
        <template x-if="deleteCandidateTarget">
            <div @click.away="deleteCandidateTarget = null" class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
                <h3 class="text-base font-bold text-slate-900">Delete Candidate?</h3>
                <p class="mt-2 text-slate-600">
                    Are you sure you want to delete <strong class="text-slate-900" x-text="deleteCandidateTarget.name"></strong> (<span x-text="deleteCandidateTarget.code"></span>)?
                </p>
                <form method="POST" :action="'{{ url('/candidates') }}/' + deleteCandidateTarget.id" class="mt-5 flex justify-end gap-2">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="redirect_to" value="{{ route('jobs.show', $job) }}">
                    <button type="button" @click="deleteCandidateTarget = null" class="btn-secondary text-xs">Cancel</button>
                    <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700">Yes, Delete Candidate</button>
                </form>
            </div>
        </template>
    </div>

    {{-- Right-Side "+ Candidate" Slide-Over Drawer (Screenshot 2) --}}
    <div x-show="showAddDrawer" x-cloak class="fixed inset-0 z-50 flex justify-end bg-slate-900/45" @click.self="showAddDrawer = false" @keydown.escape.window="showAddDrawer = false">
        <div class="flex h-dvh w-full max-w-xl flex-col bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
                <div>
                    <h2 class="text-sm font-bold text-slate-900">Add Candidate to Job</h2>
                    <p class="text-[11px] text-slate-500">Drop any resume to auto-fetch Name, Phone, Email, City, Total Exp, Latest Role & Academics.</p>
                </div>
                <button type="button" @click="showAddDrawer = false" class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
            </div>

            <form method="POST" action="{{ route('candidates.store') }}" enctype="multipart/form-data" x-data="resumeAutofill" data-resume-parse-url="{{ route('candidates.parse-resume') }}" @submit="if (parsingResume) $event.preventDefault()" class="flex flex-1 flex-col space-y-4 overflow-y-auto p-5 text-xs">
                @csrf
                <input type="hidden" name="job_requirement_id" value="{{ $job->id }}">
                <input type="hidden" name="quick_attach_existing" value="1">
                <input type="hidden" name="resume_autofilled" value="0">
                @if(old('quick_attach_existing') && $errors->any())
                    <ul role="alert" class="space-y-1 rounded-lg bg-rose-50 p-3 text-xs text-rose-700">
                        @foreach($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                @endif

                {{-- Awwwards-Style Smart Resume Auto-Fetch Dropzone --}}
                <div @dragover.prevent="dragActive = true"
                     @dragleave.prevent="dragActive = false"
                     @drop.prevent="handleDrop($event)"
                     :class="dragActive ? 'border-emerald-500 bg-emerald-50/80 ring-2 ring-emerald-300/60 scale-[1.01]' : 'border-slate-300 bg-gradient-to-br from-slate-50 via-white to-emerald-50/40 hover:border-emerald-400'"
                     class="rounded-xl border-2 border-dashed p-3.5 transition-all">
                    <label class="flex w-full cursor-pointer flex-col items-center justify-center gap-1.5 text-center">
                        <div class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                            <span x-show="!parsingResume">⚡ Upload Resume (Auto-Fill)</span>
                            <span x-show="parsingResume" x-cloak class="inline-flex items-center gap-1.5">
                                <span class="h-3 w-3 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                                Scanning Resume…
                            </span>
                        </div>
                        <span class="text-[11px] text-slate-500" x-show="!selectedFileName">Drag &amp; drop or click · PDF, DOCX, DOC, RTF, TXT · Works across every layout &amp; font</span>
                        <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800" x-show="selectedFileName" x-cloak x-text="'📄 ' + selectedFileName"></span>
                        <input type="file" name="resume_file" accept=".pdf,.doc,.docx,.rtf,.txt" class="hidden" @change="parseResume($event)">
                    </label>
                    <div role="status" x-show="parseMessage" x-cloak class="mt-2.5 space-y-1.5 rounded-lg border border-emerald-200 bg-emerald-50/90 px-3 py-2 text-[11px] text-emerald-900">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-emerald-800" x-text="parseMessage"></span>
                            <button type="button" @click="refillAllFromLastParse()" class="shrink-0 rounded border border-emerald-300 bg-white px-2 py-0.5 text-[10px] font-bold text-emerald-800 hover:bg-emerald-600 hover:text-white">↻ Refill All</button>
                        </div>
                        <div class="flex flex-wrap gap-1" x-show="detectedBadges.length">
                            <template x-for="badge in detectedBadges" :key="badge">
                                <span class="rounded-full bg-white px-2 py-0.5 text-[10px] font-semibold text-emerald-700 ring-1 ring-emerald-200" x-text="'✓ ' + badge"></span>
                            </template>
                        </div>
                    </div>
                    <p role="status" x-show="parseNotice" x-cloak class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] font-semibold text-amber-800" x-text="parseNotice"></p>
                    <p role="alert" x-show="parseError" x-cloak class="mt-2 rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] font-semibold text-rose-700" x-text="parseError"></p>
                </div>

                {{-- Basic Details --}}
                <div class="border-t border-slate-100 pt-3">
                    <h3 class="mb-2.5 text-xs font-bold uppercase tracking-wider text-slate-500">Basic Details</h3>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Full Name <span class="text-rose-600">*</span></label>
                            <input type="text" name="full_name" value="{{ old('full_name') }}" required placeholder="Auto-filled from resume" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Phone Number <span class="text-rose-600">*</span></label>
                            <input type="tel" name="mobile_number" value="{{ old('mobile_number') }}" required placeholder="Auto-filled from resume" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Email Id</label>
                            <input type="email" name="email" value="{{ old('email') }}" placeholder="Auto-filled from resume" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Current City</label>
                            <x-india-location-input name="current_location" :value="old('current_location', '')" placeholder="Auto-filled city (e.g. Hyderabad, Delhi)..." inputClass="field text-xs" />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Total Experience (yrs)</label>
                            <input type="number" name="total_experience" value="{{ old('total_experience') }}" min="0" max="60" step="0.1" placeholder="Sum of all companies (e.g. 4.0)" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Source</label>
                            <select name="source" class="field text-xs">
                                @foreach(['By Recruiter', 'Naukri', 'Shine', 'LinkedIn', 'Indeed', 'Foundit', 'Reference', 'Walk-in', 'Other'] as $srcOpt)
                                    <option value="{{ $srcOpt }}">{{ $srcOpt }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>

                {{-- Employment History --}}
                <div class="space-y-2 border-t border-slate-100 pt-3">
                    <div class="flex items-center justify-between">
                        <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500">Employment History</h3>
                        <button type="button" @click="addExperience()" class="rounded-md border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">+ Add</button>
                    </div>
                    <template x-for="(exp, eIdx) in experiences" :key="eIdx">
                        <div class="grid grid-cols-1 gap-2 rounded-lg border border-slate-200/80 bg-slate-50/50 p-2.5 sm:grid-cols-2">
                            <div>
                                <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">Company</label>
                                <input type="text" :name="'experiences[' + eIdx + '][company]'" x-model="exp.company" placeholder="Company name" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">Title</label>
                                <input type="text" :name="'experiences[' + eIdx + '][title]'" x-model="exp.title" placeholder="Role / Designation" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">From (Month/Year)</label>
                                <input type="month" :name="'experiences[' + eIdx + '][from]'" x-model="exp.from" class="field text-xs">
                            </div>
                            <div class="flex items-end gap-1.5">
                                <div class="flex-1">
                                    <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">Until <span class="font-normal text-slate-400">(blank = current)</span></label>
                                    <input type="month" :name="'experiences[' + eIdx + '][until]'" x-model="exp.until" class="field text-xs">
                                </div>
                                <button type="button" x-show="experiences.length > 1" @click="removeExperience(eIdx)" class="rounded-lg bg-rose-600 px-2 py-2 text-[11px] font-bold text-white hover:bg-rose-700" title="Remove">✕</button>
                            </div>
                            <div class="sm:col-span-2">
                                <label class="mb-1 block text-xs font-semibold text-slate-600">Work location</label>
                                <input type="text" :name="'experiences[' + eIdx + '][location]'" x-model="exp.location" placeholder="City or work location" class="field text-xs">
                            </div>
                        </div>
                    </template>
                </div>

                {{-- Academic Details (Auto-fetched) --}}
                <div class="space-y-2 border-t border-slate-100 pt-3">
                    <div class="flex items-center justify-between">
                        <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500">Academic Details</h3>
                        <button type="button" @click="addAcademic()" class="rounded-md border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">+ Add</button>
                    </div>
                    <template x-for="(acad, aIdx) in academics" :key="aIdx">
                        <div class="grid grid-cols-1 gap-2 rounded-lg border border-slate-200/80 bg-slate-50/50 p-2.5 sm:grid-cols-12">
                            <div class="sm:col-span-4">
                                <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">Education</label>
                                <input type="text" :name="'academics[' + aIdx + '][education]'" x-model="acad.education" placeholder="e.g. B.Tech / MBA" class="field text-xs">
                            </div>
                            <div class="sm:col-span-5">
                                <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">College / School</label>
                                <input type="text" :name="'academics[' + aIdx + '][college]'" x-model="acad.college" placeholder="University / College" class="field text-xs">
                            </div>
                            <div class="flex items-end gap-1.5 sm:col-span-3">
                                <div class="flex-1">
                                    <label class="mb-0.5 block text-[11px] font-semibold text-slate-600">Passing Year</label>
                                    <input type="text" :name="'academics[' + aIdx + '][passing_year]'" x-model="acad.passing_year" placeholder="2022" class="field text-xs">
                                </div>
                                <button type="button" x-show="academics.length > 1" @click="removeAcademic(aIdx)" class="rounded-lg bg-rose-600 px-2 py-2 text-[11px] font-bold text-white hover:bg-rose-700" title="Remove">✕</button>
                            </div>
                        </div>
                    </template>
                </div>

                <details class="rounded-lg border border-slate-200 p-3">
                    <summary class="cursor-pointer font-semibold text-slate-700">Salary, Skills &amp; other details</summary>
                    <div class="mt-3 grid grid-cols-2 gap-3">
                        @foreach([
                            ['current_ctc', 'Current annual CTC (INR)', 'number', 'any'],
                            ['expected_ctc', 'Expected annual CTC (INR)', 'number', 'any'],
                            ['notice_period_days', 'Notice period (days)', 'number', '1'],
                            ['preferred_location', 'Preferred city', 'text', null],
                            ['alternate_number', 'Alternate phone', 'tel', null],
                            ['relevant_experience', 'Relevant experience (years)', 'number', 'any'],
                            ['linkedin_url', 'LinkedIn profile', 'url', null],
                            ['naukri_url', 'Naukri profile', 'url', null],
                            ['portfolio_url', 'Portfolio', 'url', null],
                            ['skills_csv', 'Skills', 'text', null],
                        ] as [$field, $label, $type, $step])
                            <label class="{{ $field === 'skills_csv' ? 'col-span-2' : '' }}">{{ $label }}
                                <input type="{{ $type }}" name="{{ $field }}" value="{{ old($field) }}" @if($step) min="0" step="{{ $step }}" @endif class="field mt-1 text-xs">
                            </label>
                        @endforeach
                    </div>
                </details>
                @if(class_exists(\App\Services\WhatsAppSchedulingService::class))
                    @includeIf('candidates.partials.whatsapp-schedule')
                @endif
                <button type="submit" :disabled="parsingResume" class="mt-2 w-full rounded-lg bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                    Add Candidate
                </button>
            </form>
        </div>
    </div>

    {{-- Schedule Round Modal (Calendar Date -> Time Slot -> Editable Candidate Email Notification) --}}
    <div x-show="scheduleModal !== null" x-cloak role="dialog" aria-modal="true" aria-label="Schedule Round" @keydown.escape.window="scheduleModal = null" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-3 sm:p-5">
        <template x-if="scheduleModal">
            <div @click.away="scheduleModal = null" class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                    <div>
                        <h3 class="text-base font-bold text-slate-900">Schedule Round</h3>
                        <p class="text-[11px] text-slate-500" x-text="scheduleModal.full_name + ' · {{ addslashes($job->title) }} @ {{ addslashes($job->client?->company_name ?? '') }}'"></p>
                    </div>
                    <button type="button" @click="scheduleModal = null" class="rounded-lg p-1 text-lg font-bold text-rose-600 hover:bg-rose-50" aria-label="Close">✕</button>
                </div>

                <form method="POST" :action="'{{ url('/applications') }}/' + scheduleModal.app_id + '/interviews'" class="flex flex-1 flex-col overflow-hidden text-xs">
                    @csrf
                    <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                        {{-- Comment --}}
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Comment</label>
                            <textarea name="comment" x-model="scheduleModal.comment" rows="2" placeholder="Comment (optional notes for this round)" class="field text-xs"></textarea>
                        </div>

                        {{-- Step 1: Calendar Date -> Step 2: Time Slot --}}
                        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-3">
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-700">1. Schedule Date (Calendar) <span class="text-rose-600">*</span></label>
                                    <input type="date" name="interview_date" x-model="scheduleModal.interview_date" required class="field text-xs">
                                </div>
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-700">2. Schedule Time <span class="text-rose-600">*</span></label>
                                    <input type="time" name="interview_time" x-model="scheduleModal.interview_time" required class="field text-xs">
                                </div>
                            </div>

                            {{-- Quick Time Slot Picker (auto-highlights once calendar date is picked) --}}
                            <div x-show="scheduleModal.interview_date !== ''" x-cloak class="space-y-2 border-t border-slate-200 pt-3">
                                <div class="flex items-center justify-between">
                                    <span class="text-[11px] font-bold text-slate-700">Select Time Slot:</span>
                                    <span class="rounded-full bg-orange-100 px-2.5 py-0.5 text-[11px] font-bold text-orange-700" x-text="'📅 ' + formattedSchedulePreview()"></span>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    <template x-for="slot in scheduleTimeSlots" :key="slot.val">
                                        <button type="button"
                                                @click="scheduleModal.interview_time = slot.val"
                                                class="rounded-lg border px-2.5 py-1.5 text-[11px] font-semibold transition"
                                                :class="scheduleModal.interview_time === slot.val
                                                    ? 'border-orange-500 bg-orange-500 text-white shadow-2xs'
                                                    : 'border-slate-200 bg-white text-slate-700 hover:border-orange-300 hover:bg-orange-50'"
                                                x-text="slot.label"></button>
                                    </template>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 gap-3 border-t border-slate-200 pt-3 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-700">Interview Mode</label>
                                    <select name="mode" x-model="scheduleModal.mode" class="field text-xs">
                                        <option value="video">Virtual / Video Call</option>
                                        <option value="face_to_face">Face to Face / In-Person</option>
                                        <option value="telephonic">Telephonic</option>
                                        <option value="online_assessment">Online Assessment</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-700">Meeting Link / Venue (Optional)</label>
                                    <input type="text" name="meeting_link" x-model="scheduleModal.meeting_link" placeholder="Google Meet / Zoom link or office address" class="field text-xs">
                                </div>
                            </div>
                        </div>

                        {{-- Notify Candidate Toggle + Editable Email Composer --}}
                        <label class="inline-flex cursor-pointer items-center gap-2 font-bold text-slate-800">
                            <input type="hidden" name="notify_candidate" value="0">
                            <input type="checkbox" name="notify_candidate" value="1" x-model="scheduleModal.notify_candidate" class="size-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500">
                            <span>Notify Candidate</span>
                        </label>

                        <div x-show="scheduleModal.notify_candidate" x-cloak class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-[11px] text-slate-600 space-y-1">
                                <div>• <code class="font-mono font-semibold text-violet-700">@{{ candidate_name }}</code> : Use this for adding candidate name in email</div>
                                <div>• <code class="font-mono font-semibold text-violet-700">@{{ schedule_datetime }}</code> : Use this for adding interview schedule date time in email</div>
                            </div>

                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-600">From</label>
                                    <input type="text" value="orbitouch.neetu@gmail.com" readonly class="field cursor-not-allowed bg-slate-100 font-semibold text-slate-700 text-xs">
                                </div>
                                <div>
                                    <label class="mb-1 block font-semibold text-slate-600">To (Candidate Email)</label>
                                    <input type="email" name="to_email" x-model="scheduleModal.email" placeholder="candidate@email.com" class="field text-xs">
                                </div>
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-600">Cc</label>
                                <input type="text" name="cc_emails" x-model="scheduleModal.cc_emails" placeholder="Optional CC email(s), separated by comma" class="field text-xs">
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-600">Subject</label>
                                <input type="text" name="email_subject" x-model="scheduleModal.email_subject" class="field text-xs font-semibold">
                            </div>

                            <div>
                                <label class="mb-1 block font-semibold text-slate-600">Email Message (Editable)</label>
                                <textarea name="email_body" x-model="scheduleModal.email_body" rows="7" class="field text-xs leading-relaxed"></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="border-t border-slate-200 bg-white px-6 py-3.5">
                        <button type="submit" class="w-full rounded-lg border-2 border-orange-500 bg-white px-4 py-2.5 text-sm font-bold text-orange-600 transition hover:bg-orange-500 hover:text-white">
                            Schedule
                        </button>
                    </div>
                </form>
            </div>
        </template>
    </div>

    {{-- Quick Follow-up Reminder Modal (Custom 1st & 2nd Alert Lead Times) --}}
    @if($effUser->hasPermission('tasks.manage'))
        <div x-show="followUpModal !== null"
             x-cloak
             role="dialog"
             aria-modal="true"
             aria-label="Schedule Follow-up Reminder"
             @keydown.escape.window="followUpModal = null"
             class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[1px]">
            <template x-if="followUpModal">
                <div @click.outside="followUpModal = null"
                     class="w-full max-w-lg overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
                    <div class="flex items-center justify-between border-b border-slate-200 bg-amber-50/70 px-5 py-3.5">
                        <div>
                            <h3 class="text-sm font-bold text-slate-900">🔔 Schedule Follow-up Reminder</h3>
                            <p class="mt-0.5 text-[11px] text-slate-600" x-text="followUpModal.full_name + ' · {{ addslashes($job->title) }}'"></p>
                        </div>
                        <button type="button" @click="followUpModal = null" class="rounded-lg p-1 text-slate-500 hover:bg-slate-200">✕</button>
                    </div>
                    <form method="POST" action="{{ route('tasks.store') }}" class="space-y-3.5 p-5 text-xs">
                        @csrf
                        <input type="hidden" name="candidate_id" :value="followUpModal.candidate_id">
                        <input type="hidden" name="candidate_application_id" :value="followUpModal.app_id">
                        <input type="hidden" name="job_requirement_id" value="{{ $job->id }}">
                        <input type="hidden" name="client_id" value="{{ $job->client_id }}">
                        <input type="hidden" name="assigned_to" value="{{ $effUser->id }}">

                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Follow-up Title *</label>
                            <input type="text" name="title" x-model="followUpModal.title" required class="field text-xs">
                        </div>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Follow-up Type *</label>
                                <select name="task_type" x-model="followUpModal.task_type" class="field text-xs">
                                    @foreach(\App\Models\Task::TYPES as $tk => $tl)
                                        <option value="{{ $tk }}">{{ $tl }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Priority</label>
                                <select name="priority" x-model="followUpModal.priority" class="field text-xs">
                                    <option value="critical">Critical</option>
                                    <option value="high">High</option>
                                    <option value="medium">Medium</option>
                                    <option value="low">Low</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Due Date *</label>
                                <input type="date" name="due_date" x-model="followUpModal.due_date" required class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Due Time (IST) *</label>
                                <input type="time" name="due_time" x-model="followUpModal.due_time" required class="field text-xs">
                            </div>
                        </div>

                        <div class="space-y-2.5 rounded-xl border border-indigo-200 bg-indigo-50/60 p-3">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-bold text-indigo-950">🔔 Reminder Alert Timing</span>
                                <span class="text-[10px] font-semibold text-indigo-700">Stops automatically if marked done</span>
                            </div>
                            <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1 block text-[11px] font-semibold text-indigo-900">1st Reminder Before</label>
                                    <select x-model="followUpModal.first_preset" :name="followUpModal.first_preset === 'custom' ? '' : 'reminder_before_minutes'" class="field bg-white text-xs">
                                        @foreach(\App\Services\FollowUpReminderService::firstReminderOptions() as $mins => $label)
                                            <option value="{{ $mins }}">{{ $label }}</option>
                                        @endforeach
                                        <option value="custom">Custom minutes…</option>
                                    </select>
                                    <div x-show="followUpModal.first_preset === 'custom'" x-cloak class="mt-1.5 flex items-center gap-1.5">
                                        <input type="number" min="1" max="1440" x-model="followUpModal.custom_minutes" :name="followUpModal.first_preset === 'custom' ? 'reminder_before_minutes' : ''" class="field w-24 text-xs" placeholder="25">
                                        <span class="text-[10px] text-indigo-800">min before</span>
                                    </div>
                                </div>
                                <div>
                                    <label class="mb-1 block text-[11px] font-semibold text-indigo-900">2nd Reminder (If Pending)</label>
                                    <select name="second_reminder_before_minutes" x-model="followUpModal.second_preset" class="field bg-white text-xs">
                                        @foreach(\App\Services\FollowUpReminderService::secondReminderOptions() as $mins => $label)
                                            <option value="{{ $mins }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Notes <span class="font-normal text-slate-400">(optional)</span></label>
                            <input type="text" name="description" x-model="followUpModal.description" placeholder="What to discuss in this follow-up..." class="field text-xs">
                        </div>

                        <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
                            <button type="button" @click="followUpModal = null" class="btn-secondary text-xs">Cancel</button>
                            <button type="submit" class="rounded-lg bg-violet-600 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-violet-700">Save Follow-up Reminder</button>
                        </div>
                    </form>
                </div>
            </template>
        </div>
    @endif

    {{-- Transfer Candidate Modal (Super Admin & Team Leader Only) --}}
    @if($canTransferCandidate)
        <div x-show="transferModal !== null"
             x-cloak
             @keydown.escape.window="transferModal = null"
             class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[1px]">
            <template x-if="transferModal">
                <div @click.outside="transferModal = null"
                     class="w-full max-w-md overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
                    <div class="flex items-center justify-between border-b border-slate-200 bg-indigo-50/70 px-5 py-3.5">
                        <div>
                            <h3 class="text-sm font-bold text-slate-900">Transfer Candidate</h3>
                            <p class="mt-0.5 text-[11px] text-slate-600" x-text="transferModal.full_name + ' · ' + transferModal.stage_label"></p>
                        </div>
                        <button type="button"
                                @click="transferModal = null"
                                class="flex size-7 items-center justify-center rounded-full bg-white text-slate-500 shadow-2xs hover:bg-slate-100 hover:text-slate-800"
                                title="Close">✕</button>
                    </div>

                    <form method="POST"
                          :action="'{{ url('/applications') }}/' + transferModal.app_id + '/transfer'"
                          class="space-y-4 p-5 text-xs">
                        @csrf

                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-600">
                            Current Owner: <strong class="text-slate-900" x-text="transferModal.recruiter_name"></strong>
                        </div>

                        <div>
                            <label class="mb-1.5 block font-bold text-slate-700">
                                Transfer To <span class="text-rose-600">*</span>
                            </label>
                            <select name="target_user_id"
                                    x-model="transferModal.target_user_id"
                                    required
                                    class="field text-xs">
                                <option value="">Select Recruiter / TL / Admin...</option>
                                @foreach(($transferTargets ?? collect()) as $target)
                                    <option value="{{ $target->id }}"
                                            :disabled="Number(transferModal.recruiter_id) === {{ $target->id }}">
                                        {{ $target->name }} ({{ $target->role?->name ?? 'Team Member' }})
                                    </option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-[10px] text-slate-500">
                                The selected team member will immediately receive access to this job and candidate.
                            </p>
                        </div>

                        <div>
                            <label class="mb-1.5 block font-bold text-slate-700">Transfer Note (Optional)</label>
                            <textarea name="reason"
                                      x-model="transferModal.reason"
                                      rows="2"
                                      placeholder="e.g. Please handle Round 2 interview coordination..."
                                      class="field text-xs"></textarea>
                        </div>

                        <div class="flex items-center justify-end gap-2 border-t border-slate-100 pt-3">
                            <button type="button"
                                    @click="transferModal = null"
                                    class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50">
                                Cancel
                            </button>
                            <button type="submit"
                                    class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-indigo-700">
                                ⇄ Transfer Candidate
                            </button>
                        </div>
                    </form>
                </div>
            </template>
        </div>
    @endif

    {{-- Reusable IntelloHire Edit Candidate Modal (Screenshots 3 & 4) --}}
    @include('candidates.partials.edit-modal')

    {{-- Inline Resume Preview Modal (View without downloading!) --}}
    @include('candidates.partials.resume-viewer-modal')
</div>
@endsection
