import Alpine from 'alpinejs';
import { createCandidateShare } from './candidate-share.js';

window.Alpine = Alpine;

function responseError(response) {
    if (response.status === 401 || response.status === 419 || response.redirected) {
        return 'Your session has expired. Sign in again to continue.';
    }
    if (response.status === 403) return 'You do not have access to this record.';
    return 'We could not load this information. Please try again.';
}

export function createOrbitShell() {
    let searchController;
    let previewController;
    let previousFocus;

    return {
        sidebarCollapsed: false,
        mobileMenuOpen: false,
        commandPaletteOpen: false,
        quickCreateOpen: false,
        searchQuery: '',
        searchResults: [],
        searchLoading: false,
        searchError: '',
        previewDrawerOpen: false,
        previewCandidate: null,
        previewLoading: false,
        previewError: '',
        init() {
            this.onKeydown = (event) => {
                if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                    event.preventDefault();
                    this.commandPaletteOpen ? this.closeSearch() : this.openSearch();
                }
                if (event.key === 'Escape') {
                    if (this.commandPaletteOpen) this.closeSearch();
                    if (this.previewDrawerOpen) this.closePreview();
                    this.quickCreateOpen = false;
                    this.mobileMenuOpen = false;
                }
            };
            window.addEventListener('keydown', this.onKeydown);
        },
        destroy() {
            window.removeEventListener('keydown', this.onKeydown);
            searchController?.abort();
            previewController?.abort();
        },
        openSearch() {
            previousFocus = document.activeElement;
            this.commandPaletteOpen = true;
            this.$nextTick(() => this.$refs.globalSearchInput?.focus());
        },
        closeSearch() {
            this.commandPaletteOpen = false;
            searchController?.abort();
            this.searchLoading = false;
            previousFocus?.focus();
        },
        closePreview() {
            this.previewDrawerOpen = false;
            previewController?.abort();
            this.previewLoading = false;
            previousFocus?.focus();
        },
        async performGlobalSearch() {
            searchController?.abort();
            const q = this.searchQuery.trim();
            this.searchError = '';
            this.searchResults = [];
            if (q.length < 2) {
                this.searchLoading = false;
                return;
            }
            const controller = new AbortController();
            searchController = controller;
            this.searchLoading = true;
            try {
                const response = await fetch(`/global-search?q=${encodeURIComponent(q)}`, {
                    headers: { Accept: 'application/json' }, signal: controller.signal,
                });
                if (!response.ok || response.redirected) throw new Error(responseError(response));
                const data = await response.json();
                if (searchController === controller) this.searchResults = data.results || [];
            } catch (error) {
                if (error.name !== 'AbortError' && searchController === controller) {
                    this.searchError = error instanceof TypeError ? 'Connection lost. Check your internet and try again.' : error.message;
                }
            } finally {
                if (searchController === controller) this.searchLoading = false;
            }
        },
        async openCandidatePreview(candidateId) {
            previewController?.abort();
            previousFocus = document.activeElement;
            this.previewDrawerOpen = true;
            this.previewLoading = true;
            this.previewCandidate = null;
            this.previewError = '';
            const controller = new AbortController();
            previewController = controller;
            this.$nextTick(() => document.querySelector('[aria-label="Close preview"]')?.focus());
            try {
                const response = await fetch(`/candidates/${candidateId}/preview`, {
                    headers: { Accept: 'application/json' }, signal: controller.signal,
                });
                if (!response.ok || response.redirected) throw new Error(responseError(response));
                const data = await response.json();
                if (previewController === controller) this.previewCandidate = data;
            } catch (error) {
                if (error.name !== 'AbortError' && previewController === controller) this.previewError = error instanceof TypeError ? 'Connection lost. Close this preview and try again.' : error.message;
            } finally {
                if (previewController === controller) this.previewLoading = false;
            }
        },
        formatMoney(value, currency = 'INR') {
            if (value === null || value === undefined || value === '') return 'Not provided';
            try {
                return new Intl.NumberFormat('en-IN', { style: 'currency', currency: currency || 'INR', maximumFractionDigits: 0 }).format(value);
            } catch {
                return `${value} ${currency || ''}`.trim();
            }
        },
    };
}

