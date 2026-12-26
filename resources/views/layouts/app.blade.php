<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#4C1D95">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="OrbiTouch ATS">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" href="/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/icons/icon-192.png">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Home') — OrbiTouch ATS</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
        }
    </script>
</head>
@php
    $maxUploadKbGlobal = app(\App\Services\StorageManagementService::class)->getMaxFileUploadKb();
    $maxUploadBytesGlobal = $maxUploadKbGlobal * 1024;
    $maxUploadMbGlobal = round($maxUploadKbGlobal / 1024, 1);
@endphp
<body class="overflow-x-hidden bg-[#F4F6FB] font-sans text-slate-800 antialiased selection:bg-violet-100 selection:text-violet-900"
      data-max-upload-bytes="{{ $maxUploadBytesGlobal }}"
      data-max-upload-mb="{{ $maxUploadMbGlobal }}"
      data-allowed-extensions="pdf,doc,docx,rtf,txt,png,jpg,jpeg,csv,xlsx"
      x-data="orbitShell"
      :class="{ 'overflow-hidden': mobileMenuOpen || commandPaletteOpen || previewDrawerOpen }">
<a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:rounded-lg focus:bg-white focus:p-3 focus:shadow-lg">Skip to content</a>
@php
    $currentUser = auth()->user();
    $activeUser = $effectiveUser ?? $currentUser;
    $homeRoute = $activeUser?->isClient() ? 'portal.dashboard' : 'dashboard';
    $orgLabel = 'orbitouch outsourcing private limited';
    $navigation = $activeUser?->isClient() ? [
        'Client workspace' => [
            ['portal.dashboard', 'Dashboard', 'grid', null, 'portal.dashboard'],
            ['portal.compare', 'Compare candidates', 'users', null, 'portal.compare'],
            ['notifications.index', 'Alerts & Notifications', 'bell', null, 'notifications.*'],
        ],
    ] : [
        'Core Modules' => [
            ['dashboard', 'Home Dashboard', 'home', 'dashboard.recruiter', 'dashboard'],
            ['jobs.index', $activeUser?->isRecruiter() ? 'My Assigned Jobs' : 'Manage Job Openings', 'briefcase', 'jobs.view', 'jobs.*'],
            ['candidates.index', 'Talent Pool', 'users', 'candidates.view', 'candidates.*'],
            ['applications.index', 'Application Tracker', 'document', 'candidates.view', 'applications.*'],
            ['pipeline.index', 'Visual Pipeline', 'pipeline', \App\Models\Permission::PIPELINE_VIEW, 'pipeline.*'],
            ['submissions.index', 'Client Submissions', 'send', 'submissions.create', 'submissions.*'],
            ['interviews.index', 'Scheduled Calls & Interviews', 'calendar', 'interviews.schedule', 'interviews.*'],
            ['offers.index', 'Offers', 'document', 'offers.manage', 'offers.*'],
            ['joinings.index', 'Joinings & Placements', 'check', 'joinings.manage', 'joinings.*'],
            ['clients.index', 'Clients & POCs', 'building', 'clients.view', 'clients.*'],
        ],
        'Reports & Productivity' => array_values(array_filter([
            ['my-work', 'My Daily Work', 'briefcase', 'dashboard.recruiter', 'my-work'],
            ['tasks.index', 'Tasks & Follow-ups', 'check', 'tasks.manage', 'tasks.*'],
            ['calendar', 'Interview Calendar', 'calendar', 'interviews.schedule', 'calendar'],
            ['management.recruiter-performance', $activeUser?->isRecruiter() ? 'My Recruiter Report' : 'Recruiter Report', 'chart', $activeUser?->isRecruiter() ? 'dashboard.recruiter' : 'reports.view', 'management.recruiter-performance'],
            $activeUser?->isRecruiter() ? null : ['management.client-performance', 'Client Analytics', 'chart', 'reports.view', 'management.client-performance'],
            $activeUser?->isRecruiter() ? null : ['reports.index', 'All 18 Operational Reports', 'chart', 'reports.view', 'reports.*'],
            $activeUser?->isSuperAdmin() ? ['admin.teams', 'Teams & Targets', 'users', 'teams.manage', 'admin.teams*'] : null,
        ])),
    ];
    if ($activeUser?->isSuperAdmin()) {
        $navigation['Admin & Security'] = [
            ['admin.assistant.index', 'ATS Assistant', 'briefcase', null, 'admin.assistant.*'],
            ['admin.users', 'Manage Team (Employees)', 'users', null, 'admin.users*'],
            ['admin.credentials', 'Login Credentials Vault', 'shield', null, 'admin.credentials*'],
            ['admin.roles', 'Roles & Permissions', 'shield', null, 'admin.roles*'],
            ['admin.settings', 'Company Settings', 'settings', null, 'admin.settings*'],
            ['admin.email-templates', 'Knowledge & Email Templates', 'mail', null, 'admin.email-templates*'],
            ['admin.custom-fields', 'Custom Fields', 'document', null, 'admin.custom-fields*'],
            ['admin.storage', 'Storage (#1 Hostinger + #2 Cloud)', 'archive', null, 'admin.storage'],
            ['admin.backups', 'Encrypted Backups', 'shield', null, 'admin.backups*'],
            ['admin.recovery', 'Recover Deleted Records', 'document', null, 'admin.recovery*'],
            ['admin.audit-logs', 'Audit Trail', 'clock', null, 'admin.audit-logs'],
            ['admin.system-health', 'System Health', 'chart', null, 'admin.system-health'],
        ];
    }
