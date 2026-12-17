<?php

namespace App\Models;

use App\Services\CodeGeneratorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Candidate extends Model
{
    use SoftDeletes;

    public const EDIT_PROFILE_MANDATORY_SETTING_KEY = 'candidate_edit_mandatory_fields';

    protected $guarded = ['id'];

    /**
     * Default mandatory field configuration for the Edit Candidate Profile modal.
     *
     * @return array<string, bool>
     */
    public static function editProfileDefaultMandatoryFields(): array
    {
        return [
            'full_name' => true,
            'mobile_number' => true,
            'email' => true,
            'current_location' => true,
            'preferred_location' => true,
            'total_experience' => true,
            'relevant_experience' => true,
            'notice_period_days' => true,
            'currency' => true,
            'pay_duration' => true,
            'current_ctc_lakhs' => true,
            'hike_percent' => true,
            'expected_ctc_lakhs' => true,
            'skills_csv' => false,
            'may_also_know' => false,
            'labels' => false,
            'exp_company' => true,
            'exp_title' => true,
            'exp_from' => true,
            'exp_until' => false,
            'exp_location' => false,
            'acad_education' => true,
            'acad_college' => true,
            'acad_passing_year' => true,
            'offer_in_hand' => false,
            'alternate_number' => false,
            'naukri_url' => false,
            'linkedin_url' => false,
            'portfolio_url' => false,
            'source' => false,
            'last_working_date' => false,
            'gender' => false,
            'age' => false,
        ];
    }

    /**
     * Active mandatory field configuration shared across all recruiters and enforced server-side.
     *
     * @return array<string, bool>
     */
    public static function editProfileMandatoryFields(): array
    {
        $defaults = static::editProfileDefaultMandatoryFields();
        $saved = SystemSetting::getValue(static::EDIT_PROFILE_MANDATORY_SETTING_KEY, []);

        if (! is_array($saved)) {
            return $defaults;
        }

        $merged = $defaults;
        foreach ($defaults as $key => $defaultVal) {
            if (array_key_exists($key, $saved)) {
                $merged[$key] = filter_var($saved[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        // Primary database identifiers remain always required.
        $merged['full_name'] = true;
        $merged['mobile_number'] = true;

        return $merged;
    }

    protected function casts(): array
    {
        return [
            'total_experience' => 'decimal:1',
            'relevant_experience' => 'decimal:1',
            'current_ctc' => 'decimal:2',
            'expected_ctc' => 'decimal:2',
            'notice_period_days' => 'integer',
            'is_serving_notice' => 'boolean',
            'last_working_date' => 'date',
            'tags' => 'array',
            'consent_recorded_at' => 'datetime',
            'last_contacted_at' => 'datetime',
            'next_follow_up_at' => 'datetime',
            'custom_fields_data' => 'array',
        ];
    }

    public static function normalizePhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) > 10 && str_starts_with($digits, '91')) {
            $digits = substr($digits, -10);
        } elseif (strlen($digits) > 10 && str_starts_with($digits, '0')) {
            $digits = ltrim($digits, '0');
        }

        return $digits ?: null;
    }

    public static function normalizeEmail(?string $email): ?string
    {
        if (! $email) {
            return null;
        }

        return strtolower(trim($email)) ?: null;
    }

    protected static function booted(): void
    {
        static::creating(function (Candidate $candidate) {
            if (empty($candidate->candidate_code)) {
                $candidate->candidate_code = CodeGeneratorService::next(
                    static::class,
                    'candidate_code',
                    sprintf('CND-%s-', now()->format('Y')),
                    4
                );
            }
            $candidate->normalized_mobile = static::normalizePhone($candidate->mobile_number) ?? $candidate->mobile_number;
            $candidate->normalized_alternate = static::normalizePhone($candidate->alternate_number);
            $candidate->normalized_email = static::normalizeEmail($candidate->email);
            if (! array_key_exists('relevant_experience', $candidate->getAttributes())) {
                $candidate->relevant_experience = $candidate->total_experience ?? 0;
            }
            $candidate->consent_status = $candidate->consent_status ?: 'pending';
            if ($candidate->consent_status === 'granted' && empty($candidate->consent_recorded_at)) {
                $candidate->consent_recorded_at = now();
            } elseif ($candidate->consent_status !== 'granted') {
                $candidate->consent_recorded_at = null;
            }
        });

        static::updating(function (Candidate $candidate) {
            $candidate->normalized_mobile = static::normalizePhone($candidate->mobile_number) ?? $candidate->mobile_number;
            $candidate->normalized_alternate = static::normalizePhone($candidate->alternate_number);
            $candidate->normalized_email = static::normalizeEmail($candidate->email);
            $candidate->consent_status = $candidate->consent_status ?: 'pending';
            if ($candidate->isDirty('consent_status')) {
                $candidate->consent_recorded_at = $candidate->consent_status === 'granted'
                    ? ($candidate->consent_recorded_at ?? now())
                    : null;
            }
        });
    }

    public function assignedRecruiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_recruiter_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CandidateContact::class);
    }

    public function skills(): HasMany
    {
        return $this->hasMany(CandidateSkill::class);
    }

    public function resumeVersions(): HasMany
    {
        return $this->hasMany(ResumeVersion::class)->orderByDesc('version_number');
    }

    public function primaryResume(): HasOne
    {
        return $this->hasOne(ResumeVersion::class)->where('is_primary', true)->latestOfMany('version_number');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CandidateDocument::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CandidateNote::class)->latest();
    }

    public function applications(): HasMany
    {
        return $this->hasMany(CandidateApplication::class)->latest();
    }

    public function callLogs(): HasMany
    {
        return $this->hasMany(CallLog::class)->orderByDesc('called_at');
    }

    public function clientSubmissions(): HasMany
    {
        return $this->hasMany(ClientSubmission::class)->latest();
    }

    public function interviewRecords(): HasMany
    {
        return $this->hasMany(InterviewRecord::class)->orderBy('round_number');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class)->latest();
    }

    public function joiningRecords(): HasMany
    {
        return $this->hasMany(JoiningRecord::class)->latest();
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->orderBy('due_date');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class, 'subject_id')
            ->where('subject_type', self::class)
            ->orderByDesc('created_at');
    }
}
