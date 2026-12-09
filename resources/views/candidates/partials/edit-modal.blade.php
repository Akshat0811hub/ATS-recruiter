{{-- Reusable IntelloHire-Style Edit Candidate Modal (Screenshots 3 & 4) --}}
<div x-show="editCandidate !== null"
     x-cloak
     role="dialog"
     aria-modal="true"
     aria-label="Edit Candidate"
     @keydown.escape.window="editCandidate = null"
     class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-3 sm:p-5">
    <template x-if="editCandidate">
        <div @click.away="editCandidate = null"
             class="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
            {{-- Modal Header --}}
            <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                <h2 class="text-base font-bold text-slate-900">Edit Candidate</h2>
                <button type="button" @click="editCandidate = null" class="rounded-lg p-1 text-lg font-bold text-rose-600 hover:bg-rose-50" aria-label="Close">✕</button>
            </div>

            {{-- Scrollable Form Body --}}
            <form method="POST"
                  :action="'{{ url('/candidates') }}/' + editCandidate.id"
                  enctype="multipart/form-data"
                  x-data="{
                      editParsingResume: false,
                      editParseMessage: '',
                      editParseNotice: '',
                      async parseEditResume(event) {
                          const file = event.target.files?.[0];
                          if (!file) return;
                          editCandidate.new_resume_name = file.name;
                          editCandidate.resume_filename = file.name;
                          this.editParsingResume = true;
                          this.editParseMessage = '';
                          this.editParseNotice = '';
                          const fd = new FormData();
                          fd.append('resume_file', file);
                          fd.append('_token', document.querySelector('meta[name=csrf-token]')?.content || '');
                          try {
                              const res = await fetch('{{ route('candidates.parse-resume') }}', { method: 'POST', headers: { Accept: 'application/json' }, body: fd });
                              const json = await res.json().catch(() => ({}));
                              const d = json.data;
                              if (!res.ok || !d) {
                                  this.editParseNotice = 'Resume attached. Review or edit details below.';
                                  return;
                              }
                              const fillIfBlank = (key, val) => {
                                  if (val !== null && val !== undefined && val !== '' && (editCandidate[key] === null || editCandidate[key] === undefined || String(editCandidate[key]).trim() === '')) {
                                      editCandidate[key] = String(val);
                                  }
                              };
                              fillIfBlank('full_name', d.full_name);
                              fillIfBlank('mobile_number', d.mobile_number);
                              fillIfBlank('email', d.email);
                              fillIfBlank('current_location', d.current_location);
                              fillIfBlank('preferred_location', d.preferred_location);
                              fillIfBlank('total_experience', d.total_experience);
                              fillIfBlank('notice_period_days', d.notice_period_days);
                              fillIfBlank('skills_csv', d.skills_csv);
                              fillIfBlank('linkedin_url', d.linkedin_url);
                              fillIfBlank('naukri_url', d.naukri_url);
                              fillIfBlank('portfolio_url', d.portfolio_url);
                              fillIfBlank('gender', d.gender);
                              if (d.current_ctc && !editCandidate.current_ctc_lakhs) {
                                  editCandidate.current_ctc_lakhs = String(Number((Number(d.current_ctc) / 100000).toFixed(2)));
                              }
                              if (d.expected_ctc && !editCandidate.expected_ctc_lakhs) {
                                  editCandidate.expected_ctc_lakhs = String(Number((Number(d.expected_ctc) / 100000).toFixed(2)));
                              }
                              const hasFilledExp = Array.isArray(editCandidate.experiences) && editCandidate.experiences.some(e => (e.company || '').trim() !== '' || (e.title || '').trim() !== '');
                              if (!hasFilledExp && Array.isArray(d.experiences) && d.experiences.length > 0) {
                                  editCandidate.experiences = d.experiences;
                              }
                              const hasFilledAcad = Array.isArray(editCandidate.academics) && editCandidate.academics.some(a => (a.education || '').trim() !== '' || (a.college || '').trim() !== '');
                              if (!hasFilledAcad && Array.isArray(d.academics) && d.academics.length > 0) {
                                  editCandidate.academics = d.academics;
                              }
                              if (d.detected_fields?.length) {
                                  this.editParseMessage = 'Auto-fetched from resume: ' + d.detected_fields.join(', ') + '. Review and click Save.';
                              } else if (d.parse_notice) {
                                  this.editParseNotice = d.parse_notice;
                              }
                          } catch {
                              this.editParseNotice = 'Resume attached. Review or edit details below.';
                          } finally {
                              this.editParsingResume = false;
                          }
                      }
                  }"
                  class="flex flex-1 flex-col overflow-hidden text-xs">
                @csrf
                @method('PUT')
                <input type="hidden" name="_form" value="candidate_update">

                <div class="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                    {{-- Top Resume Upload & Rename Strip --}}
                    <div class="space-y-2 rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white shadow-2xs transition hover:bg-emerald-700">
                                <span x-show="!editParsingResume">⬆ Upload Resume (Auto-Fill)</span>
                                <span x-show="editParsingResume" x-cloak>⏳ Reading Resume...</span>
                                <input type="file" name="resume_file" accept=".pdf,.doc,.docx,.rtf,.txt" class="hidden"
                                       @change="parseEditResume($event)">
                            </label>
                            <template x-if="editCandidate.new_resume_name">
                                <span class="font-semibold text-emerald-700" x-text="'Selected: ' + editCandidate.new_resume_name"></span>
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
                        <p x-show="editParseMessage" x-cloak x-text="editParseMessage" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-[11px] font-semibold text-emerald-800"></p>
                        <p x-show="editParseNotice" x-cloak x-text="editParseNotice" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-[11px] font-semibold text-amber-800"></p>
                    </div>

                    {{-- Row 1: Name, Phone, Email --}}
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Name <span class="text-rose-600">*</span></label>
                            <input type="text" name="full_name" x-model="editCandidate.full_name" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Phone <span class="text-rose-600">*</span></label>
                            <input type="tel" name="mobile_number" x-model="editCandidate.mobile_number" required class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Email</label>
                            <input type="email" name="email" x-model="editCandidate.email" class="field text-xs">
                        </div>
                    </div>

                    {{-- Row 2: Current City, Looking for Jobs In, Total Experience, Notice Period --}}
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-4">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Current city</label>
                            <x-india-location-input name="current_location" model="editCandidate.current_location" placeholder="Type city/state (e.g. Delhi, Dehradun)..." />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Looking for jobs in</label>
                            <x-india-location-input name="preferred_location" model="editCandidate.preferred_location" placeholder="Preferred city/state..." />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Total experience (in yrs)</label>
                            <input type="number" step="0.1" min="0" max="60" name="total_experience" x-model="editCandidate.total_experience" placeholder="e.g. 2.5" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Notice period (in days)</label>
                            <input type="number" min="0" max="365" name="notice_period_days" x-model="editCandidate.notice_period_days" placeholder="e.g. 30" class="field text-xs">
                        </div>
                    </div>

                    {{-- Row 3: Currency, Pay Duration, Current Salary (Lacs), Hike %, Expected Salary (Lacs) --}}
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-5">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Currency</label>
                            <select name="currency" x-model="editCandidate.currency" class="field text-xs">
                                <option value="INR">INR (Lacs)</option>
                                <option value="USD">USD</option>
                                <option value="AED">AED</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Pay Duration</label>
                            <select name="pay_duration" x-model="editCandidate.pay_duration" class="field text-xs">
                                <option value="Yearly">Yearly</option>
                                <option value="Monthly">Monthly</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Current Salary (Lacs)</label>
                            <input type="text" inputmode="decimal" name="current_ctc_lakhs" x-model="editCandidate.current_ctc_lakhs"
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
                            <label class="mb-1 block font-semibold text-slate-700">Hike (%)</label>
                            <input type="text" inputmode="decimal" name="hike_percent" x-model="editCandidate.hike_percent"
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
                            <label class="mb-1 block font-semibold text-slate-700">Expected Salary (Lacs)</label>
                            <input type="text" inputmode="decimal" name="expected_ctc_lakhs" x-model="editCandidate.expected_ctc_lakhs"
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
                            <label class="mb-1 block font-semibold text-slate-700">Key Skills</label>
                            <input type="text" name="skills_csv" x-model="editCandidate.skills_csv" placeholder="e.g. Civil Engineering, AutoCAD, Site Supervision" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">May also know</label>
                            <input type="text" name="may_also_know" x-model="editCandidate.may_also_know" placeholder="Secondary skills..." class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Labels</label>
                            <input type="text" name="labels" x-model="editCandidate.labels" placeholder="e.g. Immediate Joiner, Top Pick" class="field text-xs">
                        </div>
                    </div>

                    {{-- Experiences Section --}}
                    <div class="space-y-2.5 border-t border-slate-100 pt-4">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-bold text-slate-800">Experiences</h3>
                            <button type="button"
                                    @click="editCandidate.experiences.push({ company: '', title: '', from: '', until: '' })"
                                    class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                + Add experience
                            </button>
                        </div>
                        <template x-for="(exp, eIdx) in editCandidate.experiences" :key="eIdx">
                            <div class="grid grid-cols-1 items-end gap-2.5 sm:grid-cols-12">
                                <div class="sm:col-span-4">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">Company</label>
                                    <input type="text" :name="'experiences[' + eIdx + '][company]'" x-model="exp.company" placeholder="Company name" class="field text-xs">
                                </div>
                                <div class="sm:col-span-3">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">Title</label>
                                    <input type="text" :name="'experiences[' + eIdx + '][title]'" x-model="exp.title" placeholder="Role / Designation" class="field text-xs">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">From (Month/Year)</label>
                                    <input type="month" :name="'experiences[' + eIdx + '][from]'" x-model="exp.from" class="field text-xs">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">Until <span class="font-normal text-slate-400">(blank = current)</span></label>
                                    <input type="month" :name="'experiences[' + eIdx + '][until]'" x-model="exp.until" class="field text-xs">
                                </div>
                                <div class="sm:col-span-1">
                                    <button type="button" @click="editCandidate.experiences.splice(eIdx, 1)" class="w-full rounded-lg bg-rose-600 px-2 py-2 text-[11px] font-bold text-white hover:bg-rose-700">
                                        Remove ✕
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>

                    {{-- Academic Details Section --}}
                    <div class="space-y-2.5 border-t border-slate-100 pt-4">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-bold text-slate-800">Academic Details</h3>
                            <button type="button"
                                    @click="editCandidate.academics.push({ education: '', college: '', passing_year: '' })"
                                    class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                + Add education
                            </button>
                        </div>
                        <template x-for="(acad, aIdx) in editCandidate.academics" :key="aIdx">
                            <div class="grid grid-cols-1 items-end gap-2.5 sm:grid-cols-12">
                                <div class="sm:col-span-4">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">Education</label>
                                    <input type="text" :name="'academics[' + aIdx + '][education]'" x-model="acad.education" placeholder="e.g. B.Tech / Diploma / 12th" class="field text-xs">
                                </div>
                                <div class="sm:col-span-5">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">College / School</label>
                                    <input type="text" :name="'academics[' + aIdx + '][college]'" x-model="acad.college" placeholder="Institution name" class="field text-xs">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="mb-1 block text-[11px] font-semibold text-slate-600">Passing year</label>
                                    <input type="text" :name="'academics[' + aIdx + '][passing_year]'" x-model="acad.passing_year" placeholder="2023" class="field text-xs">
                                </div>
                                <div class="sm:col-span-1">
                                    <button type="button" @click="editCandidate.academics.splice(aIdx, 1)" class="w-full rounded-lg bg-rose-600 px-2 py-2 text-[11px] font-bold text-white hover:bg-rose-700">
                                        Remove ✕
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>

                    {{-- Offer in Hand & Alternate Phone --}}
                    <div class="grid grid-cols-1 gap-4 border-t border-slate-100 pt-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Offer in hand (Lacs / Details)</label>
                            <input type="text" name="offer_in_hand" x-model="editCandidate.offer_in_hand" placeholder="e.g. 2.70 or None" class="field text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Alternate Phone Number</label>
                            <input type="tel" name="alternate_number" x-model="editCandidate.alternate_number" placeholder="Enter Alternate Phone Number" class="field text-xs">
                        </div>
                    </div>

                    {{-- Additional Details --}}
                    <div class="space-y-3 border-t border-slate-100 pt-4">
                        <h3 class="text-sm font-bold text-slate-800">Additional Details</h3>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-4">
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Naukri.com profile</label>
                                <input type="text" name="naukri_url" x-model="editCandidate.naukri_url" placeholder="Naukri.com profile URL" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">LinkedIn profile</label>
                                <input type="text" name="linkedin_url" x-model="editCandidate.linkedin_url" placeholder="LinkedIn profile URL" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Portfolio link</label>
                                <input type="text" name="portfolio_url" x-model="editCandidate.portfolio_url" placeholder="Portfolio link" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Source</label>
                                <select name="source" x-model="editCandidate.source" class="field text-xs">
                                    @foreach(['By Recruiter', 'Naukri', 'Shine', 'LinkedIn', 'Indeed', 'Foundit', 'Reference', 'Walk-in', 'Direct Sourcing', 'Other'] as $srcOpt)
                                        <option value="{{ $srcOpt }}">{{ $srcOpt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Last Working Date</label>
                                <input type="date" name="last_working_date" x-model="editCandidate.last_working_date" class="field text-xs">
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Gender</label>
                                <select name="gender" x-model="editCandidate.gender" class="field text-xs">
                                    <option value="">Not Mentioned</option>
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block font-semibold text-slate-700">Age (in yrs)</label>
                                <input type="number" min="16" max="80" name="age" x-model="editCandidate.age" placeholder="e.g. 24" class="field text-xs">
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Sticky Footer with Save Button --}}
                <div class="flex items-center justify-end gap-2.5 border-t border-slate-200 bg-slate-50 px-6 py-3.5">
                    <button type="button" @click="editCandidate = null" class="btn-secondary text-xs">Cancel</button>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-6 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700">
                        Save
                    </button>
                </div>
            </form>
        </div>
    </template>
</div>