@endphp

<div class="flex min-h-dvh w-full max-w-full flex-col overflow-x-hidden">
    <!-- Classy Royal Gradient Topbar (IntelloHire Muscle-Memory Layout) -->
    <header class="app-topbar sticky top-0 z-30 flex h-14 w-full items-center justify-between gap-2 bg-gradient-to-r from-[#4C1D95] via-[#5B21B6] to-[#4F46E5] px-3 text-white shadow-md sm:gap-3 sm:px-6">
        <div class="flex min-w-0 items-center gap-2 sm:gap-3">
            <a href="{{ route($homeRoute) }}" class="topbar-icon-btn shrink-0 bg-white/10" title="Home Dashboard" aria-label="Home Dashboard">
                <x-icon name="home" class="size-5" />
            </a>
            <span class="hidden h-5 w-px bg-white/25 sm:inline-block" aria-hidden="true"></span>
            <div class="hidden min-w-0 items-center gap-2 text-sm sm:flex">
                <a href="{{ route($homeRoute) }}" class="truncate font-semibold tracking-tight text-white hover:text-violet-100">
                    Welcome {{ strtolower($currentUser?->name ?? 'user') }} <span class="mx-1 text-white/50">|</span> <span class="font-medium text-violet-100">{{ $orgLabel }}</span>
                </a>
                @if(!request()->routeIs('dashboard', 'portal.dashboard'))
                    <span class="hidden rounded-full bg-white/15 px-2.5 py-0.5 text-xs font-medium text-white md:inline-flex">
                        @yield('title', 'Workspace')
                    </span>
                @endif
            </div>
        </div>

        <div class="flex items-center gap-1.5 sm:gap-2">
            <!-- Official Google-Signed WebAPK Install Button (Zero Play Protect Warning; auto-hides once installed) -->
            <div x-data="{
                    deferredPrompt: null,
                    init() {
                        window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); this.deferredPrompt = e; });
                        window.addEventListener('appinstalled', () => { this.deferredPrompt = null; });
                    },
                    async triggerInstall() {
                        if (!this.deferredPrompt) return;
                        this.deferredPrompt.prompt();
                        await this.deferredPrompt.userChoice;
                        this.deferredPrompt = null;
                    }
                 }" x-show="deferredPrompt !== null" x-cloak>
                <button type="button" @click="triggerInstall()" class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-400 px-2.5 py-1.5 text-xs font-bold text-slate-950 shadow-xs transition hover:bg-emerald-300" title="Install OrbiTouch ATS App (Safe, No Play Protect Warning)">
                    <span>📲</span>
                    <span class="hidden sm:inline">Install App</span>
                </button>
            </div>

            <!-- Quick Search (Ctrl+K) -->
            <button type="button" @click="openSearch()" class="hidden items-center gap-2 rounded-lg border border-white/20 bg-white/10 px-3 py-1.5 text-xs text-white/90 transition hover:bg-white/20 md:inline-flex" aria-label="Search workspace">
                <x-icon name="search" class="size-3.5" />
                <span>Search…</span>
                <kbd class="rounded bg-white/15 px-1.5 py-0.5 text-[10px] font-semibold">Ctrl K</kbd>
            </button>
            <button type="button" @click="openSearch()" class="topbar-icon-btn md:hidden" title="Search" aria-label="Search">
                <x-icon name="search" class="size-5" />
            </button>

            <!-- Online Team Presence Badge & Dropdown (Admin sees all team; TL sees ONLY assigned recruiters; Hidden for Recruiters) -->
            @if($currentUser && ($currentUser->isSuperAdmin() || $currentUser->isTeamLeader()))
                <div class="relative" x-data="{ onlineOpen: false }" @click.outside="onlineOpen = false">
                    <button type="button" @click="onlineOpen = !onlineOpen" class="topbar-icon-btn" title="{{ $currentUser->isSuperAdmin() ? 'Online Team Members' : 'My Online Recruiters' }} ({{ $onlineUsersCount ?? 1 }} online)" aria-label="Online team members">
                        <x-icon name="users" class="size-5" />
                        <span class="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-emerald-400 px-1 text-[10px] font-bold text-slate-950 shadow-xs">
                            {{ $onlineUsersCount ?? 1 }}
                        </span>
                    </button>

                    <div x-show="onlineOpen" x-cloak class="fixed inset-x-3 top-16 z-50 overflow-hidden rounded-xl border border-slate-200 bg-white text-slate-800 shadow-2xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-64">
                        <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50 px-3.5 py-2.5 text-xs">
                            <span class="font-bold text-slate-800">{{ $currentUser->isSuperAdmin() ? 'Online Now' : 'My Team Online' }} ({{ $onlineUsersCount ?? 1 }})</span>
                            @if($currentUser->isSuperAdmin())
                                <a href="{{ route('admin.users') }}" class="font-semibold text-violet-700 hover:underline">Manage Team</a>
                            @endif
                        </div>
                        <div class="max-h-72 divide-y divide-slate-100 overflow-y-auto py-1 text-xs">
                            @forelse($onlineUsers ?? [] as $ou)
                                <div class="flex items-center justify-between gap-2 px-3.5 py-2 hover:bg-violet-50/60">
                                    <div class="flex min-w-0 items-center gap-2.5">
                                        <span class="size-2.5 shrink-0 rounded-full bg-emerald-500 ring-2 ring-emerald-200"></span>
                                        <div class="min-w-0">
                                            <div class="truncate font-semibold text-slate-900">{{ $ou->name }}</div>
                                            <div class="truncate text-[10px] text-slate-400">{{ $ou->role?->name ?? 'Employee' }}</div>
                                        </div>
                                    </div>
                                    @if($currentUser->canViewAs($ou))
                                        <form method="POST" action="{{ route('view-as.switch') }}">
                                            @csrf
                                            <input type="hidden" name="user_id" value="{{ $ou->id }}">
                                            <button type="submit" class="shrink-0 rounded-md border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                                View As
                                            </button>
                                        </form>
                                    @elseif($ou->id === $currentUser->id)
                                        <span class="shrink-0 rounded bg-violet-100 px-1.5 py-0.5 text-[10px] font-bold text-violet-700">You</span>
                                    @endif
                                </div>
                            @empty
                                <div class="px-3.5 py-4 text-center text-slate-400">No active users detected.</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            @endif

            <!-- Recent 2-Day Activity History Dropdown (Super Admin ONLY) -->
            @if($currentUser && $currentUser->isSuperAdmin())
                <div class="relative" x-data="{ historyOpen: false, historyTab: 'all' }" @click.outside="historyOpen = false">
                    <button type="button"
                            @click="historyOpen = !historyOpen"
                            class="topbar-icon-btn"
                            title="Recent Candidate History (Last 2 Days)"
                            aria-label="Recent 2-day history">
                        <x-icon name="clock" class="size-5" />
                        @if(($adminRecentHistoryCount ?? 0) > 0)
                            <span class="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-amber-300 px-1 text-[10px] font-bold text-slate-950 shadow-xs">
                                {{ ($adminRecentHistoryCount ?? 0) > 99 ? '99+' : $adminRecentHistoryCount }}
                            </span>
                        @endif
                    </button>

                    <div x-show="historyOpen" x-cloak class="fixed inset-x-3 top-16 z-50 overflow-hidden rounded-xl border border-slate-200 bg-white text-slate-800 shadow-2xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-96">
                        <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50 px-3.5 py-2.5 text-xs">
                            <div>
                                <span class="font-bold text-slate-900">Recent History (Last 2 Days)</span>
                                <span class="ml-1 rounded-full bg-violet-100 px-1.5 py-0.5 text-[10px] font-bold text-violet-800">{{ $adminRecentHistoryCount ?? 0 }}</span>
                            </div>
                            <a href="{{ route('admin.audit-logs') }}" class="font-semibold text-violet-700 hover:underline">Full Audit →</a>
                        </div>

                        <div class="flex items-center gap-1 border-b border-slate-100 bg-white px-3 py-1.5 text-[10px] font-bold">
                            <button type="button" @click="historyTab = 'all'" :class="historyTab === 'all' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="rounded-md px-2 py-0.5 transition">All</button>
                            <button type="button" @click="historyTab = 'stages'" :class="historyTab === 'stages' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="rounded-md px-2 py-0.5 transition">Stages</button>
                            <button type="button" @click="historyTab = 'rejected'" :class="historyTab === 'rejected' ? 'bg-rose-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="rounded-md px-2 py-0.5 transition">Rejected</button>
                            <button type="button" @click="historyTab = 'transfers'" :class="historyTab === 'transfers' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="rounded-md px-2 py-0.5 transition">Transfers</button>
                            <button type="button" @click="historyTab = 'imports'" :class="historyTab === 'imports' ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="rounded-md px-2 py-0.5 transition">Imports</button>
                        </div>

                        <div class="max-h-96 divide-y divide-slate-100 overflow-y-auto text-xs">
                            @forelse($adminRecentHistory ?? [] as $item)
                                @php
                                    $badgeTone = match ($item['category']) {
                                        'rejected' => 'bg-rose-100 text-rose-700 border-rose-200',
                                        'transfers' => 'bg-indigo-100 text-indigo-700 border-indigo-200',
                                        'stages' => $item['event'] === 'candidate_restored'
                                            ? 'bg-emerald-100 text-emerald-700 border-emerald-200'
                                            : 'bg-violet-100 text-violet-700 border-violet-200',
                                        'imports' => $item['event'] === 'bulk_import_reverted'
                                            ? 'bg-amber-100 text-amber-800 border-amber-200'
                                            : 'bg-teal-100 text-teal-800 border-teal-200',
                                        default => 'bg-slate-100 text-slate-700 border-slate-200',
                                    };
                                @endphp
                                <div x-show="historyTab === 'all' || historyTab === '{{ $item['category'] }}'"
                                     class="space-y-1 px-3.5 py-2.5 transition hover:bg-slate-50/80">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="inline-flex items-center rounded border px-1.5 py-0.5 text-[9px] font-extrabold uppercase {{ $badgeTone }}">
                                            {{ $item['badge'] }}
                                        </span>
                                        <span class="shrink-0 text-[10px] text-slate-400" title="{{ $item['time_exact'] }}">
                                            {{ $item['time_exact'] }} · {{ $item['time_ago'] }}
                                        </span>
                                    </div>
                                    <div class="text-[11px] font-bold text-slate-900">
                                        @if($item['candidate_name'] && $item['candidate_url'])
                                            <a href="{{ $item['candidate_url'] }}" class="text-violet-700 hover:underline">{{ $item['candidate_name'] }}</a>
                                            <span class="font-normal text-slate-400">—</span>
                                        @elseif($item['candidate_name'])
                                            <span>{{ $item['candidate_name'] }}</span>
                                            <span class="font-normal text-slate-400">—</span>
                                        @endif
                                        <span>{{ $item['title'] }}</span>
                                    </div>
                                    @if(!empty($item['description']))
                                        <p class="line-clamp-2 text-[11px] text-slate-600">{{ $item['description'] }}</p>
                                    @endif
                                    <div class="text-[10px] font-medium text-slate-400">
                                        By <span class="font-semibold text-slate-600">{{ $item['actor'] }}</span>
                                    </div>
                                </div>
                            @empty
                                <div class="px-4 py-6 text-center text-slate-400">No candidate changes in the last 2 days.</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            @endif

            <!-- Live Notifications Bell (Real-time 30s Polling, Audible Chime & Floating Follow-up Popup) -->
            <div class="relative"
                 x-data="{
                     notifOpen: false,
                     unreadCount: {{ (int) ($unreadNotificationsCount ?? 0) }},
                     items: [],
                     toastQueue: [],
                     soundEnabled: localStorage.getItem('ats_notif_sound') !== 'off',
                     browserPerm: typeof Notification !== 'undefined' ? Notification.permission : 'unsupported',
                     pollTimer: null,
                     busyTaskId: null,
                     init() {
                         this.pollNow();
                         this.pollTimer = setInterval(() => {
                             if (document.visibilityState === 'visible') {
                                 this.pollNow();
                             }
                         }, 30000);
                         document.addEventListener('visibilitychange', () => {
                             if (document.visibilityState === 'visible') {
                                 this.pollNow();
                             }
                         });
                     },
                     toggleSound() {
                         this.soundEnabled = !this.soundEnabled;
                         localStorage.setItem('ats_notif_sound', this.soundEnabled ? 'on' : 'off');
                         if (this.soundEnabled) this.playChime(false);
                     },
                     async enableBrowserAlerts() {
                         if (typeof Notification === 'undefined') return;
                         try {
                             this.browserPerm = await Notification.requestPermission();
                         } catch {}
                     },
                     playChime(urgent = false) {
                         if (!this.soundEnabled) return;
                         try {
                             const AudioCtx = window.AudioContext || window.webkitAudioContext;
                             if (!AudioCtx) return;
                             const ctx = new AudioCtx();
                             const freqs = urgent ? [880, 1174.66, 880, 1174.66] : [659.25, 880];
                             freqs.forEach((f, idx) => {
                                 const osc = ctx.createOscillator();
                                 const gain = ctx.createGain();
                                 osc.type = 'sine';
                                 osc.frequency.value = f;
                                 const t = ctx.currentTime + (idx * 0.16);
                                 gain.gain.setValueAtTime(0.001, t);
                                 gain.gain.exponentialRampToValueAtTime(0.18, t + 0.02);
                                 gain.gain.exponentialRampToValueAtTime(0.001, t + 0.15);
                                 osc.connect(gain);
                                 gain.connect(ctx.destination);
                                 osc.start(t);
                                 osc.stop(t + 0.16);
                             });
                         } catch {}
                     },
                     getSeenIds() {
                         try {
                             return JSON.parse(localStorage.getItem('ats_seen_notif_ids') || '[]');
                         } catch {
                             return [];
                         }
                     },
                     markSeenId(id) {
                         try {
                             const seen = this.getSeenIds();
                             if (!seen.includes(id)) {
                                 seen.push(id);
                                 localStorage.setItem('ats_seen_notif_ids', JSON.stringify(seen.slice(-80)));
                             }
                         } catch {}
                     },
                     async pollNow() {
                         try {
                             const res = await fetch('{{ route('notifications.live-poll') }}', {
                                 headers: { 'Accept': 'application/json' },
                                 cache: 'no-store',
                             });
                             if (!res.ok) return;
                             const data = await res.json();
                             this.unreadCount = Number(data.unread_count || 0);
                             const incoming = Array.isArray(data.notifications) ? data.notifications : [];
                             this.items = incoming;

                             const seen = this.getSeenIds();
                             const fresh = incoming.filter(n => !seen.includes(n.id));
                             if (fresh.length > 0) {
                                 const hasUrgent = fresh.some(n => n.is_urgent);
                                 this.playChime(hasUrgent);
                                 fresh.forEach(n => {
                                     this.markSeenId(n.id);
                                     if (!this.toastQueue.some(t => t.id === n.id)) {
                                         this.toastQueue.unshift(n);
                                     }
                                     if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
                                         try {
                                             const bn = new Notification(n.title, { body: n.message, icon: '/icons/icon-192.png' });
                                             bn.onclick = () => { window.focus(); if (n.action_url) window.location.href = n.action_url; };
                                         } catch {}
                                     }
                                 });
                                 this.toastQueue = this.toastQueue.slice(0, 3);
                             }
                         } catch {}
                     },
                     dismissToast(id) {
                         this.toastQueue = this.toastQueue.filter(t => t.id !== id);
                     },
                     async completeTaskFromAlert(alertItem) {
                         if (!alertItem.complete_task_url || this.busyTaskId === alertItem.task_id) return;
                         this.busyTaskId = alertItem.task_id;
                         try {
                             const res = await fetch(alertItem.complete_task_url, {
                                 method: 'POST',
                                 headers: {
                                     'Accept': 'application/json',
                                     'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
                                 },
                             });
                             if (res.ok) {
                                 this.toastQueue = this.toastQueue.filter(t => t.task_id !== alertItem.task_id);
                                 this.items = this.items.filter(t => t.task_id !== alertItem.task_id);
                                 this.unreadCount = Math.max(0, this.unreadCount - 1);
                             }
                         } finally {
                             this.busyTaskId = null;
                         }
                     }
                 }"
                 @click.outside="notifOpen = false">
                <button type="button"
                        @click="notifOpen = !notifOpen; if (notifOpen) pollNow();"
                        class="topbar-icon-btn"
                        title="Alerts & Follow-up Notifications"
                        aria-label="Alerts & Follow-up Notifications">
                    <x-icon name="bell" class="size-5" />
                    <span x-show="unreadCount > 0"
                          x-cloak
                          x-text="unreadCount > 99 ? '99+' : unreadCount"
                          class="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-amber-300 px-1 text-[10px] font-extrabold text-slate-950 shadow-xs"></span>
                </button>

                <!-- Notifications Bell Dropdown -->
                <div x-show="notifOpen" x-cloak class="fixed inset-x-3 top-16 z-50 overflow-hidden rounded-xl border border-slate-200 bg-white text-slate-800 shadow-2xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-96">
                    <div class="flex items-center justify-between gap-2 border-b border-slate-100 bg-slate-50 px-3.5 py-2.5 text-xs">
                        <div class="flex items-center gap-1.5">
                            <span class="font-bold text-slate-900">Notifications</span>
                            <span x-show="unreadCount > 0" x-text="unreadCount" class="rounded-full bg-violet-100 px-1.5 py-0.5 text-[10px] font-bold text-violet-800"></span>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" @click="toggleSound()" class="rounded border border-slate-200 bg-white px-2 py-0.5 text-[10px] font-semibold text-slate-700 hover:bg-slate-100" x-text="soundEnabled ? '🔊 Sound On' : '🔇 Muted'"></button>
                            <button type="button" x-show="browserPerm === 'default'" @click="enableBrowserAlerts()" class="rounded border border-violet-200 bg-violet-50 px-2 py-0.5 text-[10px] font-semibold text-violet-700 hover:bg-violet-100">Desktop Alerts</button>
                            <a href="{{ route('notifications.index') }}" class="font-semibold text-violet-700 hover:underline">All →</a>
                        </div>
                    </div>
                    <div class="max-h-80 divide-y divide-slate-100 overflow-y-auto text-xs">
                        <template x-for="n in items" :key="n.id">
                            <div class="space-y-1.5 px-3.5 py-2.5 hover:bg-violet-50/40" :class="n.is_urgent ? 'bg-rose-50/50' : ''">
                                <div class="flex items-start justify-between gap-2">
                                    <a :href="n.action_url" class="font-bold text-slate-900 hover:text-violet-700 hover:underline" x-text="n.title"></a>
                                    <span class="shrink-0 text-[10px] text-slate-400" x-text="n.time_ago"></span>
                                </div>
                                <p class="text-[11px] text-slate-600" x-text="n.message"></p>
                                <div class="flex flex-wrap items-center gap-2 pt-0.5">
                                    <button type="button"
                                            x-show="n.complete_task_url"
                                            @click="completeTaskFromAlert(n)"
                                            :disabled="busyTaskId === n.task_id"
                                            class="rounded-md bg-emerald-600 px-2.5 py-1 text-[10px] font-bold text-white transition hover:bg-emerald-700">
                                        ✓ Mark Done
                                    </button>
                                    <a :href="n.action_url" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-[10px] font-semibold text-slate-700 hover:bg-slate-100">Open →</a>
                                </div>
                            </div>
                        </template>
                        <div x-show="items.length === 0" class="px-4 py-6 text-center text-slate-400">
                            All caught up! No unread notifications.
                        </div>
                    </div>
                    <div class="flex items-center justify-between border-t border-slate-100 bg-slate-50 px-3.5 py-2 text-[11px]">
                        <a href="{{ route('tasks.index', ['create' => 1]) }}" class="font-bold text-violet-700 hover:underline">+ Set Follow-up Reminder</a>
                        <form method="POST" action="{{ route('notifications.read-all') }}">
                            @csrf
                            <button type="submit" class="font-semibold text-slate-600 hover:text-slate-900">Mark All Read</button>
                        </form>
                    </div>
                </div>

                <!-- Floating Live Reminder Alert Popups (Bottom-Right) -->
                <div x-show="toastQueue.length > 0" x-cloak class="fixed right-4 bottom-4 z-50 flex w-[calc(100%-2rem)] max-w-sm flex-col gap-2.5 text-slate-900">
                    <template x-for="alertItem in toastQueue" :key="alertItem.id">
                        <div class="rounded-xl border-l-4 bg-white p-4 text-xs shadow-2xl ring-1 ring-slate-200"
                             :class="alertItem.is_urgent ? 'border-l-rose-600 bg-rose-50/30' : 'border-l-violet-600'">
                            <div class="flex items-start justify-between gap-2">
                                <div class="font-extrabold text-slate-900" x-text="alertItem.title"></div>
                                <button type="button" @click="dismissToast(alertItem.id)" class="shrink-0 rounded p-0.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Dismiss">✕</button>
                            </div>
                            <p class="mt-1 text-[11px] leading-relaxed text-slate-600" x-text="alertItem.message"></p>
                            <div class="mt-2.5 flex flex-wrap items-center gap-2">
                                <button type="button"
                                        x-show="alertItem.complete_task_url"
                                        @click="completeTaskFromAlert(alertItem)"
                                        :disabled="busyTaskId === alertItem.task_id"
                                        class="rounded-lg bg-emerald-600 px-3 py-1.5 text-[11px] font-bold text-white shadow-2xs transition hover:bg-emerald-700">
                                    ✓ Mark Done (Stop Reminders)
                                </button>
                                <a :href="alertItem.action_url" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-[11px] font-semibold text-violet-700 hover:bg-violet-50">Open →</a>
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Settings Gear (Super Admin ONLY; Non-admins see clean My Profile icon) -->
            @if($activeUser?->isSuperAdmin())
                <a href="{{ route('admin.settings') }}" class="topbar-icon-btn" title="Settings & Access Control">
                    <x-icon name="settings" class="size-5" />
                </a>
            @else
                <a href="{{ route('profile.show') }}" class="topbar-icon-btn" title="My Profile & Password">
                    <x-icon name="user" class="size-5" />
                </a>
            @endif

            <!-- All Modules App Grid Drawer (IntelloHire Top-Right #3) -->
            <button type="button" @click="mobileMenuOpen = !mobileMenuOpen" class="topbar-icon-btn" title="All ATS Modules" aria-label="Open all modules" :aria-expanded="mobileMenuOpen">
                <x-icon name="grid" class="size-5" />
            </button>

            <!-- Sign Out (IntelloHire Top-Right #4) -->
            <form method="POST" action="{{ route('logout') }}" class="inline">
                @csrf
                <button type="submit" class="topbar-icon-btn" title="Sign out" aria-label="Sign out">
                    <x-icon name="logout" class="size-5" />
                </button>
            </form>
        </div>
    </header>

    @if(!empty($viewAsUser))
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-amber-300 bg-amber-50 px-4 py-2 text-xs font-semibold text-amber-950 sm:px-6">
            <div class="flex items-center gap-2">
                <span class="size-2.5 rounded-full bg-amber-500"></span>
                <span>Viewing Portal As: <strong>{{ $viewAsUser->name }}</strong> ({{ $viewAsUser->role?->name ?? 'Employee' }}) — Showing their exact workspace & permissions.</span>
            </div>
            <form method="POST" action="{{ route('view-as.exit') }}">
                @csrf
                <button type="submit" class="rounded-lg bg-slate-900 px-3 py-1 text-xs font-bold text-white hover:bg-slate-800">
                    ← Exit View As (Return to Admin)
                </button>
            </form>
        </div>
    @endif

    <!-- Slide-Over All Modules Navigation Drawer -->
    <div x-show="mobileMenuOpen" x-cloak @click="mobileMenuOpen = false" class="fixed inset-0 z-40 bg-slate-950/35 backdrop-blur-2xs" aria-hidden="true"></div>
    <aside id="workspace-navigation" x-show="mobileMenuOpen" x-cloak
           x-transition:enter="transition ease-out duration-200"
           x-transition:enter-start="translate-x-full"
           x-transition:enter-end="translate-x-0"
           x-transition:leave="transition ease-in duration-150"
           x-transition:leave-start="translate-x-0"
           x-transition:leave-end="translate-x-full"
           class="app-sidebar">
        <div class="flex h-14 shrink-0 items-center justify-between border-b border-slate-100 bg-gradient-to-r from-violet-50 to-indigo-50 px-4">
            <div class="flex items-center gap-2.5">
                <span class="flex size-8 items-center justify-center rounded-lg bg-gradient-to-br from-violet-600 to-indigo-600 text-xs font-bold text-white shadow-xs">OT</span>
                <div class="leading-tight">
                    <div class="text-sm font-bold text-slate-900">OrbiTouch ATS</div>
                    <div class="text-[11px] text-slate-500">{{ $currentUser?->role?->name ?? 'Workspace' }}</div>
                </div>
            </div>
            <button type="button" @click="mobileMenuOpen = false" class="icon-button" aria-label="Close menu">
                <x-icon name="close" />
            </button>
        </div>

        <nav class="min-h-0 flex-1 overflow-y-auto px-3 pb-5" aria-label="All workspace modules">
            @foreach($navigation as $group => $items)
                @php
                    $visibleItems = array_values(array_filter($items, fn ($item) =>
                        (!$item[3] || $activeUser?->hasPermission($item[3]))
                        && ($item[0] !== 'pipeline.index' || $activeUser?->hasPermission('candidates.view'))
                    ));
                @endphp
                @if(count($visibleItems))
                    <div class="nav-heading">{{ $group }}</div>
                    <div class="space-y-0.5">
                        @foreach($visibleItems as [$routeName, $label, $icon, $permission, $pattern])
                            <a href="{{ route($routeName) }}" class="nav-link" @if(request()->routeIs($pattern)) aria-current="page" @endif @click="mobileMenuOpen = false">
                                <x-icon :name="$icon" class="size-4" />
                                <span class="nav-label">{{ $label }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            @endforeach
        </nav>

        <div class="border-t border-slate-200 bg-slate-50/70 p-3">
            <a href="{{ route('profile.show') }}" class="nav-link" @click="mobileMenuOpen = false">
                <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-violet-100 text-xs font-bold text-violet-800">
                    {{ strtoupper(mb_substr($currentUser?->name ?? 'U', 0, 1)) }}
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-xs font-bold text-slate-900">{{ $currentUser?->name }}</span>
                    <span class="block truncate text-[11px] text-slate-500">My Profile & 2FA Security</span>
                </span>
            </a>
        </div>
    </aside>

    <!-- Main Full-Width Content Area -->
    <main id="main-content" class="app-content" tabindex="-1">
        @hasSection('hide_page_header')
        @else
            <div class="mb-5 flex flex-wrap items-center justify-between gap-4 border-b border-violet-200/70 pb-3.5">
                <div class="min-w-0">
                    <div class="flex items-center gap-2 text-xs font-medium text-violet-700">
                        <a href="{{ route($homeRoute) }}" class="hover:underline">Home</a>
                        <span>/</span>
                        <span class="text-slate-500">@yield('title', 'Workspace')</span>
                    </div>
                    <h1 class="mt-1 text-xl font-bold tracking-tight text-slate-900 sm:text-2xl">@yield('page_title', 'Workspace')</h1>
                    @hasSection('page_subtitle')
                        <p class="mt-0.5 max-w-3xl text-xs text-slate-500 sm:text-sm">@yield('page_subtitle')</p>
                    @endif
                </div>
                @yield('page_actions')
            </div>
        @endif

        <div class="space-y-3" aria-live="polite">
            @if(session('success'))
                <div class="flash mb-4 border-emerald-200 bg-emerald-50 text-emerald-900" role="status">{{ session('success') }}</div>
            @endif
            @if(session('status'))
                <div class="flash mb-4 border-violet-200 bg-violet-50 text-violet-900" role="status">{{ session('status') }}</div>
            @endif
            @if(session('duplicate_warning'))
                <div class="flash mb-4 border-amber-200 bg-amber-50 text-amber-900" role="alert">{{ session('duplicate_warning') }}</div>
            @endif
            @if($errors->any())
                <div class="flash mb-4 border-rose-200 bg-rose-50 text-rose-800" role="alert">
                    <p class="mb-1 font-semibold">Please check these details and try again:</p>
                    <ul class="list-inside list-disc text-xs">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif
        </div>

        @yield('content')
    </main>

    <footer class="app-footer mt-auto flex flex-wrap items-center justify-between gap-2 border-t border-slate-200/80 bg-white px-4 py-3 text-xs text-slate-500 sm:px-8">
        <span>OrbiTouch HR & Recruitment Consultants · Orbitouch Outsourcing Private Limited</span>
        <span>India Standard Time (IST) · INR</span>
    </footer>
</div>

<!-- Global Command Palette (Ctrl+K) -->
<div x-show="commandPaletteOpen" x-cloak class="dialog-backdrop" @click.self="closeSearch()" @keydown.escape.stop="closeSearch()">
    <section role="dialog" aria-modal="true" aria-label="Search workspace" class="w-full max-w-2xl overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl" data-focus-dialog>
        <div class="flex items-center gap-3 border-b border-slate-200 p-4">
            <x-icon name="search" class="text-violet-500" />
            <input x-ref="globalSearchInput" x-model="searchQuery" @input.debounce.250ms="performGlobalSearch()" type="search" aria-label="Search candidates, jobs and clients" placeholder="Search candidates, jobs, job codes, phones, skills or clients…" class="min-w-0 flex-1 bg-transparent p-1.5 text-sm outline-none">
            <button type="button" @click="closeSearch()" class="icon-button" aria-label="Close search"><x-icon name="close" /></button>
        </div>
        <div class="max-h-[60vh] overflow-y-auto p-2" aria-live="polite" :aria-busy="searchLoading">
            <p x-show="searchLoading" class="empty-state">Searching…</p>
            <p x-show="searchError" x-text="searchError" role="alert" class="p-4 text-sm text-rose-700"></p>
            <p x-show="!searchLoading && !searchError && searchQuery.trim().length < 2" class="empty-state">Type at least 2 characters — try a candidate name, mobile number, skill, or job code.</p>
            <template x-for="item in searchResults" :key="item.code + item.url">
                <a :href="item.url" class="flex items-center justify-between gap-3 rounded-xl p-3 hover:bg-violet-50">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <span x-show="item.code" class="rounded bg-violet-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-violet-800" x-text="item.code"></span>
                            <span class="truncate text-sm font-semibold text-slate-900" x-text="item.title"></span>
                        </div>
                        <p class="mt-0.5 truncate text-xs text-slate-500" x-text="item.subtitle"></p>
                    </div>
                    <span class="shrink-0 rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-600" x-text="item.type"></span>
                </a>
            </template>
            <p x-show="!searchLoading && !searchError && searchQuery.trim().length >= 2 && !searchResults.length" class="empty-state">No results found. Try a different name or keyword.</p>
        </div>
    </section>
</div>

<!-- Candidate Quick Preview Drawer -->
<div x-show="previewDrawerOpen" x-cloak class="fixed inset-0 z-50 flex justify-end bg-slate-900/35" @click.self="closePreview()" @keydown.escape.stop="closePreview()">
    <section role="dialog" aria-modal="true" aria-label="Candidate preview" data-focus-dialog class="h-dvh w-full max-w-md overflow-y-auto border-l border-slate-200 bg-white p-6 shadow-2xl">
        <div class="flex items-center justify-between border-b border-slate-200 pb-4">
            <h2 class="text-base font-bold text-slate-900">Candidate Quick Preview</h2>
            <button type="button" @click="closePreview()" class="icon-button" aria-label="Close preview"><x-icon name="close" /></button>
        </div>
        <p x-show="previewLoading" class="empty-state">Loading candidate…</p>
        <p x-show="previewError" x-text="previewError" class="mt-5 text-sm text-rose-700" role="alert"></p>
        <template x-if="previewCandidate">
            <div class="space-y-6 pt-5">
                <div>
                    <span class="rounded bg-violet-100 px-2 py-0.5 font-mono text-xs font-semibold text-violet-800" x-text="previewCandidate.candidate_code"></span>
                    <h3 class="mt-2 text-xl font-bold text-slate-950" x-text="previewCandidate.full_name"></h3>
                    <p class="mt-1 text-sm text-slate-500" x-text="[previewCandidate.current_designation, previewCandidate.current_employer].filter(Boolean).join(' · ') || 'Role not added yet'"></p>
                </div>
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div><dt class="text-xs text-slate-500">Phone</dt><dd class="mt-0.5"><a :href="'tel:' + previewCandidate.mobile_number" class="font-semibold text-violet-700" x-text="previewCandidate.mobile_number"></a></dd></div>
                    <div><dt class="text-xs text-slate-500">Experience</dt><dd class="mt-0.5 font-medium" x-text="(previewCandidate.total_experience ?? '0') + ' years'"></dd></div>
                    <div><dt class="text-xs text-slate-500">Current CTC</dt><dd class="mt-0.5 font-medium" x-text="formatMoney(previewCandidate.current_ctc, previewCandidate.currency)"></dd></div>
                    <div><dt class="text-xs text-slate-500">Expected CTC</dt><dd class="mt-0.5 font-medium" x-text="formatMoney(previewCandidate.expected_ctc, previewCandidate.currency)"></dd></div>
                    <div><dt class="text-xs text-slate-500">Notice period</dt><dd class="mt-0.5 font-medium" x-text="previewCandidate.notice_period_days === null ? 'Not provided' : previewCandidate.notice_period_days + ' days'"></dd></div>
                    <div><dt class="text-xs text-slate-500">Recruiter</dt><dd class="mt-0.5 font-medium" x-text="previewCandidate.recruiter || 'Unassigned'"></dd></div>
                </dl>
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="skill in previewCandidate.skills" :key="skill">
                        <span class="rounded-md bg-violet-50 px-2 py-1 text-xs font-medium text-violet-800" x-text="skill"></span>
                    </template>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a :href="previewCandidate.profile_url" class="btn-primary">View full profile</a>
                    <template x-if="previewCandidate.resume_download_url">
                        <a :href="previewCandidate.resume_download_url" class="btn-secondary">Download resume</a>
                    </template>
                </div>
            </div>
        </template>
    </section>
</div>
</body>
</html>
