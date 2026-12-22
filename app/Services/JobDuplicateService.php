<?php

namespace App\Services;

use App\Models\Client;
use App\Models\JobRequirement;
use Illuminate\Support\Collection;

class JobDuplicateService
{
    public const INACTIVE_STATUSES = ['successfully_closed', 'cancelled'];

    /**
     * Common filler words excluded when comparing job title keywords.
     *
     * @var list<string>
     */
    private const STOP_WORDS = [
        'a', 'an', 'the', 'for', 'in', 'at', 'of', 'and', 'or', 'to', 'with', 'on', 'by', 'as', 'role', 'position', 'job', 'opening', 'hiring', 'urgent', 'required',
    ];

    /**
     * Find existing job openings that match the same client and same/similar job title.
     * Intentionally searches across ALL openings in the ATS (not scoped to one recruiter)
     * so nobody accidentally creates a duplicate of an opening created by another colleague.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function findDuplicates(
        ?int $clientId = null,
        ?string $clientName = null,
        ?string $title = null,
        ?string $location = null,
        ?int $excludeJobId = null
    ): Collection {
        $normalizedTitle = self::normalizeText($title);
        $titleTokens = self::extractTokens($title);
        $normalizedLocation = self::normalizeText($location);

        if ($normalizedTitle === '' || mb_strlen($normalizedTitle) < 2) {
            return collect();
        }

        $matchedClientIds = $this->resolveCandidateClientIds($clientId, $clientName);
        if ($matchedClientIds === []) {
            return collect();
        }

        $existingJobs = JobRequirement::query()
            ->with([
                'client:id,company_name',
                'creator:id,name',
                'activeAssignments.recruiter:id,name',
            ])
            ->whereIn('client_id', $matchedClientIds)
            ->when($excludeJobId, fn ($q) => $q->where('id', '!=', $excludeJobId))
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        $matches = collect();

        foreach ($existingJobs as $job) {
            $jobNormTitle = self::normalizeText($job->title);
            if ($jobNormTitle === '') {
                continue;
            }

            $jobTokens = self::extractTokens($job->title);
            $jobNormLoc = self::normalizeText($job->location);
            $sameLocation = $normalizedLocation !== '' && $jobNormLoc !== ''
                && ($normalizedLocation === $jobNormLoc
                    || str_contains($jobNormLoc, $normalizedLocation)
                    || str_contains($normalizedLocation, $jobNormLoc));

            $overlapRatio = $this->tokenOverlapRatio($titleTokens, $jobTokens);
            $isExactTitle = $jobNormTitle === $normalizedTitle;
            $isSubstringTitle = mb_strlen($normalizedTitle) >= 4
                && mb_strlen($jobNormTitle) >= 4
                && (str_contains($jobNormTitle, $normalizedTitle) || str_contains($normalizedTitle, $jobNormTitle));

            $matchLevel = null;
            $matchReason = null;
            $score = 0;

            if ($isExactTitle) {
                $matchLevel = 'exact';
                $matchReason = $sameLocation
                    ? 'Exact same Client, Job Title & Location'
                    : 'Exact same Client & Job Title';
                $score = $sameLocation ? 100 : 95;
            } elseif ($overlapRatio >= 0.85 && count($titleTokens) >= 2 && count($jobTokens) >= 2) {
                $matchLevel = 'exact';
                $matchReason = $sameLocation
                    ? 'Almost identical Job Title & Location for this Client'
                    : 'Almost identical Job Title for this Client';
                $score = $sameLocation ? 92 : 88;
            } elseif ($isSubstringTitle || ($overlapRatio >= 0.5 && count($titleTokens) >= 2)) {
                $matchLevel = 'similar';
                $matchReason = $sameLocation
                    ? 'Similar Job Title & Location already exists for this Client'
                    : 'Similar Job Title already exists for this Client';
                $score = $sameLocation ? 75 : 65;
            }

            if ($matchLevel === null) {
                continue;
            }

            $isActive = ! in_array($job->status, self::INACTIVE_STATUSES, true);
            $assignedNames = $job->activeAssignments
                ->map(fn ($a) => $a->recruiter?->name)
                ->filter()
                ->values()
                ->all();

            $canOpen = RecruitmentAccess::allows($job);

            $matches->push([
                'id' => $job->id,
                'job_code' => $job->job_code,
                'title' => $job->title,
                'client_id' => $job->client_id,
                'client_name' => $job->client?->company_name ?? 'Client',
                'location' => $job->location ?: 'Not specified',
                'work_mode' => ucfirst((string) ($job->work_mode ?: 'onsite')),
                'openings_count' => (int) $job->openings_count,
                'remaining_count' => (int) $job->remaining_count,
                'status' => $job->status,
                'status_label' => ucwords(str_replace('_', ' ', (string) $job->status)),
                'is_active' => $isActive,
                'created_by_name' => $job->creator?->name ?? 'Team Member',
                'created_at_label' => $job->created_at?->timezone('Asia/Kolkata')->format('d M Y, g:i A') ?? '',
                'assigned_recruiters' => $assignedNames,
                'match_level' => $matchLevel,
                'match_reason' => $matchReason,
                'score' => $score + ($isActive ? 10 : 0),
                'can_open' => $canOpen,
                'open_url' => $canOpen ? route('jobs.show', $job) : null,
            ]);
        }

        return $matches
            ->sortByDesc('score')
            ->take(8)
            ->values();
    }

    /**
     * Find groups of active duplicate job openings across the provided jobs collection
     * (same client_id + normalized title) for the Manage Job Openings tracker banner.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function findActiveDuplicateGroups(): Collection
    {
        $activeJobs = RecruitmentAccess::query(JobRequirement::class)
            ->with(['client:id,company_name', 'creator:id,name'])
            ->whereNotIn('status', array_merge(self::INACTIVE_STATUSES, ['on_hold']))
            ->orderByDesc('id')
            ->get(['id', 'job_code', 'client_id', 'title', 'location', 'status', 'openings_count', 'created_by', 'created_at']);

        return $activeJobs
            ->groupBy(fn (JobRequirement $job): string => $job->client_id.'|'.self::normalizeText($job->title))
            ->filter(fn (Collection $group): bool => $group->count() > 1)
            ->map(function (Collection $group): array {
                $first = $group->first();

                return [
                    'client_name' => $first->client?->company_name ?? 'Client',
                    'title' => $first->title,
                    'count' => $group->count(),
                    'jobs' => $group->map(fn (JobRequirement $j): array => [
                        'id' => $j->id,
                        'job_code' => $j->job_code,
                        'title' => $j->title,
                        'location' => $j->location ?: 'N/A',
                        'created_by' => $j->creator?->name ?? 'Team',
                        'created_at' => $j->created_at?->timezone('Asia/Kolkata')->format('d M Y') ?? '',
                        'url' => route('jobs.show', $j),
                    ])->values()->all(),
                ];
            })
            ->values();
    }

    /**
     * Check if a client company name being typed already exists in the clients table.
     *
     * @return array<string, mixed>|null
     */
    public function findMatchingClientByName(?string $clientName): ?array
    {
        $norm = self::normalizeText($clientName);
        if ($norm === '' || mb_strlen($norm) < 2) {
            return null;
        }

        $clients = Client::query()->get(['id', 'client_code', 'company_name', 'city']);
        foreach ($clients as $client) {
            if (self::normalizeText($client->company_name) === $norm) {
                return [
                    'id' => $client->id,
                    'client_code' => $client->client_code,
                    'company_name' => $client->company_name,
                    'city' => $client->city,
                ];
            }
        }

        return null;
    }