function createResumeAutofill() {
    let pendingRequest;
    const autofilled = new Map();
    const edited = new Set();
    let expManuallyEdited = false;
    let acadManuallyEdited = false;
    let lastParsedData = null;

    const flashField = (field) => {
        if (!field || !field.classList) return;
        field.classList.add('ring-2', 'ring-emerald-400/70', 'bg-emerald-50/40', 'transition-colors');
        setTimeout(() => {
            field.classList.remove('ring-2', 'ring-emerald-400/70', 'bg-emerald-50/40');
        }, 1600);
    };

    const normalizeExperienceRow = (exp) => ({
        company: String(exp?.company ?? ''),
        title: String(exp?.title ?? ''),
        location: String(exp?.location ?? ''),
        from: String(exp?.from ?? ''),
        until: String(exp?.until ?? ''),
    });

    const normalizeAcademicRow = (acad) => ({
        education: String(acad?.education ?? ''),
        college: String(acad?.college ?? ''),
        passing_year: String(acad?.passing_year ?? ''),
    });

    return {
        parsingResume: false,
        dragActive: false,
        selectedFileName: '',
        detectedBadges: [],
        parseMessage: '',
        parseNotice: '',
        parseError: '',
        experiences: [normalizeExperienceRow()],
        academics: [{ education: '', college: '', passing_year: '' }],
        init() {
            this.$el.addEventListener('input', this.trackEdit);
            this.$el.addEventListener('manual-edit', this.trackManualEvent);
        },
        destroy() {
            pendingRequest?.abort();
            this.$el.removeEventListener('input', this.trackEdit);
            this.$el.removeEventListener('manual-edit', this.trackManualEvent);
        },
        addExperience() {
            expManuallyEdited = true;
            this.experiences.push(normalizeExperienceRow());
        },
        removeExperience(index) {
            expManuallyEdited = true;
            this.experiences.splice(index, 1);
            if (this.experiences.length === 0) {
                this.experiences.push(normalizeExperienceRow());
            }
        },
        addAcademic() {
            acadManuallyEdited = true;
            this.academics.push({ education: '', college: '', passing_year: '' });
        },
        removeAcademic(index) {
            acadManuallyEdited = true;
            this.academics.splice(index, 1);
            if (this.academics.length === 0) {
                this.academics.push({ education: '', college: '', passing_year: '' });
            }
        },
        trackEdit(event) {
            if (event.isTrusted && event.target.type !== 'file') {
                const name = event.target.name || '';
                if (name.startsWith('experiences[')) {
                    expManuallyEdited = true;
                } else if (name.startsWith('academics[')) {
                    acadManuallyEdited = true;
                } else {
                    edited.add(event.target);
                    autofilled.delete(event.target);
                }
            }
        },
        trackManualEvent(event) {
            if (event.target && event.target.type !== 'file') {
                edited.add(event.target);
                autofilled.delete(event.target);
            }
        },
        handleDrop(event) {
            this.dragActive = false;
            const file = event.dataTransfer?.files?.[0];
            if (!file) return;
            const form = this.$el.tagName === 'FORM' ? this.$el : this.$el.closest('form');
            const input = form?.querySelector('input[type="file"][name="resume_file"]');
            if (input && typeof DataTransfer !== 'undefined') {
                const dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
                return;
            }
            if (form) {
                this.parseResumeFile(file, form);
            }
        },
        refillAllFromLastParse() {
            if (!lastParsedData) return;
            const form = this.$el.tagName === 'FORM' ? this.$el : this.$el.closest('form');
            if (!form) return;
            edited.clear();
            expManuallyEdited = false;
            acadManuallyEdited = false;
            this.applyParsedFields(form, lastParsedData, true);
        },
        applyParsedFields(form, data, forceOverwrite = false) {
            const {
                detected_fields: detected,
                parse_notice: parseNotice,
                experiences: parsedExperiences,
                academics: parsedAcademics,
                ...fields
            } = data;

            let keptManualCount = 0;
            for (const [name, value] of Object.entries(fields)) {
                if ((typeof value !== 'string' && typeof value !== 'number') || value === '') continue;
                const field = form.elements.namedItem(name);
                if (!field) continue;
                if (!forceOverwrite && (edited.has(field) || field.value !== '')) {
                    keptManualCount++;
                    continue;
                }

                field.value = String(value);
                field.dispatchEvent(new Event('input', { bubbles: true }));
                autofilled.set(field, field.value);
                flashField(field);
                const details = field.closest('details');
                if (details) details.open = true;
            }

            const hasParsedExp = Array.isArray(parsedExperiences) && parsedExperiences.length > 0;
            if (hasParsedExp && (forceOverwrite || !expManuallyEdited)) {
                this.experiences = parsedExperiences.map(normalizeExperienceRow);
            } else if (hasParsedExp) {
                keptManualCount++;
            }

            // Auto-fill Academic Details
            const hasManualAcad = !forceOverwrite && acadManuallyEdited && this.academics.some((a) => (a.education || '').trim() !== '' || (a.college || '').trim() !== '');
            if (Array.isArray(parsedAcademics) && parsedAcademics.length > 0 && !hasManualAcad) {
                this.academics = parsedAcademics.map(normalizeAcademicRow);
            } else if (Array.isArray(parsedAcademics) && parsedAcademics.length > 0 && hasManualAcad) {
                keptManualCount++;
            }

            return { keptManualCount, detected, parseNotice };
        },
        async parseResume(event) {
            const form = event.currentTarget.form;
            const file = event.target.files?.[0] || null;
            await this.parseResumeFile(file, form);
        },
        async parseResumeFile(file, form) {
            pendingRequest?.abort();
            const reviewed = form.elements.resume_autofilled;
            if (reviewed) reviewed.value = '0';
            this.parseMessage = '';
            this.parseNotice = '';
            this.parseError = '';
            this.detectedBadges = [];
            lastParsedData = null;

            // Clear only values that came from the previous resume; preserve manually entered/edited values.
            for (const [field, value] of autofilled) {
                if (!edited.has(field) && field.value === value) {
                    field.value = '';
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }
            autofilled.clear();
            if (!expManuallyEdited) {
                this.experiences = [normalizeExperienceRow()];
            }
            if (!acadManuallyEdited) {
                this.academics = [{ education: '', college: '', passing_year: '' }];
            }

            if (!file) {
                this.selectedFileName = '';
                pendingRequest = null;
                this.parsingResume = false;
                return;
            }

            this.selectedFileName = file.name;
            const controller = new AbortController();
            pendingRequest = controller;
            this.parsingResume = true;
            const body = new FormData();
            body.append('resume_file', file);
            body.append('_token', form.elements._token.value);

            try {
                const response = await fetch(form.dataset.resumeParseUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body,
                    signal: controller.signal,
                });
                if (response.redirected || response.status === 419) throw new Error(responseError(response));

                const result = await response.json().catch(() => ({}));
                if (!response.ok || !result.data) {
                    throw new Error(result.errors?.resume_file?.[0] || result.message || 'Could not read the resume. Enter the candidate details below.');
                }
                if (pendingRequest !== controller) return;

                lastParsedData = result.data;

                const {
                    keptManualCount,
                    detected,
                    parseNotice,
                } = this.applyParsedFields(form, result.data, false);

                if (reviewed) reviewed.value = '1';
                this.detectedBadges = Array.isArray(detected) ? detected : [];

                const missing = [
                    ['full_name', 'name'],
                    ['mobile_number', 'mobile number'],
                ].filter(([key]) => !form.elements.namedItem(key)?.value.trim()).map(([, label]) => label);

                if (this.detectedBadges.length) {
                    const keptSuffix = keptManualCount > 0 ? ' Existing manual entries were kept.' : '';
                    this.parseMessage = 'Review the details found in the résumé before saving.' + keptSuffix;
                }
                if (parseNotice) {
                    this.parseNotice = parseNotice;
                } else if (missing.length) {
                    this.parseNotice = 'Please enter the candidate’s ' + missing.join(' and ') + '.';
                } else if (!this.detectedBadges.length) {
                    this.parseNotice = 'No candidate details could be confirmed from this résumé.';
                }
            } catch (error) {
                if (error.name !== 'AbortError' && pendingRequest === controller) {
                    this.parseError = error instanceof TypeError ? 'Could not reach the server. Re-select the resume to try again.' : error.message;
                }
            } finally {
                if (pendingRequest === controller) {
                    pendingRequest = null;
                    this.parsingResume = false;
                }
            }
        },
    };
}

