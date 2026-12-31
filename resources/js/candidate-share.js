const pendingStates = ['queued', 'sending', 'checking'];
const completedStates = ['smtp_accepted', 'simulated_local', 'failed'];

async function request(url, body = null) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), body ? 30000 : 8000);
    try {
        const response = await fetch(url, {
            method: body ? 'POST' : 'GET',
            body,
            cache: 'no-store',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });
        if (response.redirected || [401, 419].includes(response.status)) {
            return { error: 'Your session has expired. Sign in again to continue.' };
        }
        if (response.status === 403) return { error: 'You do not have access to this selection.' };
        if (response.status === 413) return { error: 'The upload is too large. Choose a smaller file.' };
        const data = await response.json();
        if (response.status === 422) {
            return { error: Object.values(data.errors || {}).flat()[0] || 'Please check the email fields.' };
        }
        if (!response.ok || !data.id || ![...pendingStates, ...completedStates].includes(data.status)) {
            throw new Error('Share status unavailable');
        }
        return data;
    } finally {
        clearTimeout(timeout);
    }
}

export function createCandidateShare(options) {
    let timer;
    let deadline;
    let attempts;
    let failures;
    let destroyed = false;
    let submittedIds = [];
    let submittedFile;
    let requestId;

    return {
        ...options,
        sharedIds: new Set(options.sharedIds),
        candidateSearch: '',
        submittedHere: false,
        get unsharedIds() {
            return this.allIds.filter(id => !this.sharedIds.has(id));
        },
        get pending() {
            return pendingStates.includes(this.liveStatus);
        },
        get busy() {
            return this.liveStatus === 'submitting' || this.pending;
        },
        init() {
            if (this.pending) this.trackDelivery();
        },
        destroy() {
            destroyed = true;
            clearTimeout(timer);
        },
        async submitShare(form) {
            if (this.busy || !this.selectedIds.length) return;
            const body = new FormData(form);
            submittedIds = [...this.selectedIds];
            submittedFile = this.$refs.extra.files[0];
            body.delete('application_ids[]');
            submittedIds.forEach(id => body.append('application_ids[]', id));
            requestId ??= crypto.randomUUID?.();
            if (requestId) body.set('request_id', requestId);

            this.liveId = null;
            this.liveStatus = 'submitting';
            this.liveMessage = submittedFile ? 'Uploading attachment…' : 'Submitting email…';
            this.liveSentAt = '';
            this.submittedHere = true;
            let result;
            try {
                result = await request(form.action, body);
            } catch {
                // A lost HTTP response does not mean the server missed the request.
                if (!requestId) return this.statusUnavailable();
                this.liveStatus = 'checking';
                this.liveMessage = 'Checking whether the email was queued…';
                return this.trackDelivery();
            }
            if (result.error) {
                requestId = null;
                this.liveStatus = 'failed';
                this.liveMessage = result.error;
                return;
            }
            this.applyStatus(result);
            if (this.pending) this.trackDelivery();
        },
        trackDelivery() {
            clearTimeout(timer);
            deadline = Date.now() + 130000;
            attempts = failures = 0;
            if (this.liveStatus === 'unknown') {
                this.liveStatus = 'checking';
                this.liveMessage = 'Checking delivery status…';
                return this.pollDeliveryStatus();
            }
            timer = setTimeout(() => this.pollDeliveryStatus(), 800);
        },
        async pollDeliveryStatus() {
            if (destroyed || !this.pending) return;
            const url = new URL(this.statusUrl);
            if (this.liveId) url.searchParams.set('id', this.liveId);
            else if (requestId) url.searchParams.set('request_id', requestId);
            else return this.statusUnavailable();

            let result;
            try {
                result = await request(url);
            } catch {
                failures++;
            }
            if (destroyed) return;
            if (result?.error) return this.statusUnavailable(result.error);
            if (result) {
                failures = 0;
                this.applyStatus(result);
            }
            if (!this.pending) return;
            if (Date.now() >= deadline || failures >= 3) return this.statusUnavailable();
            timer = setTimeout(() => this.pollDeliveryStatus(), ++attempts < 5 ? 1500 : 4000);
        },
        statusUnavailable(message) {
            this.liveStatus = 'unknown';
            this.liveMessage = message || 'Delivery is unconfirmed. Check status or the sender’s Sent folder before resending.';
        },
        applyStatus(data) {
            this.liveId = data.id;
            this.liveStatus = data.status;
            this.liveMessage = data.message;
            this.liveSentAt = data.sent_at || '';
            this.hasSavedTemplate = true;
            if (this.pending) return;
            requestId = null;
            if (data.status === 'failed') return;

            const shared = new Set(data.shared_ids.map(Number));
            const rows = Array.from(this.$refs.unsharedRows.rows).filter(row => shared.has(Number(row.dataset.id)));
            this.$refs.sharedRows.prepend(...rows);
            this.sharedIds = new Set(this.allIds.filter(id => shared.has(id)));
            this.selectedIds = this.selectedIds.filter(id => !submittedIds.includes(id));
            if (submittedFile && this.$refs.extra.files[0] === submittedFile) this.$refs.extra.value = '';
        },
        matchesSearch(haystack) {
            const q = this.candidateSearch.trim().toLowerCase();
            return !q || haystack.includes(q);
        },
        toggleAll(checked) {
            this.selectedIds = checked ? [...this.allIds] : [];
        },
        selectUnshared() {
            this.selectedIds = this.unsharedIds;
        },
        clearSelection() {
            this.selectedIds = [];
        },
        toggleOne(id, checked) {
            if (!checked) this.selectedIds = this.selectedIds.filter(value => value !== id);
            else if (!this.selectedIds.includes(id)) this.selectedIds.push(id);
        },
        toggleRow(id) {
            this.toggleOne(id, !this.selectedIds.includes(id));
        },
    };
}