    public static function normalizeText(?string $value): string
    {
        $text = mb_strtolower(trim((string) $value));
        $text = preg_replace('/[^a-z0-9\s]+/u', ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return trim($text);
    }

    /**
     * @return list<string>
     */
    public static function extractTokens(?string $value): array
    {
        $norm = self::normalizeText($value);
        if ($norm === '') {
            return [];
        }

        $tokens = array_filter(
            explode(' ', $norm),
            fn (string $token): bool => $token !== '' && ! in_array($token, self::STOP_WORDS, true)
        );

        return array_values(array_unique($tokens));
    }

    /**
     * @param  list<string>  $tokensA
     * @param  list<string>  $tokensB
     */
    private function tokenOverlapRatio(array $tokensA, array $tokensB): float
    {
        if ($tokensA === [] || $tokensB === []) {
            return 0.0;
        }

        $intersection = array_intersect($tokensA, $tokensB);
        $union = array_unique(array_merge($tokensA, $tokensB));

        return count($union) > 0 ? count($intersection) / count($union) : 0.0;
    }

    /**
     * @return list<int>
     */
    private function resolveCandidateClientIds(?int $clientId, ?string $clientName): array
    {
        $ids = [];

        if ($clientId && $clientId > 0) {
            $ids[] = $clientId;
        }

        $normName = self::normalizeText($clientName);
        if ($normName !== '' && mb_strlen($normName) >= 2) {
            $clients = Client::query()->get(['id', 'company_name']);
            foreach ($clients as $client) {
                $existingNorm = self::normalizeText($client->company_name);
                if ($existingNorm === $normName
                    || (mb_strlen($normName) >= 4 && mb_strlen($existingNorm) >= 4
                        && (str_contains($existingNorm, $normName) || str_contains($normName, $existingNorm)))
                ) {
                    $ids[] = (int) $client->id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
