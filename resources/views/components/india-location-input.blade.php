@props([
    'name' => 'current_location',
    'value' => '',
    'placeholder' => 'Type city or state (e.g. D for Delhi, Dehradun)...',
    'model' => null,
    'required' => false,
    'requiredExpr' => null,
    'inputClass' => 'field text-xs',
])
@php
    $locations = config('india_locations', []);
@endphp
<div class="relative"
     x-data="{
        open: false,
        query: @if($model) '' @else @js((string) $value) @endif,
        all: @js($locations),
        get filtered() {
            const q = (this.currentVal() || '').trim().toLowerCase();
            if (!q) return this.all.slice(0, 40);
            const starts = this.all.filter(c => c.toLowerCase().startsWith(q));
            const contains = this.all.filter(c => !c.toLowerCase().startsWith(q) && c.toLowerCase().includes(q));
            return [...starts, ...contains].slice(0, 40);
        },
        currentVal() {
            return @if($model) ({{ $model }} ?? '') @else this.query @endif;
        },
        pick(city) {
            @if($model)
                {{ $model }} = city;
            @else
                this.query = city;
            @endif
            this.open = false;
            this.$nextTick(() => {
                this.$refs.locInput?.dispatchEvent(new CustomEvent('manual-edit', { bubbles: true }));
            });
        }
     }"
     @click.outside="open = false">
    <input type="text"
           x-ref="locInput"
           name="{{ $name }}"
           @if($model)
               x-model="{{ $model }}"
           @else
               x-model="query"
           @endif
           @focus="open = true"
           @input="if ($event.isTrusted) open = true"
           @keydown.escape="open = false"
           autocomplete="off"
           placeholder="{{ $placeholder }}"
           @if($requiredExpr) :required="{{ $requiredExpr }}" @elseif($required) required @endif
           class="{{ $inputClass }} pr-7">
    <button type="button"
            tabindex="-1"
            @click="open = !open"
            class="absolute inset-y-0 right-0 flex items-center px-2 text-slate-400 hover:text-slate-600">
        <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" /></svg>
    </button>

    <div x-show="open && filtered.length > 0"
         x-cloak
         class="absolute z-50 mt-1 max-h-48 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 text-xs shadow-xl">
        <template x-for="city in filtered" :key="city">
            <button type="button"
                    @click="pick(city)"
                    class="flex w-full items-center justify-between px-3 py-1.5 text-left text-slate-700 hover:bg-violet-50 hover:text-violet-800"
                    :class="currentVal().toLowerCase() === city.toLowerCase() ? 'bg-violet-50 font-semibold text-violet-800' : ''">
                <span x-text="city"></span>
            </button>
        </template>
    </div>
</div>
