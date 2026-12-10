@php
    $whatsappSender = auth()->user();
    $whatsappTemplates = app(\App\Services\WhatsAppSchedulingService::class)->templateOptions($whatsappSender);
    $oldMessages = array_values(array_filter((array) old('whatsapp_messages', []), fn ($row) => is_array($row)
        && is_string($row['template'] ?? null) && is_string($row['send_at'] ?? null)));
    $showWhatsAppSetup = $whatsappSender->whatsapp_sender_number && $whatsappTemplates !== [];
@endphp

@if($showWhatsAppSetup)
    <details class="rounded-lg border border-slate-200 p-3" @if($oldMessages !== []) open @endif
             x-data="{ rows: @js($oldMessages), nextId: {{ count($oldMessages) }},
                init() { this.rows = this.rows.map((row, id) => ({ ...row, id })); },
                get hasInterview() { return this.rows.some(row => row.template.startsWith('interview_')); } }">
        <summary class="cursor-pointer font-semibold text-slate-700">Schedule WhatsApp messages</summary>
        <p class="mt-2 text-xs text-slate-500">From {{ $whatsappSender->whatsapp_sender_number }}. All times are in IST.</p>
        <div class="mt-3 space-y-3" x-show="hasInterview">
            <label class="block">Interview date and time
                <input type="datetime-local" name="whatsapp_interview_at" value="{{ old('whatsapp_interview_at') }}"
                       :required="hasInterview" :disabled="!hasInterview" class="field mt-1 text-xs">
            </label>
            <label class="block">Location or meeting link
                <input type="text" name="whatsapp_interview_details" value="{{ old('whatsapp_interview_details') }}"
                       :required="hasInterview" :disabled="!hasInterview" maxlength="500" class="field mt-1 text-xs">
            </label>
        </div>
        <template x-for="(row, index) in rows" :key="row.id">
            <fieldset class="mt-3 space-y-2 rounded-lg border border-slate-200 p-3">
                <label class="block">Message template
                    <select :name="'whatsapp_messages[' + index + '][template]'" x-model="row.template" required class="field mt-1 text-xs">
                        @foreach($whatsappTemplates as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">Send date and time
                    <input type="datetime-local" :name="'whatsapp_messages[' + index + '][send_at]'" x-model="row.send_at"
                           required class="field mt-1 text-xs">
                </label>
                <button type="button" @click="rows.splice(index, 1)" class="text-xs font-semibold text-rose-700">Remove message</button>
            </fieldset>
        </template>
        <label class="mt-3 flex items-start gap-2 text-xs" x-show="rows.length">
            <input type="checkbox" name="whatsapp_opt_in" value="1" @checked(old('whatsapp_opt_in'))
                   :disabled="rows.length === 0" class="mt-0.5">
            Record WhatsApp permission for this mobile number if the candidate has agreed and it hasn’t been recorded yet.
        </label>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <button type="button" x-show="rows.length < 10"
                    @click="rows.push({ id: nextId++, template: @js(array_key_first($whatsappTemplates)), send_at: '' })"
                    class="btn-secondary text-xs">Add message</button>
            <a href="{{ route('whatsapp.scheduled.index') }}" class="text-xs font-medium text-sky-700 hover:underline">View scheduled messages</a>
        </div>
    </details>
@elseif($whatsappSender->hasPermission('candidates.create'))
    <p class="text-xs text-slate-500">WhatsApp scheduling becomes available after your sender and templates are configured.</p>
@endif
