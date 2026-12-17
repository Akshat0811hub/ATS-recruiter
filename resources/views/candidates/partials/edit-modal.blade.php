{{-- Reusable IntelloHire-Style Edit Candidate Modal (Screenshots 3 & 4) --}}
@php
    $editMandatoryFields = \App\Models\Candidate::editProfileMandatoryFields();
    $editDefaultMandatoryFields = \App\Models\Candidate::editProfileDefaultMandatoryFields();
    $canConfigureEditFields = (bool) auth()->user()?->isSuperAdmin();
@endphp
<div x-show="editCandidate !== null"
     x-cloak
     role="dialog"
     aria-modal="true"
     aria-label="Edit Candidate"
     @keydown.escape.window="editCandidate = null"
     class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-3 sm:p-5">
    <template x-if="editCandidate">
        <div @click.away="editCandidate = null"
             x-data="{
                 mandatoryFields: @js($editMandatoryFields),
                 defaultMandatoryFields: @js($editDefaultMandatoryFields),
                 configuringMandatory: false,
                 savingMandatory: false,
                 mandatoryStatus: '',
                 mandatoryError: '',
                 req(key) {
                     return !!this.mandatoryFields[key];
                 },
                 hasAnyExpMandatory() {
                     return this.req('exp_company') || this.req('exp_title') || this.req('exp_from') || this.req('exp_until') || this.req('exp_location');
                 },
                 hasAnyAcadMandatory() {
                     return this.req('acad_education') || this.req('acad_college') || this.req('acad_passing_year');
                 },
                 @if($canConfigureEditFields)
                 async persistMandatoryFields(previousSnapshot) {
                     this.savingMandatory = true;
                     this.mandatoryStatus = '';
                     this.mandatoryError = '';
                     try {
                         const res = await fetch('{{ route('admin.settings.candidate-edit-fields') }}', {
                             method: 'PUT',
                             headers: {
                                 'Content-Type': 'application/json',
                                 'Accept': 'application/json',
                                 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
                             },
                             body: JSON.stringify({ fields: this.mandatoryFields }),
                         });
                         const json = await res.json().catch(() => ({}));
                         if (!res.ok || !json.fields) {
                             throw new Error(json.message || 'Could not save mandatory field settings.');
                         }
                         this.mandatoryFields = { ...json.fields };
                         this.mandatoryStatus = 'Saved for all recruiters ✓';
                     } catch (err) {
                         if (previousSnapshot) {
                             this.mandatoryFields = previousSnapshot;
                         }
                         this.mandatoryError = err?.message || 'Could not save mandatory field settings.';
                     } finally {
                         this.savingMandatory = false;
                     }
                 },
                 async toggleMandatory(key) {
                     if (key === 'full_name' || key === 'mobile_number' || this.savingMandatory) return;
                     const prev = { ...this.mandatoryFields };
                     this.mandatoryFields = { ...this.mandatoryFields, [key]: !this.mandatoryFields[key] };
                     await this.persistMandatoryFields(prev);
                 },
                 async resetMandatoryDefaults() {
                     if (this.savingMandatory) return;
                     const prev = { ...this.mandatoryFields };
                     this.mandatoryFields = { ...this.defaultMandatoryFields };
                     await this.persistMandatoryFields(prev);
                 },
                 @endif
             }"
             class="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
            {{-- Modal Header --}}
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-6 py-4">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-base font-bold text-slate-900">Edit Candidate</h2>
                    @if($canConfigureEditFields)
                        <button type="button"
                                @click="configuringMandatory = !configuringMandatory; mandatoryStatus = ''; mandatoryError = '';"
                                :class="configuringMandatory
                                    ? 'border-indigo-600 bg-indigo-600 text-white shadow-xs'
                                    : 'border-indigo-200 bg-indigo-50 text-indigo-700 hover:bg-indigo-100'"
                                class="inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-semibold transition">
                            <span x-show="!configuringMandatory">⚙ Edit Mandatory Fields</span>
                            <span x-show="configuringMandatory" x-cloak>✓ Done Configuring</span>
                        </button>
                    @endif
                </div>
                <button type="button" @click="editCandidate = null" class="rounded-lg p-1 text-lg font-bold text-rose-600 hover:bg-rose-50" aria-label="Close">✕</button>
            </div>

            {{-- Scrollable Form Body --}}
            <form method="POST"
                  :action="'{{ url('/candidates') }}/' + editCandidate.id"
                  enctype="multipart/form-data"
                  @submit="if (editParsingResume) $event.preventDefault()"
                  x-data="{
                      editParsingResume: false,
                      editResumeRequest: 0,
                      editAutofilled: {},
                      editDragActive: false,
                      editDetectedBadges: [],
                      editLastParsed: null,
                      editParseMessage: '',
                      editParseNotice: '',
                      init() {
                          if (!Array.isArray(editCandidate.experiences) || editCandidate.experiences.length === 0) {
                              editCandidate.experiences = [{ company: '', title: '', location: '', from: '', until: '' }];
                          }
                          if (!Array.isArray(editCandidate.academics) || editCandidate.academics.length === 0) {
                              editCandidate.academics = [{ education: '', college: '', passing_year: '' }];
                          }
                      },
                      destroy() {
                          this.editResumeRequest++;
                      },
                      setEditResumeField(key, value) {
                          const previous = editCandidate[key];
                          this.editAutofilled[key] = {
                              previous: this.editAutofilled[key] && JSON.stringify(previous) === this.editAutofilled[key].applied
                                  ? this.editAutofilled[key].previous : previous,
                              applied: JSON.stringify(value),
                          };
                          editCandidate[key] = value;
                      },
                      restoreEditResumeFields() {
                          for (const [key, values] of Object.entries(this.editAutofilled)) {
                              if (JSON.stringify(editCandidate[key]) === values.applied) {
                                  editCandidate[key] = values.previous;
                              }
                          }
                          this.editAutofilled = {};
                      },
                      applyEditParsed(d, overwrite = false) {
                          if (!d) return;
                          const setField = (key, val) => {
                              if (val === null || val === undefined || val === '') return;
                              if (overwrite || String(editCandidate[key] ?? '').trim() === '') {
                                  this.setEditResumeField(key, String(val));
                              }
                          };
                          setField('full_name', d.full_name);
                          setField('mobile_number', d.mobile_number);
                          setField('alternate_number', d.alternate_number);
                          setField('email', d.email);
                          setField('current_location', d.current_location);
                          setField('preferred_location', d.preferred_location);
                          setField('total_experience', d.total_experience);
                          setField('relevant_experience', d.relevant_experience);
                          setField('notice_period_days', d.notice_period_days);
                          setField('skills_csv', d.skills_csv);
                          setField('linkedin_url', d.linkedin_url);
                          setField('naukri_url', d.naukri_url);
                          setField('portfolio_url', d.portfolio_url);
                          setField('gender', d.gender);
                          if (d.current_ctc != null) setField('current_ctc_lakhs', Number((Number(d.current_ctc) / 100000).toFixed(2)));
                          if (d.expected_ctc != null) setField('expected_ctc_lakhs', Number((Number(d.expected_ctc) / 100000).toFixed(2)));
                          const hasFilledExp = Array.isArray(editCandidate.experiences) && editCandidate.experiences.some(e => (e.company || '').trim() !== '' || (e.title || '').trim() !== '');
                          if (Array.isArray(d.experiences) && d.experiences.length > 0 && (overwrite || !hasFilledExp)) {
                              this.setEditResumeField('experiences', d.experiences.map(exp => ({
                                  company: String(exp.company || ''),
                                  title: String(exp.title || ''),
                                  location: String(exp.location || ''),
                                  from: String(exp.from || ''),
                                  until: String(exp.until || ''),
                              })));
                          }
                          const hasFilledAcad = Array.isArray(editCandidate.academics) && editCandidate.academics.some(a => (a.education || '').trim() !== '' || (a.college || '').trim() !== '');
                          if (Array.isArray(d.academics) && d.academics.length > 0 && (overwrite || !hasFilledAcad)) {
                              this.setEditResumeField('academics', d.academics.map(a => ({
                                  education: String(a.education || ''),
                                  college: String(a.college || ''),
                                  passing_year: String(a.passing_year || ''),
                              })));
                          }
                      },
                      handleEditDrop(event) {
                          this.editDragActive = false;
                          const file = event.dataTransfer?.files?.[0];
                          if (!file) return;
                          const input = this.$refs.editResumeInput;
                          if (input && typeof DataTransfer !== 'undefined') {
                              const dt = new DataTransfer();
                              dt.items.add(file);
                              input.files = dt.files;
                          }
                          this.parseEditResumeFile(file);
                      },
                      async parseEditResume(event) {
                          const file = event.target.files?.[0];
                          await this.parseEditResumeFile(file);
                      },
                      async parseEditResumeFile(file) {
                          const request = ++this.editResumeRequest;
                          this.restoreEditResumeFields();
                          editCandidate.new_resume_name = file?.name ?? '';
                          this.editParsingResume = !!file;
                          this.editParseMessage = '';
                          this.editParseNotice = '';
                          this.editDetectedBadges = [];
                          this.editLastParsed = null;
                          if (!file) return;
                          this.setEditResumeField('resume_filename', file.name);
                          const fd = new FormData();
                          fd.append('resume_file', file);
                          fd.append('_token', document.querySelector('meta[name=csrf-token]')?.content || '');
                          try {
                              const res = await fetch('{{ route('candidates.parse-resume') }}', { method: 'POST', headers: { Accept: 'application/json' }, body: fd });
                              const json = await res.json().catch(() => ({}));
                              if (request !== this.editResumeRequest || !editCandidate) return;
                              const d = json.data;
                              if (!res.ok || !d) {
                                  this.editParseNotice = 'Resume attached. Review or edit details below.';
                                  return;
                              }
                              this.editLastParsed = d;
                              this.editDetectedBadges = Array.isArray(d.detected_fields) ? d.detected_fields : [];
                              this.applyEditParsed(d, false);
                              if (this.editDetectedBadges.length) {
                                  this.editParseMessage = 'Review the details found in the résumé before saving.';
                              }
                              this.editParseNotice = d.parse_notice || '';
                          } catch {
                              if (request === this.editResumeRequest) {
                                  this.editParseNotice = 'Resume attached. Review or edit details below.';
                              }
                          } finally {
                              if (request === this.editResumeRequest) {
                                  this.editParsingResume = false;
                              }
                          }
                      }
                  }"
                  class="flex flex-1 flex-col overflow-hidden text-xs">
                @csrf
                @method('PUT')
                <input type="hidden" name="_form" value="candidate_update">

                <div class="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                    {{-- Admin-Only In-Form Mandatory Field Configurator Banner --}}
                    @if($canConfigureEditFields)
                        <div x-show="configuringMandatory"
                             x-cloak
                             class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200 bg-indigo-50/90 px-4 py-3 text-xs text-indigo-950">
                            <div class="space-y-0.5">
                                <p class="font-bold text-indigo-900">Admin Mode: Configure Mandatory Fields</p>
                                <p class="text-[11px] text-indigo-700">Click the <span class="font-semibold text-rose-700">Required</span> / <span class="font-semibold text-slate-600">Optional</span> pill beside any field below. Changes save immediately and apply to all recruiters.</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span x-show="savingMandatory" x-cloak class="text-[11px] font-semibold text-indigo-700">Saving…</span>
                                <span x-show="mandatoryStatus && !savingMandatory" x-cloak x-text="mandatoryStatus" class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"></span>
                                <span x-show="mandatoryError" x-cloak x-text="mandatoryError" class="rounded-full bg-rose-100 px-2.5 py-0.5 text-[11px] font-bold text-rose-700"></span>
                                <button type="button"
                                        @click="resetMandatoryDefaults()"
                                        :disabled="savingMandatory"
                                        class="rounded-lg border border-indigo-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-indigo-800 transition hover:bg-indigo-100">
                                    ↺ Reset Defaults
                                </button>
                                <button type="button"
                                        @click="configuringMandatory = false"
                                        class="rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-bold text-white hover:bg-indigo-700">
                                    Done
                                </button>
                            </div>
                        </div>
                    @endif

                    {{-- Top Smart Resume Auto-Fetch Dropzone & Rename Strip --}}
                    <div @dragover.prevent="editDragActive = true"
                         @dragleave.prevent="editDragActive = false"
                         @drop.prevent="handleEditDrop($event)"
                         :class="editDragActive ? 'border-emerald-500 bg-emerald-50/70 ring-2 ring-emerald-300/60' : 'border-slate-200 bg-gradient-to-r from-slate-50 via-white to-emerald-50/40'"
                         class="space-y-2.5 rounded-xl border-2 border-dashed p-3.5 transition-all">
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-emerald-700">
                                <span x-show="!editParsingResume">⚡ Upload or Drop Resume (Auto-Fill)</span>
                                <span x-show="editParsingResume" x-cloak class="inline-flex items-center gap-1.5">
                                    <span class="h-3 w-3 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                                    Scanning Resume…
                                </span>
                                <input type="file" x-ref="editResumeInput" name="resume_file" accept=".pdf,.doc,.docx,.rtf,.txt" class="hidden"
                                       @change="parseEditResume($event)">
                            </label>
                            <template x-if="editCandidate.new_resume_name">
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold text-emerald-800" x-text="'✓ ' + editCandidate.new_resume_name"></span>
                            </template>
                            <template x-if="!editCandidate.new_resume_name && editCandidate.resume_url">
                                <a :href="editCandidate.resume_url" target="_blank" class="inline-flex items-center gap-1.5 font-semibold text-sky-600 hover:underline">
                                    <span x-text="editCandidate.resume_filename || 'View Current Resume'"></span>
                                    <span>↗</span>
                                </a>
                            </template>
                            <template x-if="editCandidate.resume_url || editCandidate.new_resume_name">
                                <div class="flex min-w-[220px] flex-1 items-center gap-2 sm:justify-end">
                                    <label class="whitespace-nowrap text-[11px] font-semibold text-slate-600">Rename Resume:</label>
                                    <input type="text"
                                           name="resume_display_name"
                                           x-model="editCandidate.resume_filename"
                                           placeholder="e.g. Priya_Yadav_Resume.pdf"
                                           class="field max-w-xs py-1 text-xs">
                                </div>
                            </template>
                        </div>
                        <div x-show="editParseMessage" x-cloak class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50/90 px-3 py-2 text-[11px] text-emerald-900">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span role="status" class="font-bold text-emerald-800" x-text="editParseMessage"></span>
                                <template x-for="badge in editDetectedBadges" :key="badge">
                                    <span class="rounded-full bg-white px-2 py-0.5 text-[10px] font-semibold text-emerald-700 ring-1 ring-emerald-200" x-text="'✓ ' + badge"></span>
                                </template>
                            </div>
                            <button type="button"
                                    x-show="editLastParsed"
                                    @click="applyEditParsed(editLastParsed, true); editParseMessage = 'Applied the details found in this résumé. Review and click Save.'"
                                    class="shrink-0 rounded-md border border-emerald-300 bg-white px-2.5 py-1 text-[10px] font-bold text-emerald-800 transition hover:bg-emerald-600 hover:text-white">
                                ↻ Overwrite All Fields
                            </button>
                        </div>
                        <p role="status" x-show="editParseNotice" x-cloak x-text="editParseNotice" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-[11px] font-semibold text-amber-800"></p>
                    </div>

                    @php
                        $adminToggle = function (string $key) use ($canConfigureEditFields): string {
                            if (! $canConfigureEditFields) {
                                return '';
                            }

                            return '<button type="button" x-show="configuringMandatory" x-cloak @click="toggleMandatory(\''.$key.'\')" :class="req(\''.$key.'\') ? \'border-rose-300 bg-rose-50 text-rose-700 hover:bg-rose-100\' : \'border-slate-300 bg-slate-100 text-slate-600 hover:bg-slate-200\'" class="ml-1.5 inline-flex items-center rounded-full border px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide transition" x-text="req(\''.$key.'\') ? \'Required\' : \'Optional\'"></button>';
                        };
                    @endphp

                    {{-- Row 1: Name, Phone, Email --}}
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Name <span class="text-rose-600">*</span></span>
                                @if($canConfigureEditFields)
                                    <span x-show="configuringMandatory" x-cloak class="ml-1.5 rounded-full bg-slate-100 px-1.5 py-0.5 text-[9px] font-semibold text-slate-500">Always Required</span>
                                @endif
                            </label>
                            <input type="text" name="full_name" x-model="editCandidate.full_name" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Phone <span class="text-rose-600">*</span></span>
                                @if($canConfigureEditFields)
                                    <span x-show="configuringMandatory" x-cloak class="ml-1.5 rounded-full bg-slate-100 px-1.5 py-0.5 text-[9px] font-semibold text-slate-500">Always Required</span>
                                @endif
                            </label>
                            <input type="tel" name="mobile_number" x-model="editCandidate.mobile_number" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Email <span x-show="req('email')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('email') !!}
                            </label>
                            <input type="email" name="email" x-model="editCandidate.email" :required="req('email')" class="field text-xs">
                        </div>
                    </div>

                    {{-- Row 2: Current City, Looking for Jobs In, Total Experience, Relevant Experience, Notice Period --}}
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-5">
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Current city <span x-show="req('current_location')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('current_location') !!}
                            </label>
                            <x-india-location-input name="current_location" model="editCandidate.current_location" requiredExpr="req('current_location')" placeholder="Type city/state (e.g. Delhi, Dehradun)..." />
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Looking for jobs in <span x-show="req('preferred_location')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('preferred_location') !!}
                            </label>
                            <x-india-location-input name="preferred_location" model="editCandidate.preferred_location" requiredExpr="req('preferred_location')" placeholder="Preferred city/state..." />
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Total experience (yrs) <span x-show="req('total_experience')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('total_experience') !!}
                            </label>
                            <input type="number" step="0.1" min="0" max="60" name="total_experience" x-model="editCandidate.total_experience" :required="req('total_experience')" placeholder="e.g. 2.5" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Relevant experience (yrs) <span x-show="req('relevant_experience')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('relevant_experience') !!}
                            </label>
                            <input type="number" step="0.1" min="0" max="60" name="relevant_experience" x-model="editCandidate.relevant_experience" :required="req('relevant_experience')" placeholder="e.g. 2.0" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Notice period (days) <span x-show="req('notice_period_days')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('notice_period_days') !!}
                            </label>
                            <input type="number" min="0" max="365" name="notice_period_days" x-model="editCandidate.notice_period_days" :required="req('notice_period_days')" placeholder="e.g. 30" class="field text-xs">
                        </div>
                    </div>

                    {{-- Row 3: Currency, Pay Duration, Current Salary (Lacs), Hike %, Expected Salary (Lacs) --}}
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-5">
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Currency <span x-show="req('currency')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('currency') !!}
                            </label>
                            <select name="currency" x-model="editCandidate.currency" :required="req('currency')" class="field text-xs">
                                <option value="INR">INR (Lacs)</option>
                                <option value="USD">USD</option>
                                <option value="AED">AED</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Pay Duration <span x-show="req('pay_duration')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('pay_duration') !!}
                            </label>
                            <select name="pay_duration" x-model="editCandidate.pay_duration" :required="req('pay_duration')" class="field text-xs">
                                <option value="Yearly">Yearly</option>
                                <option value="Monthly">Monthly</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Current Salary (Lacs) <span x-show="req('current_ctc_lakhs')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('current_ctc_lakhs') !!}
                            </label>
                            <input type="text" inputmode="decimal" name="current_ctc_lakhs" x-model="editCandidate.current_ctc_lakhs" :required="req('current_ctc_lakhs')"
                                   @input="
                                       editCandidate.current_ctc_lakhs = $event.target.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1');
                                       const cur = parseFloat(editCandidate.current_ctc_lakhs);
                                       const hike = parseFloat(editCandidate.hike_percent);
                                       if (!isNaN(cur) && cur > 0 && String(editCandidate.hike_percent).trim() !== '' && !isNaN(hike)) {
                                           editCandidate.expected_ctc_lakhs = String(Number((cur * (1 + hike / 100)).toFixed(2)));
                                       }
                                   "
                                   placeholder="e.g. 3.50" class="field text-xs">
                            <div class="mt-0.5 text-[10px] text-slate-400" x-show="editCandidate.current_ctc_lakhs !== '' && !isNaN(Number(editCandidate.current_ctc_lakhs))" x-text="'~₹' + Number(editCandidate.current_ctc_lakhs).toFixed(2) + ' L/Year'"></div>
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Hike (%) <span x-show="req('hike_percent')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('hike_percent') !!}
                            </label>
                            <input type="text" inputmode="decimal" name="hike_percent" x-model="editCandidate.hike_percent" :required="req('hike_percent')"
                                   @input="
                                       editCandidate.hike_percent = $event.target.value.replace(/[^0-9.-]/g, '').replace(/(?!^)-/g, '').replace(/(\..*)\./g, '$1');
                                       const cur = parseFloat(editCandidate.current_ctc_lakhs);
                                       const hike = parseFloat(editCandidate.hike_percent);
                                       if (!isNaN(cur) && cur > 0 && String(editCandidate.hike_percent).trim() !== '' && !isNaN(hike)) {
                                           editCandidate.expected_ctc_lakhs = String(Number((cur * (1 + hike / 100)).toFixed(2)));
                                       }
                                   "
                                   placeholder="e.g. 25" class="field text-xs">
                            <div class="mt-0.5 text-[10px] font-medium text-emerald-600"
                                 x-show="editCandidate.current_ctc_lakhs > 0 && String(editCandidate.hike_percent).trim() !== '' && !isNaN(parseFloat(editCandidate.hike_percent))"
                                 x-text="(() => { const cur = parseFloat(editCandidate.current_ctc_lakhs); const h = parseFloat(editCandidate.hike_percent); const inc = Number((cur * h / 100).toFixed(2)); return (inc >= 0 ? '+' : '') + inc + ' L → ₹' + Number((cur + inc).toFixed(2)) + ' L'; })()"></div>
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Expected Salary (Lacs) <span x-show="req('expected_ctc_lakhs')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('expected_ctc_lakhs') !!}
                            </label>
                            <input type="text" inputmode="decimal" name="expected_ctc_lakhs" x-model="editCandidate.expected_ctc_lakhs" :required="req('expected_ctc_lakhs')"
                                   @input="
                                       editCandidate.expected_ctc_lakhs = $event.target.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1');
                                       const cur = parseFloat(editCandidate.current_ctc_lakhs);
                                       const exp = parseFloat(editCandidate.expected_ctc_lakhs);
                                       if (!isNaN(cur) && cur > 0 && String(editCandidate.expected_ctc_lakhs).trim() !== '' && !isNaN(exp)) {
                                           editCandidate.hike_percent = String(Math.round(((exp - cur) / cur) * 100));
                                       }
                                   "
                                   placeholder="e.g. 4.50" class="field text-xs">
                            <div class="mt-0.5 text-[10px] text-slate-400" x-show="editCandidate.expected_ctc_lakhs !== '' && !isNaN(Number(editCandidate.expected_ctc_lakhs))" x-text="'~₹' + Number(editCandidate.expected_ctc_lakhs).toFixed(2) + ' L/Year'"></div>
                        </div>
                    </div>

                    {{-- Row 4: Key Skills, May Also Know, Labels --}}
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Key Skills <span x-show="req('skills_csv')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('skills_csv') !!}
                            </label>
                            <input type="text" name="skills_csv" x-model="editCandidate.skills_csv" :required="req('skills_csv')" placeholder="e.g. Civil Engineering, AutoCAD, Site Supervision" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>May also know <span x-show="req('may_also_know')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('may_also_know') !!}
                            </label>
                            <input type="text" name="may_also_know" x-model="editCandidate.may_also_know" :required="req('may_also_know')" placeholder="Secondary skills..." class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Labels <span x-show="req('labels')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('labels') !!}
                            </label>
                            <input type="text" name="labels" x-model="editCandidate.labels" :required="req('labels')" placeholder="e.g. Immediate Joiner, Top Pick" class="field text-xs">
                        </div>
                    </div>

                    {{-- Experiences Section (Default: Company, Title, From mandatory; Until & Work location optional) --}}
                    <div class="space-y-2.5 border-t border-slate-100 pt-4">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-bold text-slate-800">Experiences <span x-show="hasAnyExpMandatory()" class="text-rose-600">*</span></h3>
                            <button type="button"
                                    @click="editCandidate.experiences.push({ company: '', title: '', location: '', from: '', until: '' })"
                                    class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                + Add experience
                            </button>
                        </div>
                        <template x-for="(exp, eIdx) in editCandidate.experiences" :key="eIdx">
                            <div class="grid grid-cols-1 items-end gap-2.5 sm:grid-cols-12">
                                <div class="sm:col-span-4">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>Company <span x-show="req('exp_company')" class="text-rose-600">*</span></span>
                                        <span x-show="eIdx === 0">{!! $adminToggle('exp_company') !!}</span>
                                    </label>
                                    <input type="text" :name="'experiences[' + eIdx + '][company]'" x-model="exp.company" :required="req('exp_company')" placeholder="Company name" class="field text-xs">
                                </div>
                                <div class="sm:col-span-3">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>Title <span x-show="req('exp_title')" class="text-rose-600">*</span></span>
                                        <span x-show="eIdx === 0">{!! $adminToggle('exp_title') !!}</span>
                                    </label>
                                    <input type="text" :name="'experiences[' + eIdx + '][title]'" x-model="exp.title" :required="req('exp_title')" placeholder="Role / Designation" class="field text-xs">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>From (Month/Year) <span x-show="req('exp_from')" class="text-rose-600">*</span></span>
                                        <span x-show="eIdx === 0">{!! $adminToggle('exp_from') !!}</span>
                                    </label>
                                    <input type="month" :name="'experiences[' + eIdx + '][from]'" x-model="exp.from" :required="req('exp_from')" class="field text-xs">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>Until <span x-show="req('exp_until')" class="text-rose-600">*</span><span x-show="!req('exp_until')" class="font-normal text-slate-400"> (blank = current)</span></span>
                                        <span x-show="eIdx === 0">{!! $adminToggle('exp_until') !!}</span>
                                    </label>
                                    <input type="month" :name="'experiences[' + eIdx + '][until]'" x-model="exp.until" :required="req('exp_until')" class="field text-xs">
                                </div>
                                <div class="sm:col-span-1">
                                    <button type="button"
                                            x-show="editCandidate.experiences.length > 1 || !hasAnyExpMandatory()"
                                            @click="editCandidate.experiences.splice(eIdx, 1)"
                                            class="w-full rounded-lg bg-rose-600 px-2 py-2 text-[11px] font-bold text-white hover:bg-rose-700">
                                        Remove ✕
                                    </button>
                                </div>
                                <div class="sm:col-span-12">
                                    <label class="mb-1 flex flex-wrap items-center text-xs font-semibold text-slate-600">
                                        <span>Work location <span x-show="req('exp_location')" class="text-rose-600">*</span></span>
                                        <span x-show="eIdx === 0">{!! $adminToggle('exp_location') !!}</span>
                                    </label>
                                    <input type="text" :name="'experiences[' + eIdx + '][location]'" x-model="exp.location" :required="req('exp_location')" placeholder="City or work location" class="field text-xs">
                                </div>
                            </div>
                        </template>
                    </div>

                    {{-- Academic Details Section (1st entry follows mandatory config; unlimited optional add-ons) --}}
                    <div class="space-y-2.5 border-t border-slate-100 pt-4">
                        <div class="flex items-center justify-between">
                            <div>
                                <h3 class="text-sm font-bold text-slate-800">Academic Details <span x-show="hasAnyAcadMandatory()" class="text-rose-600">*</span></h3>
                                <p x-show="hasAnyAcadMandatory()" class="text-[11px] text-slate-500">At least 1 academic detail is mandatory; you can add more anytime.</p>
                            </div>
                            <button type="button"
                                    @click="editCandidate.academics.push({ education: '', college: '', passing_year: '' })"
                                    class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                + Add education
                            </button>
                        </div>
                        <template x-for="(acad, aIdx) in editCandidate.academics" :key="aIdx">
                            <div class="grid grid-cols-1 items-end gap-2.5 sm:grid-cols-12">
                                <div class="sm:col-span-4">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>Education <span x-show="aIdx === 0 && req('acad_education')" class="text-rose-600">*</span></span>
                                        <span x-show="aIdx === 0">{!! $adminToggle('acad_education') !!}</span>
                                    </label>
                                    <input type="text" :name="'academics[' + aIdx + '][education]'" x-model="acad.education" :required="aIdx === 0 && req('acad_education')" placeholder="e.g. B.Tech / Diploma / 12th" class="field text-xs">
                                </div>
                                <div class="sm:col-span-5">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>College / School <span x-show="aIdx === 0 && req('acad_college')" class="text-rose-600">*</span></span>
                                        <span x-show="aIdx === 0">{!! $adminToggle('acad_college') !!}</span>
                                    </label>
                                    <input type="text" :name="'academics[' + aIdx + '][college]'" x-model="acad.college" :required="aIdx === 0 && req('acad_college')" placeholder="Institution name" class="field text-xs">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 flex flex-wrap items-center text-[11px] font-semibold text-slate-600">
                                        <span>Passing year <span x-show="aIdx === 0 && req('acad_passing_year')" class="text-rose-600">*</span></span>
                                        <span x-show="aIdx === 0">{!! $adminToggle('acad_passing_year') !!}</span>
                                    </label>
                                    <input type="text" :name="'academics[' + aIdx + '][passing_year]'" x-model="acad.passing_year" :required="aIdx === 0 && req('acad_passing_year')" placeholder="2023" class="field text-xs">
                                </div>
                                <div class="sm:col-span-1">
                                    <button type="button"
                                            x-show="editCandidate.academics.length > 1 || !hasAnyAcadMandatory()"
                                            @click="editCandidate.academics.splice(aIdx, 1)"
                                            class="w-full rounded-lg bg-rose-600 px-2 py-2 text-[11px] font-bold text-white hover:bg-rose-700">
                                        Remove ✕
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>

                    {{-- Offer in Hand & Alternate Phone --}}
                    <div class="grid grid-cols-1 gap-4 border-t border-slate-100 pt-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Offer in hand (Lacs / Details) <span x-show="req('offer_in_hand')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('offer_in_hand') !!}
                            </label>
                            <input type="text" name="offer_in_hand" x-model="editCandidate.offer_in_hand" :required="req('offer_in_hand')" placeholder="e.g. 2.70 or None" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                <span>Alternate Phone Number <span x-show="req('alternate_number')" class="text-rose-600">*</span></span>
                                {!! $adminToggle('alternate_number') !!}
                            </label>
                            <input type="tel" name="alternate_number" x-model="editCandidate.alternate_number" :required="req('alternate_number')" placeholder="Enter Alternate Phone Number" class="field text-xs">
                        </div>
                    </div>

                    {{-- Additional Details --}}
                    <div class="space-y-3 border-t border-slate-100 pt-4">
                        <h3 class="text-sm font-bold text-slate-800">Additional Details</h3>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-4">
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>Naukri.com profile <span x-show="req('naukri_url')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('naukri_url') !!}
                                </label>
                                <input type="text" name="naukri_url" x-model="editCandidate.naukri_url" :required="req('naukri_url')" placeholder="Naukri.com profile URL" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>LinkedIn profile <span x-show="req('linkedin_url')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('linkedin_url') !!}
                                </label>
                                <input type="text" name="linkedin_url" x-model="editCandidate.linkedin_url" :required="req('linkedin_url')" placeholder="LinkedIn profile URL" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>Portfolio link <span x-show="req('portfolio_url')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('portfolio_url') !!}
                                </label>
                                <input type="text" name="portfolio_url" x-model="editCandidate.portfolio_url" :required="req('portfolio_url')" placeholder="Portfolio link" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>Source <span x-show="req('source')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('source') !!}
                                </label>
                                <select name="source" x-model="editCandidate.source" :required="req('source')" class="field text-xs">
                                    @foreach(['By Recruiter', 'Naukri', 'Shine', 'LinkedIn', 'Indeed', 'Foundit', 'Reference', 'Walk-in', 'Direct Sourcing', 'Other'] as $srcOpt)
                                        <option value="{{ $srcOpt }}">{{ $srcOpt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>Last Working Date <span x-show="req('last_working_date')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('last_working_date') !!}
                                </label>
                                <input type="date" name="last_working_date" x-model="editCandidate.last_working_date" :required="req('last_working_date')" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>Gender <span x-show="req('gender')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('gender') !!}
                                </label>
                                <select name="gender" x-model="editCandidate.gender" :required="req('gender')" class="field text-xs">
                                    <option value="">Not Mentioned</option>
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 flex flex-wrap items-center font-semibold text-slate-700">
                                    <span>Age (in yrs) <span x-show="req('age')" class="text-rose-600">*</span></span>
                                    {!! $adminToggle('age') !!}
                                </label>
                                <input type="number" min="16" max="80" name="age" x-model="editCandidate.age" :required="req('age')" placeholder="e.g. 24" class="field text-xs">
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Sticky Footer with Save Button --}}
                <div class="flex items-center justify-end gap-2.5 border-t border-slate-200 bg-slate-50 px-6 py-3.5">
                    <button type="button" @click="editCandidate = null" class="btn-secondary text-xs">Cancel</button>
                    <button type="submit" :disabled="editParsingResume" class="rounded-lg bg-emerald-600 px-6 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                        Save
                    </button>
                </div>
            </form>
        </div>
    </template>
</div>