function createAdminAssistant() {
    return {
        message: '',
        file: null,
        history: [],
        context: {},
        nextEntryId: 0,
        suggestions: ['Run Full ATS Check', 'Check Duplicates', 'Storage & Backups', 'Bulk Imports', 'What needs attention?', 'Aaj ke interviews'],
        result: null,
        profile: {},
        jobId: '',
        candidateId: '',
        stage: '',
        busy: false,
        error: '',
        done: null,
        init() {
            if (this.$root.dataset.openCheck === '1') {
                this.runFullCheck();
            } else if (this.$root.dataset.openBrief === '1') {
                this.ask('What needs attention?');
            }
        },
        async runFullCheck() {
            if (this.busy) return;
            const url = this.$root.dataset.runCheckUrl;
            if (!url) {
                this.ask('Run Full ATS Check');
                return;
            }
            this.busy = true;
            this.error = '';
            try {
                const result = await this.request(url, new FormData());
                this.suggestions = result.suggestions || ['Check Duplicates', 'Storage & Backups', 'Bulk Imports', 'What needs attention?'];
                this.appendReply('Run Full ATS Check (10-point live diagnostics)', result);
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
            }
        },
        appendReply(question, reply) {
            const { message, metrics, records, health, link } = reply;
            this.history = [...this.history.slice(-11), {
                id: ++this.nextEntryId, question, reply: { message, metrics, records, health, link },
            }];
            this.$nextTick(() => {
                const log = this.$refs.conversation;
                if (log) log.scrollTop = log.scrollHeight;
            });
        },
        attach(event) {
            this.file = event.target.files[0] || null;
            this.result = null;
            this.profile = {};
            this.jobId = '';
            this.candidateId = '';
            this.stage = '';
            this.error = '';
            this.done = null;
            if (this.file && !this.message.trim()) this.ask('');
        },
        clearFile() {
            this.$refs.resume.value = '';
            this.attach({ target: this.$refs.resume });
        },
        async request(url, form) {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: form,
            });
            if (response.redirected || response.status === 419 || response.status === 401) {
                throw new Error(responseError(response));
            }
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(Object.values(data.errors || {}).flat()[0] || responseError(response));
            }
            return data;
        },
        async ask(text = this.message, review = false) {
            if (this.busy) return;
            const command = text.trim();
            if (!review && !command && !this.file) return;
            this.busy = true;
            this.error = '';
            const form = new FormData();
            form.append('message', command);
            const usesResume = review || !command || /\b(?:add|move|place|assign|analyse|analyze|match|resume|résumé|upload|daal(?:o)?|dalo)\b/i.test(command);
            if (this.file && usesResume) form.append('resume_file', this.file);
            if (!review) {
                for (const [key, value] of Object.entries(this.context)) {
                    if (value) form.append('context[' + key + ']', value);
                }
            }
            if (review) {
                if (this.file && this.profile.experiences) {
                    for (const key of [
                        'full_name', 'mobile_number', 'email', 'current_location', 'total_experience', 'skills_csv',
                        'alternate_number', 'preferred_location', 'current_ctc', 'expected_ctc', 'notice_period_days',
                    ]) form.append('reviewed[' + key + ']', this.profile[key] ?? '');
                }
                if (this.jobId) form.append('job_id', this.jobId);
                if (this.candidateId) form.append('candidate_id', this.candidateId);
                if (this.stage) form.append('stage', this.stage);
            }
            try {
                const result = await this.request(this.$root.dataset.previewUrl, form);
                if (result.read_only) {
                    this.context = result.context || {};
                } else {
                    this.result = result;
                    this.done = null;
                    this.context = {};
                    if (result.profile) this.profile = { ...result.profile, ...this.profile };
                    if (result.job) this.jobId = String(result.job.id);
                    if (result.stage) this.stage = result.stage;
                    if (result.draft?.candidate_id) this.candidateId = String(result.draft.candidate_id);
                }
                this.suggestions = result.suggestions || ['Run Full ATS Check', 'Check Duplicates', 'Storage & Backups', 'What needs attention?'];
                this.appendReply(command || (review ? 'Review candidate placement' : 'Analyse résumé'), result);
                if (command === this.message.trim()) this.message = '';
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
            }
        },
        chooseJob(id) {
            this.jobId = String(id);
            this.ask('', true);
        },
        chooseCandidate(id) {
            this.candidateId = String(id);
            this.ask('', true);
        },
        invalidateDraft() {
            if (this.result?.draft) this.result.draft = null;
            this.done = null;
        },
        async confirm() {
            const draft = this.result?.draft;
            if (this.busy || !draft) return;
            const existing = draft.candidate_id !== null;
            const form = new FormData();
            form.append('assistant_token', draft.token);
            if (!existing) {
                if (!this.file || !this.profile.full_name?.trim() || !this.profile.mobile_number?.trim()) {
                    this.error = 'Enter the candidate’s name and mobile number before confirming.';
                    return;
                }
                form.append('resume_file', this.file);
                form.append('resume_autofilled', '1');
                form.append('source', 'ATS Assistant');
                for (const key of [
                    'full_name', 'mobile_number', 'alternate_number', 'email', 'current_location', 'preferred_location',
                    'total_experience', 'relevant_experience', 'current_ctc', 'expected_ctc', 'notice_period_days',
                    'skills_csv', 'linkedin_url', 'naukri_url', 'portfolio_url',
                ]) form.append(key, this.profile[key] ?? '');
                for (const collection of ['experiences', 'academics']) {
                    (this.profile[collection] || []).slice(0, 10).forEach((row, index) => {
                        for (const [key, value] of Object.entries(row)) form.append(collection + '[' + index + '][' + key + ']', value ?? '');
                    });
                }
            }
            this.busy = true;
            this.error = '';
            try {
                this.done = await this.request(existing ? this.$root.dataset.confirmUrl : this.$root.dataset.storeUrl, form);
                this.result = null;
                this.file = null;
                this.profile = {};
                this.jobId = '';
                this.candidateId = '';
                this.stage = '';
                this.$refs.resume.value = '';
                this.appendReply('Confirm placement', this.done);
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
            }
        },
    };
}

