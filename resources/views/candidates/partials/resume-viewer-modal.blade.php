{{-- Reusable Inline Resume Preview Modal (View without downloading!) --}}
<div x-show="resumeModal !== null"
     x-cloak
     role="dialog"
     aria-modal="true"
     aria-label="Resume Preview"
     @keydown.escape.window="resumeModal = null"
     class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-3 sm:p-5">
    <template x-if="resumeModal">
        <div @click.away="resumeModal = null"
             class="flex h-[90vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-5 py-3 text-xs">
                <div class="min-w-0">
                    <div class="truncate text-sm font-bold text-slate-900" x-text="resumeModal.title || 'Resume Preview'"></div>
                    <div class="truncate text-[11px] text-slate-500" x-text="resumeModal.filename || ''"></div>
                </div>
                <div class="flex items-center gap-2">
                    <a :href="resumeModal.preview_url" target="_blank"
                       class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-100">
                        ↗ Open in New Tab
                    </a>
                    <a :href="resumeModal.download_url"
                       class="rounded-lg bg-violet-600 px-3 py-1.5 font-semibold text-white hover:bg-violet-700">
                        ⬇ Download
                    </a>
                    <button type="button" @click="resumeModal = null" class="rounded-lg p-1.5 text-base font-bold text-rose-600 hover:bg-rose-50" aria-label="Close">✕</button>
                </div>
            </div>

            <div class="flex-1 bg-slate-100">
                <iframe :src="resumeModal.preview_url"
                        class="h-full w-full border-0 bg-white"
                        title="Candidate Resume Preview"></iframe>
            </div>
        </div>
    </template>
</div>
