import Alpine from 'alpinejs';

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
        parseDurationMs: 0,
        detectedBadges: [],
        parseMessage: '',
        parseNotice: '',
        parseError: '',
        experiences: [{ company: '', title: '', from: '', until: '' }],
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
            this.experiences.push({ company: '', title: '', from: '', until: '' });
        },
        removeExperience(index) {
            expManuallyEdited = true;
            this.experiences.splice(index, 1);
            if (this.experiences.length === 0) {
                this.experiences.push({ company: '', title: '', from: '', until: '' });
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
                text_status: status,
                is_image_only: isImageOnly,
                is_encrypted: isEncrypted,
                ocr_available: ocrAvailable,
                used_ocr: usedOcr,
                parse_notice: parseNotice,
                latest_experience: latestExp,
                experiences: parsedExperiences,
                academics: parsedAcademics,
                ...fields
            } = data;

            let keptManualCount = 0;
            for (const [name, value] of Object.entries(fields)) {
                if (value === null || value === '' || typeof value === 'object') continue;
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

            // Auto-fill ONLY the 1 latest previous company into Experiences (Total Experience already sums all companies)
            const chosenLatest = latestExp || (Array.isArray(parsedExperiences) && parsedExperiences.length > 0 ? parsedExperiences[0] : null);
            const hasManualExp = !forceOverwrite && expManuallyEdited && this.experiences.some((e) => (e.company || '').trim() !== '' || (e.title || '').trim() !== '');
            if (chosenLatest && !hasManualExp) {
                this.experiences = [normalizeExperienceRow(chosenLatest)];
            } else if (chosenLatest && hasManualExp) {
                keptManualCount++;
            }

            // Auto-fill Academic Details
            const hasManualAcad = !forceOverwrite && acadManuallyEdited && this.academics.some((a) => (a.education || '').trim() !== '' || (a.college || '').trim() !== '');
            if (Array.isArray(parsedAcademics) && parsedAcademics.length > 0 && !hasManualAcad) {
                this.academics = parsedAcademics.map(normalizeAcademicRow);
            } else if (Array.isArray(parsedAcademics) && parsedAcademics.length > 0 && hasManualAcad) {
                keptManualCount++;
            }

            return { keptManualCount, detected, status, isImageOnly, isEncrypted, ocrAvailable, usedOcr, parseNotice, fields };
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
            this.parseDurationMs = 0;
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
                this.experiences = [{ company: '', title: '', from: '', until: '' }];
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
            const startedAt = performance.now();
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

                this.parseDurationMs = Math.max(1, Math.round(performance.now() - startedAt));
                lastParsedData = result.data;

                const {
                    keptManualCount,
                    detected,
                    status,
                    isImageOnly,
                    ocrAvailable,
                    usedOcr,
                    parseNotice,
                    fields,
                } = this.applyParsedFields(form, result.data, false);

                if (reviewed) reviewed.value = '1';
                this.detectedBadges = Array.isArray(detected) ? detected : [];

                const nameField = form.elements.namedItem('full_name');
                const missingName = (!fields.full_name || fields.full_name === '') && (!nameField || nameField.value.trim() === '');

                if (this.detectedBadges.length) {
                    const ocrSuffix = usedOcr ? ' (via local OCR)' : '';
                    const keptSuffix = keptManualCount > 0 ? ' Existing manual entries were kept.' : '';
                    this.parseMessage = `Auto-filled ${this.detectedBadges.length} fields in ${this.parseDurationMs}ms${ocrSuffix}.${keptSuffix}`;
                    if (missingName) {
                        this.parseNotice = "Please enter the candidate's name.";
                    }
                } else if (parseNotice) {
                    this.parseNotice = parseNotice;
                } else if (status === 'unreadable' && /\.pdf$/i.test(file.name)) {
                    this.parseNotice = isImageOnly && !ocrAvailable
                        ? 'This PDF appears to be image-only (scanned) and local OCR is not installed. Enter the candidate details manually below.'
                        : 'No readable text found in this PDF. Upload a text-based copy or enter the details manually.';
                } else if (missingName) {
                    this.parseNotice = "Please enter the candidate's name.";
                } else {
                    this.parseNotice = 'Resume attached, but no candidate fields were confidently detected. Enter the details manually below.';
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

document.addEventListener('alpine:init', () => {
    Alpine.data('orbitShell', createOrbitShell);
    Alpine.data('resumeAutofill', createResumeAutofill);
});
Alpine.start();

// Native form submission stays server-confirmed; prevent accidental double clicks.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() === 'get' || event.defaultPrevented) return;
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