document.addEventListener('alpine:init', () => {
    Alpine.data('candidateShare', createCandidateShare);
    Alpine.data('adminAssistant', createAdminAssistant);
    Alpine.data('orbitShell', createOrbitShell);
    Alpine.data('resumeAutofill', createResumeAutofill);
});
Alpine.start();

// Native form submission stays server-confirmed; prevent accidental double clicks.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() === 'get' || event.defaultPrevented) return;
    if (form.dataset.allowRepeat === 'true') return;
    if (form.dataset.submitting === 'true') {
        event.preventDefault();
        return;
    }
    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    setTimeout(() => form.querySelectorAll('button[type="submit"]').forEach((button) => {
        button.disabled = true;
    }), 0);
});
window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submitting]').forEach((form) => {
        delete form.dataset.submitting;
        form.removeAttribute('aria-busy');
        form.querySelectorAll('button[type="submit"]').forEach((button) => { button.disabled = false; });
    });
});

// Associate legacy labels with their fields without changing request names.
document.querySelectorAll('label:not([for])').forEach((label, index) => {
    const field = label.nextElementSibling;
    if (field?.matches('input, select, textarea')) {
        field.id ||= `field-${index}`;
        label.htmlFor = field.id;
    }
});

// Validate file selections before form-specific upload handlers run.
document.addEventListener('change', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.files?.length) return;

    const maxBytes = Number(document.body?.dataset?.maxUploadBytes || 5242880);
    const maxMb = document.body?.dataset?.maxUploadMb || (maxBytes / 1048576).toFixed(1);
    const allowedExt = (document.body?.dataset?.allowedExtensions || 'pdf,doc,docx,rtf,txt,png,jpg,jpeg,csv,xlsx')
        .split(',')
        .map((s) => s.trim().toLowerCase())
        .filter(Boolean);

    let alertEl = input.parentElement?.querySelector('[data-file-guard-alert]');
    const showGuardError = (msg) => {
        if (!alertEl && input.parentElement) {
            alertEl = document.createElement('p');
            alertEl.setAttribute('data-file-guard-alert', '1');
            alertEl.setAttribute('role', 'alert');
            alertEl.className = 'mt-1.5 rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-semibold text-rose-700';
            input.insertAdjacentElement('afterend', alertEl);
        }
        if (alertEl) alertEl.textContent = msg;
    };

    if (alertEl) alertEl.remove();

    for (const file of input.files) {
        const ext = (file.name.split('.').pop() || '').toLowerCase();
        if (allowedExt.length && !allowedExt.includes(ext)) {
            input.value = '';
            showGuardError(`Blocked: ".${ext}" files are not allowed. Allowed: ${allowedExt.join(', ').toUpperCase()}.`);
            return;
        }
        if (file.size > maxBytes) {
            const actualMb = (file.size / 1048576).toFixed(2);
            input.value = '';
            showGuardError(`Blocked: "${file.name}" (${actualMb} MB) exceeds the ${maxMb} MB maximum file size limit.`);
            return;
        }
    }
}, true);

// Keep keyboard focus within an open dialog.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Tab') return;
    const dialog = [...document.querySelectorAll('[data-focus-dialog], [role="dialog"]')].find((element) => element.getClientRects().length);
    if (!dialog) return;
    const focusable = [...dialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select, textarea, [tabindex="0"]')].filter((element) => element.getClientRects().length);
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (!dialog.contains(document.activeElement) || (event.shiftKey && document.activeElement === first)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
});
