<section x-data="adminAssistant"
         data-preview-url="{{ route('admin.assistant.preview') }}"
         data-confirm-url="{{ route('admin.assistant.confirm') }}"
         data-store-url="{{ route('candidates.store') }}"
         class="mx-auto max-w-6xl space-y-5">
    @unless($embedded ?? false)
    <header class="rounded-2xl border border-violet-200 bg-gradient-to-br from-violet-950 via-violet-900 to-indigo-800 px-5 py-6 text-white sm:px-8">
        <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">ATS Assistant</h1>
        <p class="mt-2 max-w-2xl text-sm text-violet-100">Upload a résumé, find matching jobs, or move a candidate to a pipeline stage.</p>
    </header>
    @endunless

    <div class="grid min-w-0 gap-5 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-4">
            <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900 sm:p-5">
                <div class="mb-4 flex flex-wrap gap-2">
                    <button type="button" @click="ask('Today’s interviews')" :disabled="busy" class="btn-secondary text-xs">Today’s interviews</button>
                    <button type="button" @click="ask('System health')" :disabled="busy" class="btn-secondary text-xs">System health</button>
                </div>
                <form @submit.prevent="ask()" class="space-y-3">
                    <label for="assistant-message" class="block text-sm font-semibold">Message</label>
                    <textarea id="assistant-message" x-model="message" class="field min-h-20 w-full" maxlength="700"
                              placeholder="Add this candidate to JOB-2026-0020 in Round 2"></textarea>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <label class="min-w-0 text-sm font-semibold">
                            <span class="block">Attach résumé</span>
                            <input type="file" x-ref="resume" @change="attach($event)" :disabled="busy" name="resume_file"
                                   accept=".pdf,.doc,.docx,.rtf,.txt" class="mt-1 block max-w-full text-xs file:mr-2 file:rounded-md file:border-0 file:bg-violet-100 file:px-2.5 file:py-1.5 file:font-semibold file:text-violet-900">
                        </label>
                        <button type="submit" class="btn-primary" :disabled="busy || (!message.trim() && !file)">
                            <span x-text="busy ? 'Working…' : 'Send'"></span>
                        </button>
                    </div>
                </form>
            </div>

            <p x-show="error" x-cloak role="alert" x-text="error" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900"></p>

            <div x-show="history.length" x-cloak role="log" aria-label="Assistant conversation" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <template x-for="(entry, index) in history" :key="index">
                    <div class="space-y-2 text-sm">
                        <p x-text="entry.question" class="ml-auto w-fit max-w-[92%] whitespace-pre-wrap break-words rounded-xl bg-violet-100 px-3 py-2 text-violet-950"></p>
                        <p x-text="entry.answer" class="mr-auto w-fit max-w-[92%] rounded-xl bg-slate-100 px-3 py-2 text-slate-800 dark:bg-slate-800 dark:text-slate-100"></p>
                    </div>
                </template>
            </div>

            <template x-if="result?.records?.length">
                <div class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white dark:divide-slate-700 dark:border-slate-700 dark:bg-slate-900">
                    <template x-for="record in result.records" :key="record.url + record.title + record.details">
                        <a :href="record.url" class="block p-3 hover:bg-violet-50 dark:hover:bg-slate-800">
                            <span class="block font-semibold" x-text="record.title"></span>
                            <span class="text-xs text-slate-600 dark:text-slate-300" x-text="record.details"></span>
                        </a>
                    </template>
                </div>
            </template>

            <template x-if="result?.health">
                <div class="rounded-xl border border-slate-200 bg-white p-4 text-sm dark:border-slate-700 dark:bg-slate-900">
                    <h2 class="font-semibold">System health check</h2>
                    <p class="mt-2" x-text="result.health.queued_jobs + ' queued · ' + result.health.failed_jobs + ' failed · ' + result.health.storage_percent + '% storage used'"></p>
                    <p class="mt-1 text-xs" x-text="result.health.last_backup ? 'Last backup ' + result.health.last_backup : 'No successful backup recorded'"></p>
                    <ul class="mt-3 list-disc space-y-1 pl-4">
                        <template x-for="issue in Object.values(result.health.issues)" :key="issue">
                            <li x-text="issue"></li>
                        </template>
                    </ul>
                </div>
            </template>

            <template x-if="result?.profile">
                <section class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="font-semibold">Candidate details</h2>
                        <span class="text-xs text-slate-500 dark:text-slate-300" x-text="profile.experiences.length + ' employment entries · ' + profile.academics.length + ' academic entries'"></span>
                    </div>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <label class="text-xs font-semibold">Full name<input x-model="profile.full_name" class="field mt-1" maxlength="180"></label>
                        <label class="text-xs font-semibold">Mobile number<input type="tel" x-model="profile.mobile_number" class="field mt-1" maxlength="40"></label>
                        <label class="text-xs font-semibold">Email<input type="email" x-model="profile.email" class="field mt-1" maxlength="180"></label>
                        <label class="text-xs font-semibold">Current city<input x-model="profile.current_location" class="field mt-1" maxlength="150"></label>
                        <label class="text-xs font-semibold">Total experience (years)<input type="number" min="0" max="60" step="0.1" x-model="profile.total_experience" class="field mt-1"></label>
                        <label class="text-xs font-semibold">Skills<input x-model="profile.skills_csv" class="field mt-1"></label>
                    </div>
                    <details class="mt-4 rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                        <summary class="cursor-pointer text-xs font-semibold">More candidate details</summary>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <label class="text-xs font-semibold">Alternate phone<input type="tel" x-model="profile.alternate_number" class="field mt-1" maxlength="40"></label>
                            <label class="text-xs font-semibold">Preferred location<input x-model="profile.preferred_location" class="field mt-1" maxlength="180"></label>
                            <label class="text-xs font-semibold">Current annual CTC (INR)<input type="number" min="0" x-model="profile.current_ctc" class="field mt-1"></label>
                            <label class="text-xs font-semibold">Expected annual CTC (INR)<input type="number" min="0" x-model="profile.expected_ctc" class="field mt-1"></label>
                            <label class="text-xs font-semibold">Notice period (days)<input type="number" min="0" max="365" x-model="profile.notice_period_days" class="field mt-1"></label>
                        </div>
                        <ul x-show="profile.experiences.length" class="mt-3 space-y-1 border-t border-slate-200 pt-3 text-xs dark:border-slate-700">
                            <template x-for="(role, index) in profile.experiences" :key="index">
                                <li x-text="[role.company, role.title, role.location, [role.from, role.until].filter(Boolean).join(' to ')].filter(Boolean).join(' · ')"></li>
                            </template>
                        </ul>
                        <ul x-show="profile.academics.length" class="mt-3 space-y-1 border-t border-slate-200 pt-3 text-xs dark:border-slate-700">
                            <template x-for="(education, index) in profile.academics" :key="index">
                                <li x-text="[education.education, education.college, education.passing_year].filter(Boolean).join(' · ')"></li>
                            </template>
                        </ul>
                    </details>
                </section>
            </template>

            <template x-if="result?.matches?.length">
                <section class="space-y-2">
                    <h2 class="text-sm font-semibold">Matching open jobs</h2>
                    <template x-for="job in result.matches" :key="job.id">
                        <article class="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                            <div class="min-w-0">
                                <a :href="job.url" class="font-semibold text-violet-700 hover:underline dark:text-violet-300" x-text="job.title"></a>
                                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-300" x-text="[job.code, job.client, job.location].filter(Boolean).join(' · ')"></p>
                                <ul class="mt-2 space-y-1 text-xs text-slate-700 dark:text-slate-200">
                                    <template x-for="item in job.evidence" :key="item"><li x-text="item"></li></template>
                                    <template x-for="item in job.gaps" :key="item"><li class="text-amber-800 dark:text-amber-300" x-text="item"></li></template>
                                </ul>
                            </div>
                            <button type="button" class="btn-secondary text-xs" @click="chooseJob(job.id)" :disabled="busy">Choose job</button>
                        </article>
                    </template>
                </section>
            </template>

            <template x-if="result?.candidates?.length">
                <section class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                    <h2 class="text-sm font-semibold">Existing candidates</h2>
                    <div class="mt-2 divide-y divide-slate-100 dark:divide-slate-700">
                        <template x-for="person in result.candidates" :key="person.id">
                            <div class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                <a :href="person.url" x-text="person.name + ' · ' + person.code" class="font-semibold hover:underline"></a>
                                <button type="button" class="btn-secondary text-xs" @click="chooseCandidate(person.id)" :disabled="busy">Use profile</button>
                            </div>
                        </template>
                    </div>
                </section>
            </template>

            <div x-show="file || candidateId || result?.job || result?.candidates?.length" x-cloak
                 class="space-y-3 rounded-xl border border-violet-200 bg-white p-4 dark:border-violet-900 dark:bg-slate-900">
                <h2 class="font-semibold">Candidate placement</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-xs font-semibold">Open job
                        <select x-model="jobId" @change="invalidateDraft()" class="field mt-1">
                            <option value="">Select a job</option>
                            @foreach($jobs as $job)
                                <option value="{{ $job->id }}">{{ $job->job_code }} · {{ $job->title }}</option>
                            @endforeach
                            <template x-if="result?.job && !@js($jobs->modelKeys()).includes(result.job.id)">
                                <option :value="String(result.job.id)" x-text="result.job.code + ' · ' + result.job.title"></option>
                            </template>
                        </select>
                    </label>
                    <label class="text-xs font-semibold">Pipeline stage
                        <select x-model="stage" @change="invalidateDraft()" class="field mt-1">
                            <option value="">Candidate Leads</option>
                            @foreach($stages as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <template x-if="result?.draft">
                    <div class="rounded-lg bg-violet-50 p-3 text-sm text-violet-950" aria-live="polite">
                        <p class="font-semibold" x-text="(result.draft.candidate || profile.full_name || 'New candidate') + ' → ' + result.draft.stage"></p>
                        <p x-text="result.draft.job"></p>
                        <p class="mt-1 text-xs" x-show="result.draft.previous_stage" x-text="'Current application stage: ' + result.draft.previous_stage"></p>
                        <p class="mt-1 text-xs">This changes the pipeline placement. Interview dates are set in the job tracker.</p>
                    </div>
                </template>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn-secondary" @click="ask('', true)" :disabled="busy || !jobId">Review placement</button>
                    <button type="button" class="btn-primary" x-show="result?.draft" @click="confirm()" :disabled="busy">Confirm placement</button>
                </div>
            </div>

            <template x-if="done">
                <div role="status" class="flex flex-wrap gap-4 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-950">
                    <a :href="done.job_url" class="underline">Open job tracker</a>
                    <a :href="done.candidate_url" class="underline">Open candidate profile</a>
                </div>
            </template>
        </div>

        <aside class="space-y-4">
            <section class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <h2 class="font-semibold">System health</h2>
                <dl class="mt-3 space-y-2 text-xs">
                    <div class="flex justify-between gap-2"><dt>Failed jobs</dt><dd class="font-bold">{{ $health['failed_jobs'] }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Queued jobs</dt><dd class="font-bold">{{ $health['queued_jobs'] }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Storage used</dt><dd class="font-bold">{{ $health['storage_percent'] }}%</dd></div>
                </dl>
                <p class="mt-3 text-xs text-slate-500 dark:text-slate-300">{{ $health['last_check'] ? 'Last scheduled check '.$health['last_check'] : 'Scheduled health check pending' }}</p>
                @foreach($health['issues'] as $issue)
                    <p class="mt-2 rounded-md bg-amber-50 p-2 text-xs text-amber-950">{{ $issue }}</p>
                @endforeach
                <a href="{{ route('admin.system-health') }}" class="mt-3 inline-block text-xs font-semibold text-violet-700 hover:underline dark:text-violet-300">View system health</a>
            </section>
            <section class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <h2 class="font-semibold">Recent activity</h2>
                <div class="mt-3 divide-y divide-slate-100 dark:divide-slate-700">
                    @forelse($actions as $action)
                        <div class="py-2 text-xs">
                            <p>{{ $action['description'] }}</p>
                            <time class="text-slate-500 dark:text-slate-300">{{ $action['time'] }}</time>
                        </div>
                    @empty
                        <p class="text-xs text-slate-500 dark:text-slate-300">No assistant activity yet.</p>
                    @endforelse
                </div>
                <a href="{{ route('admin.audit-logs') }}" class="mt-3 inline-block text-xs font-semibold text-violet-700 hover:underline dark:text-violet-300">Open audit trail</a>
            </section>
        </aside>
    </div>
</section>
