<section x-data="adminAssistant"
         data-preview-url="{{ route('admin.assistant.preview') }}"
         data-confirm-url="{{ route('admin.assistant.confirm') }}"
         data-run-check-url="{{ route('admin.assistant.run-check') }}"
         data-store-url="{{ route('candidates.store') }}"
         data-open-brief="{{ $openBrief ? '1' : '0' }}"
         data-open-check="{{ ($openCheck ?? false) ? '1' : '0' }}"
         class="mx-auto max-w-6xl space-y-4">
    @unless($embedded ?? false)
        <h1 class="text-2xl font-bold tracking-tight">ATS Assistant</h1>
    @endunless

    <div class="grid min-w-0 gap-4 lg:grid-cols-[minmax(0,1fr)_19rem]">
        <div class="min-w-0 space-y-4">
            <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
                <header class="flex flex-wrap items-center justify-between gap-3 bg-gradient-to-br from-[#27115b] via-violet-900 to-indigo-800 px-4 py-4 text-white sm:px-6">
                    <div>
                        <h2 class="text-lg font-semibold tracking-tight">What should we check?</h2>
                        <p class="mt-1 text-xs text-violet-100">Ask in English or Hinglish, attach a résumé, or run a non-disruptive 10-point ATS check.</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button" @click="runFullCheck()" :disabled="busy"
                                class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-violet-900 shadow-sm hover:bg-violet-50 disabled:opacity-60">
                            <span x-text="busy ? 'Checking…' : '🔍 Run Full ATS Check'"></span>
                        </button>
                        <span class="shrink-0 rounded-full bg-white/15 px-2.5 py-1 text-xs font-medium">Super Admin</span>
                    </div>
                </header>

                <div x-ref="conversation" role="log" aria-label="Assistant conversation" aria-live="polite"
                     class="max-h-[46dvh] space-y-4 overflow-y-auto overscroll-contain bg-slate-50/70 px-4 py-4 dark:bg-slate-950/40 sm:px-6">
                    <p x-show="!history.length && !busy" class="max-w-lg text-sm leading-relaxed text-slate-700 dark:text-slate-200">I can check interview schedules, find open jobs, review follow-ups and help place candidates. What’s on your list?</p>
                    <template x-for="entry in history" :key="entry.id">
                        <div class="min-w-0 space-y-2.5 text-sm">
                            <p x-text="entry.question" class="ml-auto w-fit max-w-[92%] whitespace-pre-wrap break-words rounded-2xl rounded-br-sm bg-violet-100 px-3.5 py-2.5 text-violet-950 dark:bg-violet-950 dark:text-violet-100"></p>
                            <div class="w-fit max-w-full space-y-3 rounded-2xl rounded-tl-sm border border-slate-200 bg-white p-3.5 text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
                                <p class="whitespace-pre-line break-words leading-relaxed" x-text="entry.reply.message"></p>
                                <template x-if="entry.reply.metrics?.length">
                                    <div class="grid gap-2 sm:grid-cols-2">
                                        <template x-for="metric in entry.reply.metrics" :key="metric.label">
                                            <a :href="metric.url" class="min-w-0 rounded-lg border border-slate-200 px-3 py-2 hover:border-violet-400 dark:border-slate-700">
                                                <span x-text="metric.label" class="block text-xs text-slate-600 dark:text-slate-300"></span>
                                                <span x-text="metric.value" class="block text-lg font-semibold tabular-nums text-violet-800 dark:text-violet-300"></span>
                                            </a>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="entry.reply.records?.length">
                                    <div class="divide-y divide-slate-200 overflow-hidden rounded-lg border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                        <template x-for="(record, i) in entry.reply.records" :key="i">
                                            <a :href="record.url" class="block break-words px-3 py-2 hover:bg-violet-50 dark:hover:bg-slate-800">
                                                <span class="block font-semibold" x-text="record.title"></span>
                                                <span class="text-xs text-slate-600 dark:text-slate-300" x-text="record.details"></span>
                                            </a>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="entry.reply.health">
                                    <div class="space-y-2.5 text-xs">
                                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 dark:border-slate-700 dark:bg-slate-800/70">
                                            <span class="font-semibold"
                                                  :class="(entry.reply.health.attention_count || 0) === 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-800 dark:text-amber-300'"
                                                  x-text="(entry.reply.health.passed_count ?? 0) + '/' + (entry.reply.health.total_checks ?? 10) + ' Checks Passed'"></span>
                                            <span class="text-[11px] text-slate-500 dark:text-slate-300"
                                                  x-text="entry.reply.health.checked_at_ist || (entry.reply.health.queued_jobs + ' queued · ' + entry.reply.health.failed_jobs + ' failed · ' + entry.reply.health.storage_percent + '% storage')"></span>
                                        </div>
                                        <template x-if="entry.reply.health.checks?.length">
                                            <div class="grid gap-1.5 sm:grid-cols-2">
                                                <template x-for="chk in entry.reply.health.checks" :key="chk.id">
                                                    <a :href="chk.url"
                                                       class="flex items-start justify-between gap-2 rounded-lg border px-2.5 py-2 transition hover:border-violet-400"
                                                       :class="chk.status === 'pass'
                                                           ? 'border-emerald-200 bg-emerald-50/50 text-emerald-950 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-100'
                                                           : (chk.status === 'fail'
                                                               ? 'border-rose-200 bg-rose-50/70 text-rose-950 dark:border-rose-900/60 dark:bg-rose-950/30 dark:text-rose-100'
                                                               : 'border-amber-200 bg-amber-50/70 text-amber-950 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-100')">
                                                        <div class="min-w-0">
                                                            <span class="block font-semibold" x-text="chk.label"></span>
                                                            <span class="block text-[11px] opacity-85" x-text="chk.summary"></span>
                                                        </div>
                                                        <span class="shrink-0 rounded-full px-1.5 py-0.5 text-[10px] font-bold uppercase"
                                                              :class="chk.status === 'pass' ? 'bg-emerald-600 text-white' : (chk.status === 'fail' ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white')"
                                                              x-text="chk.status === 'pass' ? 'PASS' : (chk.status === 'fail' ? 'ISSUE' : 'WARN')"></span>
                                                    </a>
                                                </template>
                                            </div>
                                        </template>
                                        <p class="text-[11px] text-slate-600 dark:text-slate-300" x-text="entry.reply.health.queued_jobs + ' queued · ' + entry.reply.health.failed_jobs + ' failed · ' + entry.reply.health.storage_percent + '% storage used · ' + (entry.reply.health.last_backup ? 'Last backup ' + entry.reply.health.last_backup : 'No successful backup recorded')"></p>
                                    </div>
                                </template>
                                <template x-if="entry.reply.link">
                                    <a :href="entry.reply.link.url" x-text="entry.reply.link.label" class="inline-block text-xs font-semibold text-violet-800 underline underline-offset-2 dark:text-violet-300"></a>
                                </template>
                            </div>
                        </div>
                    </template>
                    <p x-show="busy" x-cloak class="w-fit rounded-xl bg-slate-100 px-3 py-2 text-xs text-slate-700 dark:bg-slate-800 dark:text-slate-200">Checking the ATS…</p>
                </div>

                <div class="border-t border-slate-200 px-4 pb-4 pt-3 dark:border-slate-700 sm:px-6">
                    <div class="mb-3 flex flex-wrap gap-1.5" aria-label="Suggested questions">
                        <template x-for="prompt in suggestions" :key="prompt">
                            <button type="button" @click="ask(prompt)" :disabled="busy"
                                    class="rounded-full border border-violet-200 px-3 py-1.5 text-left text-xs font-medium text-violet-950 hover:bg-violet-50 disabled:opacity-50 dark:border-violet-800 dark:text-violet-100 dark:hover:bg-violet-950" x-text="prompt"></button>
                        </template>
                    </div>
                    <form @submit.prevent="ask()" class="rounded-xl border border-slate-300 p-2 focus-within:border-violet-500 focus-within:ring-1 focus-within:ring-violet-500 dark:border-slate-600">
                        <label for="assistant-message" class="sr-only">Message</label>
                        <textarea id="assistant-message" x-model="message" rows="2" maxlength="700" :disabled="busy"
                                  @keydown.enter="if (!$event.shiftKey && !$event.isComposing) { $event.preventDefault(); ask(); }"
                                  class="block min-h-14 w-full resize-y rounded-lg border-0 bg-transparent p-2 text-sm outline-none focus:ring-0"
                                  placeholder="Ask about jobs, candidates or interviews…"></textarea>
                        <div x-show="file" x-cloak class="mb-2 flex min-w-0 items-center gap-2 px-2 text-xs text-slate-600 dark:text-slate-300">
                            <span class="truncate" x-text="file?.name"></span>
                            <button type="button" class="shrink-0 underline" @click="clearFile()" :disabled="busy">Remove résumé</button>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="relative cursor-pointer rounded-lg px-2.5 py-2 text-xs font-semibold text-violet-800 hover:bg-violet-50 focus-within:ring-2 focus-within:ring-violet-500 dark:text-violet-200 dark:hover:bg-violet-950">
                                Attach résumé
                                <input type="file" x-ref="resume" @change="attach($event)" :disabled="busy" name="resume_file"
                                       accept=".pdf,.doc,.docx,.rtf,.txt" class="sr-only">
                            </label>
                            <button type="submit" class="btn-primary" :disabled="busy || (!message.trim() && !file)">
                                <span x-text="busy ? 'Working…' : 'Send'"></span>
                            </button>
                        </div>
                    </form>
                    <p x-show="error" x-cloak role="alert" x-text="error" class="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-900"></p>
                </div>
            </div>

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
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-semibold">ATS Auto-Monitor</h2>
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-bold {{ ($health['attention_count'] ?? 0) === 0 ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' }}">
                        {{ $health['passed_count'] ?? 0 }}/{{ $health['total_checks'] ?? 10 }} Pass
                    </span>
                </div>
                <p class="mt-1.5 rounded-lg bg-violet-50 px-2.5 py-1.5 text-[11px] font-medium text-violet-900 dark:bg-violet-950/60 dark:text-violet-200">
                    🕒 Auto-Checks: <strong>10:00 AM</strong> &amp; <strong>2:00 PM IST</strong> daily (non-disruptive)
                </p>
                <dl class="mt-3 space-y-1.5 text-xs">
                    <div class="flex justify-between gap-2"><dt>Storage used</dt><dd class="font-bold">{{ $health['storage_percent'] }}% ({{ $health['storage_used'] ?? '0 B' }})</dd></div>
                    <div class="flex justify-between gap-2"><dt>Duplicate jobs</dt><dd class="font-bold {{ ($health['metrics']['duplicate_job_groups'] ?? 0) > 0 ? 'text-amber-700' : '' }}">{{ $health['metrics']['duplicate_job_groups'] ?? 0 }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Duplicate candidates</dt><dd class="font-bold {{ ($health['metrics']['duplicate_candidate_groups'] ?? 0) > 0 ? 'text-amber-700' : '' }}">{{ $health['metrics']['duplicate_candidate_groups'] ?? 0 }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Duplicate companies</dt><dd class="font-bold {{ ($health['metrics']['duplicate_company_groups'] ?? 0) > 0 ? 'text-amber-700' : '' }}">{{ $health['metrics']['duplicate_company_groups'] ?? 0 }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Failed / queued jobs</dt><dd class="font-bold">{{ $health['failed_jobs'] }} / {{ $health['queued_jobs'] }}</dd></div>
                    <div class="flex justify-between gap-2"><dt>Runtime errors (12h)</dt><dd class="font-bold {{ ($health['metrics']['recent_log_errors'] ?? 0) > 0 ? 'text-rose-700' : '' }}">{{ $health['metrics']['recent_log_errors'] ?? 0 }}</dd></div>
                </dl>
                <div class="mt-2.5 space-y-1 text-[11px] text-slate-500 dark:text-slate-300">
                    <p>{{ $health['last_check'] ? 'Last check: '.$health['last_check'] : 'Waiting for first scheduled check' }}</p>
                    @if(!empty($health['schedule']['last_morning_run']))
                        <p>10 AM slot: {{ $health['schedule']['last_morning_run'] }}</p>
                    @endif
                    @if(!empty($health['schedule']['last_midday_run']))
                        <p>2 PM slot: {{ $health['schedule']['last_midday_run'] }}</p>
                    @endif
                </div>
                <button type="button" @click="runFullCheck()" :disabled="busy"
                        class="mt-3 w-full rounded-lg bg-violet-700 px-3 py-2 text-xs font-semibold text-white hover:bg-violet-800 disabled:opacity-50">
                    <span x-text="busy ? 'Running 10-Point Check…' : '🔍 Run Full Check Now'"></span>
                </button>
                @foreach($health['checks'] ?? [] as $chk)
                    @if(($chk['status'] ?? 'pass') !== 'pass')
                        <a href="{{ $chk['url'] }}" class="mt-2 block rounded-md border {{ $chk['status'] === 'fail' ? 'border-rose-200 bg-rose-50 text-rose-950' : 'border-amber-200 bg-amber-50 text-amber-950' }} p-2 text-xs hover:opacity-90">
                            <span class="font-semibold">{{ $chk['label'] }}:</span> {{ $chk['summary'] }}
                        </a>
                    @endif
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
