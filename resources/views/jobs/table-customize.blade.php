@extends('layouts.app')
@section('title', 'Table view - ' . $job->title . ' @ ' . ($job->client?->company_name ?? ''))
@section('hide_page_header', true)

@section('content')
<div x-data="{
    cols: @js($columns),
    sampleValues: @js($sampleValues),
    copyUrlText: @js(route('jobs.table', $job)),
    copied: false,

    moveUp(idx) {
        if (idx <= 0) return;
        const item = this.cols.splice(idx, 1)[0];
        this.cols.splice(idx - 1, 0, item);
    },
    moveDown(idx) {
        if (idx >= this.cols.length - 1) return;
        const item = this.cols.splice(idx, 1)[0];
        this.cols.splice(idx + 1, 0, item);
    },
    removeCol(idx) {
        if (this.cols.length <= 1) return;
        this.cols.splice(idx, 1);
    },
    addEmptyCol() {
        this.cols.push({ name: 'Custom Column', value: '@{{ candidate_name }}' });
    },
    addExample(name, val) {
        this.cols.push({ name: name, value: val });
    },
    previewValue(template) {
        if (!template) return '—';
        return template.replace(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g, (_, key) => {
            return (this.sampleValues && this.sampleValues[key] !== undefined) ? this.sampleValues[key] : 'Sample ' + key;
        });
    }
}" class="space-y-5 text-xs">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-2xs">
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('jobs.table', $job) }}" class="font-semibold text-violet-700 hover:underline">← Back to Table View</a>
            <span class="text-slate-300">|</span>
            <h1 class="text-sm font-bold text-slate-900 sm:text-base">
                Table view - {{ $job->title }} @ {{ $job->client?->company_name }}
            </h1>
        </div>
        <a href="{{ route('jobs.share', $job) }}" class="rounded-lg bg-violet-600 px-3.5 py-2 font-semibold text-white hover:bg-violet-700">
            ➤ Share with Client
        </a>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
        {{-- Left Column: Editable Columns + Examples Catalog (Exact Screenshot 4) --}}
        <div class="space-y-5 lg:col-span-5">
            <form method="POST" action="{{ route('jobs.table.customize.save', $job) }}" class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs space-y-3">
                @csrf
                <div class="grid grid-cols-12 gap-2 px-1 text-[11px] font-bold text-slate-600">
                    <div class="col-span-5">Name</div>
                    <div class="col-span-5">Value</div>
                    <div class="col-span-2 text-right">Order</div>
                </div>

                <div class="space-y-2">
                    <template x-for="(col, idx) in cols" :key="idx">
                        <div class="grid grid-cols-12 items-center gap-2">
                            <div class="col-span-5">
                                <input type="text" :name="'columns[' + idx + '][name]'" x-model="col.name" required class="field text-xs">
                            </div>
                            <div class="col-span-4">
                                <input type="text" :name="'columns[' + idx + '][value]'" x-model="col.value" required class="field font-mono text-[11px]">
                            </div>
                            <div class="col-span-3 flex items-center justify-end gap-1">
                                <button type="button" @click="moveUp(idx)" :disabled="idx === 0" class="rounded border border-violet-300 px-1.5 py-1 text-[11px] font-bold text-violet-700 hover:bg-violet-50 disabled:opacity-30">↑</button>
                                <button type="button" @click="moveDown(idx)" :disabled="idx === cols.length - 1" class="rounded border border-violet-300 px-1.5 py-1 text-[11px] font-bold text-violet-700 hover:bg-violet-50 disabled:opacity-30">↓</button>
                                <button type="button" @click="removeCol(idx)" :disabled="cols.length <= 1" class="rounded border border-rose-300 px-1.5 py-1 text-[11px] font-bold text-rose-600 hover:bg-rose-50 disabled:opacity-30">✕</button>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                    <button type="button" @click="addEmptyCol()" class="rounded-lg border border-emerald-400 bg-emerald-50 px-3 py-1.5 font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                        + Add column
                    </button>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-1.5 font-bold text-white shadow-xs hover:bg-emerald-700">
                        Save
                    </button>
                </div>
            </form>

            {{-- Examples Table (25 Most-Used Fields — Click Add to insert instantly!) --}}
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                <h2 class="mb-3 text-sm font-bold text-slate-900">Examples (Click Add to include in your table)</h2>
                <div class="max-h-96 overflow-y-auto rounded-lg border border-slate-200">
                    <table class="w-full text-left text-xs">
                        <thead class="sticky top-0 border-b border-slate-200 bg-slate-50 font-bold text-slate-600">
                            <tr>
                                <th class="px-3 py-2">Name</th>
                                <th class="px-3 py-2">Value</th>
                                <th class="px-3 py-2 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach($examples as $ex)
                                <tr class="hover:bg-violet-50/40">
                                    <td class="px-3 py-2 font-medium text-slate-800">{{ $ex['name'] }}</td>
                                    <td class="px-3 py-2 font-mono text-[11px] text-slate-500">{{ $ex['value'] }}</td>
                                    <td class="px-3 py-2 text-right">
                                        <button type="button"
                                                @click="addExample(@js($ex['name']), @js($ex['value']))"
                                                class="rounded border border-emerald-400 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-600 hover:text-white">
                                            Add
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Right Column: Copy From Another Job + Live Table Preview + Shareable URL --}}
        <div class="space-y-5 lg:col-span-7">
            <form method="POST" action="{{ route('jobs.table.customize.save', $job) }}" class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                @csrf
                <label class="mb-2 block text-[11px] font-bold uppercase text-slate-500">Copy From Another Job</label>
                <div class="flex flex-wrap items-center gap-2">
                    <select name="copy_from_job_id" required class="field flex-1 text-xs">
                        <option value="">Select Job to copy table format from...</option>
                        @foreach($otherJobs as $oj)
                            <option value="{{ $oj->id }}">{{ $oj->title }} @ {{ $oj->client?->company_name }} ({{ $oj->job_code }})</option>
                        @endforeach
                    </select>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2 font-bold text-white hover:bg-emerald-700">Copy</button>
                </div>
            </form>

            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs space-y-4">
                <h2 class="text-sm font-bold text-slate-900">Preview</h2>
                <div class="overflow-x-auto rounded-lg border border-slate-200">
                    <table class="w-full text-left text-xs">
                        <thead class="border-b border-slate-200 bg-slate-50 font-bold text-slate-700">
                            <tr>
                                <template x-for="(col, cIdx) in cols" :key="'h-' + cIdx">
                                    <th class="whitespace-nowrap px-3 py-2.5" x-text="col.name"></th>
                                </template>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <template x-for="(col, cIdx) in cols" :key="'v-' + cIdx">
                                    <td class="whitespace-nowrap px-3 py-2.5 text-slate-700" x-text="previewValue(col.value)"></td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                </div>

                {{-- Direct Table URL Copy Bar --}}
                <div class="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 p-2">
                    <input type="text" readonly :value="copyUrlText" class="flex-1 bg-transparent px-2 font-mono text-[11px] text-slate-600 focus:outline-none">
                    <button type="button"
                            @click="navigator.clipboard.writeText(copyUrlText); copied = true; setTimeout(() => copied = false, 2000)"
                            class="rounded-lg bg-teal-600 px-4 py-1.5 font-bold text-white hover:bg-teal-700"
                            x-text="copied ? 'Copied!' : 'Copy'"></button>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
