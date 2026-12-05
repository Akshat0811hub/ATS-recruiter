<?php

namespace App\Models;

use App\Services\CodeGeneratorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class JobRequirement extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'openings_count' => 'integer',
            'joined_count' => 'integer',
            'remaining_count' => 'integer',
            'required_skills' => 'array',
            'preferred_skills' => 'array',
            'min_experience' => 'decimal:1',
            'max_experience' => 'decimal:1',
            'min_salary' => 'decimal:2',
            'max_salary' => 'decimal:2',
            'max_notice_days' => 'integer',
            'expected_closure_date' => 'date',
            'interview_rounds_count' => 'integer',
            'custom_fields_data' => 'array',
            'approved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (JobRequirement $job) {
            if (empty($job->job_code)) {
                $job->job_code = CodeGeneratorService::next(
                    static::class,
                    'job_code',
                    sprintf('JOB-%s-', now()->format('Y')),
                    4
                );
            }
            $job->remaining_count = max(0, (int) $job->openings_count - (int) ($job->joined_count ?? 0));
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function jdStorage(): BelongsTo
    {
        return $this->belongsTo(StorageRecord::class, 'jd_storage_id');
    }

    public function assignedTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'assigned_team_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(JobAssignment::class);
    }

    public function activeAssignments(): HasMany
    {
        return $this->hasMany(JobAssignment::class)->where('status', 'active');
    }

    public function recruiters(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'job_assignments', 'job_requirement_id', 'recruiter_id')
            ->withPivot(['is_primary', 'daily_sourcing_target', 'submission_target', 'priority', 'status', 'deadline_date', 'internal_instructions'])
            ->withTimestamps();
    }

    public function screeningQuestions(): HasMany
    {
        return $this->hasMany(JobScreeningQuestion::class)->orderBy('sort_order');
    }

    public function interviewRoundDefinitions(): HasMany
    {
        return $this->hasMany(InterviewRoundDefinition::class)->orderBy('round_number');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(CandidateApplication::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(ClientSubmission::class);
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(InterviewRecord::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function joinings(): HasMany
    {
        return $this->hasMany(JoiningRecord::class);
    }

    public function placements(): HasMany
    {
        return $this->hasMany(Placement::class);
    }

    public function recalculateVacancies(): void
    {
        $joinedCount = $this->joinings()
            ->whereIn('status', ['joined', 'placement_completed'])
            ->count();

        $remaining = max(0, $this->openings_count - $joinedCount);

        $newStatus = $this->status;
        if ($remaining === 0 && $this->openings_count > 0) {
            $newStatus = 'successfully_closed';
        } elseif ($joinedCount > 0 && $remaining > 0) {
            $newStatus = 'partially_filled';
        } elseif ($newStatus === 'successfully_closed' && $remaining > 0) {
            $newStatus = 'sourcing_in_progress';
        }

        $this->update([
            'joined_count' => $joinedCount,
            'remaining_count' => $remaining,
            'status' => $newStatus,
            'closed_at' => $remaining === 0 ? ($this->closed_at ?? now()) : null,
        ]);
    }

    /**
     * Parse raw job description text into clean metadata pills & structured heading/bullet sections.
     *
     * @return array{meta: array<string, string>, sections: array<int, array{heading: string, items: array<int, string>, is_bullets: bool}>}
     */
    public function formattedDescription(): array
    {
        $raw = trim((string) ($this->description ?? ''));
        if ($raw === '') {
            return ['meta' => [], 'sections' => []];
        }

        // Decode HTML entities like &amp; or &nbsp; cleanly
        $clean = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $clean);
        $clean = preg_replace('/[ \t]+/', ' ', $clean) ?? $clean;

        // Extract inline top metadata like "Working days- 5 days (9:30am- 5:30 pm)", "Website- www.example.com"
        $meta = [];
        $metaPatterns = [
            'Working Days / Shift' => '/Working\s*days\s*[-:]\s*([^\n]+?)(?=\s+(?:Website|About|Key\s+Responsibilities|Role|Job\s+Summary)\b|\n|$)/i',
            'Website' => '/Website\s*[-:]\s*(https?:\/\/\S+|www\.\S+)/i',
        ];
        foreach ($metaPatterns as $label => $pattern) {
            if (preg_match($pattern, $clean, $m)) {
                $meta[$label] = trim($m[1], " \t\n\r\0\x0B.,;");
            }
        }

        // Strip redundant leading inline header block ("Company Name- ... Location- ... Profile- ... Experience- ... Ctc- ... Website- ...")
        $body = preg_replace(
            '/^(?:Company\s*Name|Location|Profile|Experience|Ctc|Salary|Working\s*days|Website)\s*[-:].*?(?=\b(?:About\s+[A-Z]|Role\s+Overview|Job\s+Summary|Job\s+Description|Key\s+Responsibilities|Responsibilities|Preferred\s+Profile)\b)/is',
            '',
            $clean
        ) ?? $clean;
        $body = trim($body);
        if ($body === '') {
            $body = $clean;
        }

        // Insert section markers before standard JD headings
        $headingPattern = '/(?<!\w)(About\s+(?:the\s+)?[A-Za-z0-9 &\/]{2,35}|Company\s+Overview|Job\s+Summary|Role\s+Overview|Job\s+Description|Key\s+Responsibilities|Roles?\s*(?:&|and)\s*Responsibilities|Responsibilities|Preferred\s+Profile|Candidate\s+Profile|Required\s+Skills|Skills\s*(?:&|and)\s*Qualifications|Qualifications|Requirements|Eligibility|What\s+We\s+Offer|Perks\s*(?:&|and)\s*Benefits|Benefits)\s*[:\-]?\s+/i';
        $marked = preg_replace($headingPattern, "\n###SECTION###$1###BODY###", $body) ?? $body;

        $chunks = explode('###SECTION###', $marked);
        $sections = [];

        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }

            if (str_contains($chunk, '###BODY###')) {
                [$heading, $content] = explode('###BODY###', $chunk, 2);
                $heading = trim($heading, " \t\n\r\0\x0B:-");
                $content = trim($content);
            } else {
                $heading = 'Role Overview';
                $content = $chunk;
            }

            if ($content === '') {
                continue;
            }

            $isBulletSection = (bool) preg_match('/responsibilit|profile|skill|qualif|require|eligib|benefit|perk|offer/i', $heading);

            // Split by explicit newlines/bullets first; if it's a single dense paragraph in a bullet section, split by sentences
            $lines = array_values(array_filter(array_map(
                fn ($l) => trim(ltrim($l, "•-*–— \t")),
                preg_split('/\n+/', $content) ?: []
            )));

            if ($isBulletSection && count($lines) <= 2) {
                $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9])/', implode(' ', $lines)) ?: $lines;
                $lines = array_values(array_filter(array_map(fn ($s) => trim($s, " \t\n\r\0\x0B."), $sentences), fn ($s) => mb_strlen($s) > 3));
            }

            $sections[] = [
                'heading' => $heading,
                'items' => $lines,
                'is_bullets' => $isBulletSection && count($lines) > 1,
            ];
        }

        return [
            'meta' => $meta,
            'sections' => $sections,
        ];
    }
}
