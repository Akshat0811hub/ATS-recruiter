@extends('layouts.app')
@section('title', 'Settings')
@section('hide_page_header', true)

@section('content')
@php
    $navTabs = [
        'profile' => ['Profile', 'users'],
        'company' => ['Company Details', 'building'],
        'access_control' => ['Access Control', 'settings'],
        'whatsapp' => ['WhatsApp Configuration', 'send'],
        'email' => ['Email Configuration', 'mail'],
        'job_form' => ['Job Form Configuration', 'briefcase'],
        'candidate_form' => ['Candidate Form Configuration', 'document'],
        'reminders' => ['Interview Reminder Settings', 'bell'],
        'finance' => ['Finance Configuration', 'chart'],
        'publish_job' => ['Publish Job Configuration', 'check'],
    ];
    $roleDisplayName = fn ($role) => match ($role->slug) {
        'team_leader' => 'Team Lead',
        'manager' => 'BUSINESS MANAGER',
        default => $role->name,
    };
@endphp

<div x-data="{ showNewRoleModal: false }" class="grid grid-cols-1 gap-6 lg:grid-cols-12">
    <!-- Left Settings Navigation Sidebar (Exact Screenshot 5) -->
    <aside class="lg:col-span-3">
        <div class="panel overflow-hidden p-2">
            <nav class="space-y-0.5 text-xs">
                @foreach($navTabs as $tKey => [$tLabel, $tIcon])
                    <a href="{{ route('admin.settings', ['tab' => $tKey]) }}"
                       class="flex items-center gap-3 rounded-lg px-3.5 py-2.5 font-semibold transition {{ $activeTab === $tKey ? 'bg-violet-50 text-violet-900 shadow-2xs ring-1 ring-violet-200' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900' }}">
                        <x-icon :name="$tIcon" class="size-4 {{ $activeTab === $tKey ? 'text-violet-700' : 'text-slate-400' }}" />
                        <span>{{ $tLabel }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="mt-3 border-t border-slate-100 pt-3 px-2 space-y-1 text-xs">
                <a href="{{ route('admin.storage') }}" class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 font-medium text-slate-600 hover:bg-slate-50 hover:text-violet-700">
                    <x-icon name="archive" class="size-4 text-emerald-600" />
                    <span>Storage #1 / #2 & File Limits</span>
                </a>
                <a href="{{ route('admin.credentials') }}" class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 font-medium text-slate-600 hover:bg-slate-50 hover:text-violet-700">
                    <x-icon name="shield" class="size-4 text-violet-600" />
                    <span>Login Password Vault</span>
                </a>
            </div>
        </div>
    </aside>

    <!-- Right Active Settings Panel -->
    <section class="lg:col-span-9">
        @if($activeTab === 'access_control')
            <!-- ACCESS CONTROL MATRIX (Exact Screenshot 5) -->
            <div class="panel p-6">
                <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 class="text-xl font-bold text-slate-900">Access Control</h1>
                        <p class="mt-0.5 text-xs text-slate-500">Control exactly who can Add Job, Edit Job, Add Client, Assign JDs, or browse Talent Pool across your team.</p>
                    </div>
                    <button type="button" @click="showNewRoleModal = true" class="btn-emerald text-xs">
                        <x-icon name="plus" class="size-4" />
                        New Role
                    </button>
                </div>

                <form method="POST" action="{{ route('admin.access-control.update') }}">
                    @csrf
                    @method('PUT')
                    <div class="overflow-x-auto rounded-xl border border-slate-200">
                        <table class="w-full text-left text-xs">
                            <thead class="border-b border-slate-200 bg-slate-50 text-slate-700">
                                <tr>
                                    <th class="px-5 py-3.5 font-bold">Permissions</th>
                                    @foreach($accessRoles as $role)
                                        <th class="px-4 py-3.5 text-center font-bold whitespace-nowrap">{{ $roleDisplayName($role) }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach($accessMatrix as $row)
                                    @php $inverted = (bool) ($row['inverted'] ?? false); @endphp
                                    <tr class="transition hover:bg-violet-50/35">
                                        <td class="px-5 py-3 font-medium text-slate-800">{{ $row['label'] }}</td>
                                        @foreach($accessRoles as $role)
                                            @php
                                                $hasPerm = $role->permissions->contains('slug', $row['slug']);
                                                $checked = $inverted ? ! $hasPerm : $hasPerm;
                                            @endphp
                                            <td class="px-4 py-3 text-center">
                                                @if($row['explicit'] ?? false)
                                                    <input type="hidden" name="matrix[{{ $role->id }}][{{ $row['slug'] }}]" value="0">
                                                @endif
                                                <input type="checkbox"
                                                       name="matrix[{{ $role->id }}][{{ $row['slug'] }}]"
                                                       value="1"
                                                       @checked($checked)
                                                       class="size-4 cursor-pointer rounded border-slate-300 text-slate-900 accent-slate-900 focus:ring-violet-500">
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-5 flex items-center justify-between">
                        <span class="text-xs text-slate-500">Super Admin (Jinendra Jain) always retains full system access.</span>
                        <button type="submit" class="btn-primary text-xs">Save Access Control</button>
                    </div>
                </form>
            </div>

        @elseif($activeTab === 'company')
            <div class="panel p-6 text-xs">
                <h1 class="mb-4 text-xl font-bold text-slate-900">Company Details</h1>
                <form method="POST" action="{{ route('admin.settings.update') }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold">Company Brand Name *</label>
                            <input type="text" name="company_name" value="{{ $organisation?->name ?? 'OrbiTouch HR & Recruitment Consultants' }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Legal Entity Name *</label>
                            <input type="text" name="legal_name" value="{{ $organisation?->legal_name ?? 'Orbitouch Outsourcing Private Limited' }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Default Timezone *</label>
                            <input type="text" name="default_timezone" value="{{ $organisation?->default_timezone ?? 'Asia/Kolkata' }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Default Currency *</label>
                            <input type="text" name="default_currency" value="{{ $organisation?->default_currency ?? 'INR' }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Work Start Time *</label>
                            <input type="text" name="work_start_time" value="{{ $organisation?->work_start_time ?? '10:00' }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Work End Time *</label>
                            <input type="text" name="work_end_time" value="{{ $organisation?->work_end_time ?? '18:30' }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Default Replacement Days *</label>
                            <input type="number" name="default_replacement_days" value="{{ $organisation?->default_replacement_days ?? 90 }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">DPDP Retention (Months) *</label>
                            <input type="number" name="dpdp_retention_months" value="{{ \App\Models\SystemSetting::getValue('dpdp_retention_months', 36) }}" required class="field text-xs">
                        </div>
                    </div>
                    <div class="flex justify-end pt-3 border-t border-slate-100">
                        <button type="submit" class="btn-primary text-xs">Save Company Details</button>
                    </div>
                </form>
            </div>

        @elseif($activeTab === 'profile')
            <div class="panel p-6 text-xs">
                <div class="flex items-center justify-between border-b border-slate-100 pb-4">
                    <div>
                        <h1 class="text-xl font-bold text-slate-900">Your Profile & Security</h1>
                        <p class="mt-0.5 text-slate-500">{{ auth()->user()->name }} · {{ auth()->user()->email }}</p>
                    </div>
                    <a href="{{ route('profile.show') }}" class="btn-primary text-xs">Open Full Profile & 2FA Settings →</a>
                </div>
                <dl class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div class="rounded-xl border border-slate-200 p-4"><dt class="text-slate-400">Role</dt><dd class="mt-1 font-bold text-slate-900">{{ auth()->user()->role?->name }}</dd></div>
                    <div class="rounded-xl border border-slate-200 p-4"><dt class="text-slate-400">Phone</dt><dd class="mt-1 font-bold text-slate-900">{{ auth()->user()->phone ?: 'Not set' }}</dd></div>
                    <div class="rounded-xl border border-slate-200 p-4"><dt class="text-slate-400">Two-Factor Auth</dt><dd class="mt-1 font-bold text-emerald-700">{{ auth()->user()->two_factor_enabled ? 'Active' : 'Optional' }}</dd></div>
                </dl>
            </div>

        @elseif($activeTab === 'whatsapp')
            <div class="panel p-6 text-xs">
                <h1 class="mb-4 text-xl font-bold text-slate-900">WhatsApp Configuration</h1>
                <form method="POST" action="{{ route('admin.settings.module') }}" class="space-y-4">
                    @csrf @method('PUT')
                    <input type="hidden" name="tab" value="whatsapp">
                    <div>
                        <label class="mb-1 block font-semibold">Click-to-WhatsApp Candidate Outreach</label>
                        <select name="whatsapp_enabled" class="field max-w-xs text-xs">
                            <option value="1" @selected($moduleSettings['whatsapp_enabled'] == '1')>Enabled</option>
                            <option value="0" @selected($moduleSettings['whatsapp_enabled'] == '0')>Disabled</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold">Default WhatsApp Greeting Template</label>
                        <textarea name="whatsapp_greeting" rows="3" class="field text-xs">{{ $moduleSettings['whatsapp_greeting'] }}</textarea>
                    </div>
                    <div class="flex justify-end"><button type="submit" class="btn-primary text-xs">Save WhatsApp Settings</button></div>
                </form>
            </div>
            <div class="panel p-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-lg font-bold text-slate-900">Recruiter WhatsApp senders via AiSensy</h2>
                    <a href="{{ route('whatsapp.scheduled.index') }}" class="btn-secondary">Scheduled messages</a>
                </div>
                <p class="my-3 text-sm text-slate-600">Use the number, API Campaign key, and live campaign names from the same AiSensy project. AiSensy sends from the project’s connected number.</p>
                <details class="mb-3 rounded-lg border border-slate-200 p-3 text-sm text-slate-600">
                    <summary class="cursor-pointer font-semibold">Template setup</summary>
                    <p class="mt-2">Use approved body templates with positional fields in this order.</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        <li>Interview invitation or reminder — candidate name, job title, interview time (IST), location or link.</li>
                        <li>Application follow-up — candidate name, job title.</li>
                    </ul>
                </details>
                @if($errors->any())
                    <ul role="alert" class="mb-3 text-sm text-rose-700">
                        @foreach($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                @endif
                <div class="divide-y divide-slate-200">
                    @foreach($whatsappRecruiters as $recruiter)
                        <form method="POST" action="{{ route('admin.whatsapp.senders.update', $recruiter) }}" autocomplete="off" class="space-y-3 py-4">
                            @csrf @method('PUT')
                            <h3 class="text-sm font-semibold">{{ $recruiter->name }}</h3>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label class="text-xs text-slate-700">Project WhatsApp number
                                    <input type="tel" name="whatsapp_sender_number" maxlength="40"
                                           value="{{ $recruiter->whatsapp_sender_number }}" required class="field mt-1">
                                </label>
                                <label class="text-xs text-slate-700">API Campaign key
                                    <input type="password" name="aisensy_api_key" maxlength="512" autocomplete="new-password"
                                           placeholder="{{ $recruiter->aisensy_key_fingerprint ? 'Key saved. Leave blank to keep it.' : '' }}" class="field mt-1">
                                </label>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-3">
                                @foreach(\App\Services\WhatsAppSchedulingService::TEMPLATES as $key => $label)
                                    <label class="text-xs text-slate-700">{{ $label }} campaign
                                        <input type="text" name="aisensy_campaigns[{{ $key }}]" maxlength="120"
                                               value="{{ $recruiter->aisensy_campaigns[$key] ?? '' }}" class="field mt-1">
                                    </label>
                                @endforeach
                            </div>
                            <div class="flex flex-wrap gap-3">
                                <button type="submit" class="btn-secondary">Save sender</button>
                                @if($recruiter->aisensy_key_fingerprint)
                                    <button type="submit" name="disconnect" value="1" formnovalidate class="text-sm font-medium text-rose-700">Remove mapping</button>
                                @endif
                            </div>
                        </form>
                    @endforeach
                </div>
            </div>

        @elseif($activeTab === 'email')
            <div class="panel p-6 text-xs space-y-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 class="text-xl font-bold text-slate-900">Email Configuration & Templates</h1>
                        <p class="mt-0.5 text-slate-500">
                            Fixed Sender: <strong class="text-violet-700">orbitouch.neetu@gmail.com</strong> ·
                            SMTP Status:
                            @if($moduleSettings['smtp_password_set'])
                                <span class="rounded-full bg-emerald-100 px-2 py-0.5 font-bold text-emerald-800">Configured (Live SMTP Ready)</span>
                            @else
                                <span class="rounded-full bg-amber-100 px-2 py-0.5 font-bold text-amber-800">Not Configured — Enter SMTP Password Below</span>
                            @endif
                        </p>
                    </div>
                    <a href="{{ route('admin.email-templates') }}" class="btn-primary text-xs">Edit All {{ $emailTemplates->count() }} Email Templates →</a>
                </div>

                <form method="POST" action="{{ route('admin.settings.module') }}" class="rounded-xl border border-violet-200 bg-violet-50/40 p-4 space-y-4">
                    @csrf @method('PUT')
                    <input type="hidden" name="tab" value="email">
                    <div>
                        <h2 class="text-sm font-bold text-slate-900">Outgoing SMTP Server (AES-256 Encrypted)</h2>
                        <p class="text-[11px] text-slate-500">Enter your <code>orbitouch.neetu@gmail.com</code> 16-letter Google App Password once (Host: <code>smtp.gmail.com</code>, Port <code>465</code>, SSL/TLS). All client emails will deliver directly to recipient inboxes.</p>
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">SMTP Host *</label>
                            <input type="text" name="smtp_host" value="{{ $moduleSettings['smtp_host'] }}" placeholder="smtp.hostinger.com" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">SMTP Port *</label>
                            <input type="number" name="smtp_port" value="{{ $moduleSettings['smtp_port'] }}" placeholder="465" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Encryption</label>
                            <select name="smtp_scheme" class="field text-xs">
                                <option value="smtps" @selected($moduleSettings['smtp_scheme'] === 'smtps')>SSL / TLS (Port 465)</option>
                                <option value="smtp" @selected($moduleSettings['smtp_scheme'] === 'smtp')>STARTTLS (Port 587)</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">SMTP Username (Fixed From) *</label>
                            <input type="email" name="smtp_username" value="{{ $moduleSettings['smtp_username'] }}" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">SMTP Password {{ $moduleSettings['smtp_password_set'] ? '(Leave blank to keep saved)' : '*' }}</label>
                            <input type="password" name="smtp_password" autocomplete="new-password" placeholder="{{ $moduleSettings['smtp_password_set'] ? '•••••••• (Saved Encrypted)' : 'Enter email password / app password' }}" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Sender Display Name</label>
                            <input type="text" name="smtp_from_name" value="{{ $moduleSettings['smtp_from_name'] }}" class="field text-xs">
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <button type="submit" class="btn-emerald text-xs">Save SMTP Configuration</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('admin.settings.test-smtp') }}" class="flex justify-end">
                    @csrf
                    <button type="submit" class="btn-secondary text-xs">⚡ Test SMTP Connection &amp; Send Test Email</button>
                </form>

                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    @foreach($emailTemplates->take(6) as $tpl)
                        <div class="rounded-xl border border-slate-200 p-3.5">
                            <div class="font-bold text-slate-900">{{ $tpl->name }}</div>
                            <div class="mt-0.5 truncate text-[11px] text-slate-500">{{ $tpl->subject }}</div>
                        </div>
                    @endforeach
                </div>
            </div>

        @elseif($activeTab === 'job_form' || $activeTab === 'candidate_form')
            <div class="panel p-6 text-xs space-y-5">
                <div class="flex items-center justify-between">
                    <div>
                        <h1 class="text-xl font-bold text-slate-900">{{ $activeTab === 'job_form' ? 'Job Form Configuration' : 'Candidate Form Configuration' }}</h1>
                        <p class="mt-0.5 text-slate-500">Manage custom fields, resume auto-parsing, and file upload size limits.</p>
                    </div>
                    <a href="{{ route('admin.custom-fields') }}" class="btn-secondary text-xs">Manage Custom Fields →</a>
                </div>

                @if($activeTab === 'candidate_form')
                    <form method="POST" action="{{ route('admin.settings.module') }}" class="rounded-xl border border-emerald-200 bg-emerald-50/40 p-4 space-y-3">
                        @csrf @method('PUT')
                        <input type="hidden" name="tab" value="candidate_form">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <div class="font-bold text-emerald-950">Smart Resume Auto-Fetch (Name, Phone, Email, Current CTC, Expected CTC)</div>
                                <div class="text-[11px] text-slate-600">Automatically extracts candidate fields the moment a PDF/DOCX resume is selected.</div>
                            </div>
                            <select name="resume_auto_parse_enabled" class="field w-36 text-xs">
                                <option value="1" @selected($moduleSettings['resume_auto_parse_enabled'] == '1')>Enabled</option>
                                <option value="0" @selected($moduleSettings['resume_auto_parse_enabled'] == '0')>Disabled</option>
                            </select>
                        </div>
                        <div class="flex justify-end"><button type="submit" class="btn-emerald text-xs">Save Candidate Form Config</button></div>
                    </form>
                @endif

                <div class="space-y-2">
                    @foreach($customFields->where('entity_type', $activeTab === 'job_form' ? 'job_requirement' : 'candidate') as $cf)
                        <div class="flex items-center justify-between rounded-lg border border-slate-200 px-4 py-2.5">
                            <div><strong>{{ $cf->field_label }}</strong> <span class="ml-1 font-mono text-[10px] text-slate-400">({{ $cf->field_type }})</span></div>
                            <span class="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-bold">{{ $cf->is_required ? 'Required' : 'Optional' }}</span>
                        </div>
                    @endforeach
                </div>
            </div>

        @elseif($activeTab === 'reminders')
            <div class="panel p-6 text-xs">
                <h1 class="mb-4 text-xl font-bold text-slate-900">Interview Reminder Settings</h1>
                <form method="POST" action="{{ route('admin.settings.module') }}" class="space-y-4">
                    @csrf @method('PUT')
                    <input type="hidden" name="tab" value="reminders">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold">Reminder Lead Time (Hours Before Interview)</label>
                            <input type="number" min="1" max="48" name="interview_reminder_hours" value="{{ $moduleSettings['interview_reminder_hours'] }}" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Daily Morning Digest Time (IST)</label>
                            <input type="text" name="interview_daily_digest_time" value="{{ $moduleSettings['interview_daily_digest_time'] }}" class="field text-xs">
                        </div>
                    </div>
                    <div class="flex justify-end"><button type="submit" class="btn-primary text-xs">Save Reminder Settings</button></div>
                </form>
            </div>

        @elseif($activeTab === 'finance')
            <div class="panel p-6 text-xs">
                <h1 class="mb-4 text-xl font-bold text-slate-900">Finance Configuration</h1>
                <form method="POST" action="{{ route('admin.settings.module') }}" class="space-y-4">
                    @csrf @method('PUT')
                    <input type="hidden" name="tab" value="finance">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 block font-semibold">Default Placement Fee (%)</label>
                            <input type="number" step="0.01" name="finance_default_fee_pct" value="{{ $moduleSettings['finance_default_fee_pct'] }}" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">GST Tax Rate (%)</label>
                            <input type="number" step="0.01" name="finance_gst_pct" value="{{ $moduleSettings['finance_gst_pct'] }}" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Default Payment Terms (Days)</label>
                            <input type="number" name="finance_payment_terms_days" value="{{ $moduleSettings['finance_payment_terms_days'] }}" class="field text-xs">
                        </div>
                    </div>
                    <div class="flex justify-end"><button type="submit" class="btn-primary text-xs">Save Finance Configuration</button></div>
                </form>
            </div>

        @elseif($activeTab === 'publish_job')
            <div class="panel p-6 text-xs">
                <h1 class="mb-4 text-xl font-bold text-slate-900">Publish Job Configuration</h1>
                <form method="POST" action="{{ route('admin.settings.module') }}" class="space-y-4">
                    @csrf @method('PUT')
                    <input type="hidden" name="tab" value="publish_job">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold">Default Status When Job Published</label>
                            <select name="publish_default_status" class="field text-xs">
                                <option value="approved" @selected($moduleSettings['publish_default_status'] === 'approved')>Approved / Live Immediately</option>
                                <option value="draft" @selected($moduleSettings['publish_default_status'] === 'draft')>Draft (Requires Admin Approval)</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold">Auto-Notify Assigned Recruiters on Publish</label>
                            <select name="publish_notify_recruiters" class="field text-xs">
                                <option value="1" @selected($moduleSettings['publish_notify_recruiters'] == '1')>Yes — Notify Immediately</option>
                                <option value="0" @selected($moduleSettings['publish_notify_recruiters'] == '0')>No — Silent Assignment</option>
                            </select>
                        </div>
                    </div>
                    <div class="flex justify-end"><button type="submit" class="btn-primary text-xs">Save Publish Configuration</button></div>
                </form>
            </div>
        @endif
    </section>

    <!-- + New Role Modal -->
    <div x-show="showNewRoleModal" x-cloak role="dialog" aria-modal="true" @keydown.escape.window="showNewRoleModal = false" class="dialog-backdrop">
        <div @click.away="showNewRoleModal = false" class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-xs shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                <h3 class="text-base font-bold text-slate-900">Create New Custom Role</h3>
                <button type="button" @click="showNewRoleModal = false" class="icon-button">✕</button>
            </div>
            <form method="POST" action="{{ route('admin.roles.store') }}" class="mt-4 space-y-3.5">
                @csrf
                <div>
                    <label class="mb-1 block font-semibold text-slate-700">Role Name *</label>
                    <input type="text" name="name" required placeholder="e.g. Senior Recruiter / Account Executive" class="field text-xs">
                </div>
                <div>
                    <label class="mb-1 block font-semibold text-slate-700">Description</label>
                    <input type="text" name="description" placeholder="Short description of this role's responsibilities" class="field text-xs">
                </div>
                <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
                    <button type="button" @click="showNewRoleModal = false" class="btn-secondary text-xs">Cancel</button>
                    <button type="submit" class="btn-emerald text-xs">Create Role</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
