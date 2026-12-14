{{-- Autocomplete multi-select. Params: $fieldName (posts as name[]), $options
     (array of ['id'=>,'label'=>,'sub'=>?]), $selected (array of ids), $placeholder. --}}
@php $ts = ['options' => array_values($options), 'selected' => array_values($selected), 'name' => $fieldName.'[]']; @endphp
<div x-data="tagSelect($binding[0])" @click.outside="open = false" class="relative" data-alpine-values="{{ json_encode([$ts], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">
    <div class="flex flex-wrap items-center gap-1.5 rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-[#1c1c1e] px-2 py-1.5 focus-within:border-accent focus-within:ring-1 focus-within:ring-accent">
        <template x-for="o in chosen" :key="o.id">
            <span class="inline-flex items-center gap-1 rounded-md bg-accent/10 px-2 py-0.5 text-xs font-medium text-accent">
                <span x-text="o.label"></span>
                <button type="button" @click="remove(o.id)" class="text-accent/70 hover:text-accent">&times;</button>
            </span>
        </template>
        <input type="text" x-model="q" @focus="open = true" @input="open = true"
            placeholder="{{ $placeholder ?? __('settings.tagselect_placeholder') }}"
            class="min-w-[8rem] flex-1 border-0 bg-transparent p-0.5 text-sm text-gray-900 dark:text-gray-100 focus:outline-none focus:ring-0">
    </div>
    <template x-for="id in selected" :key="'h'+id"><input type="hidden" :name="name" :value="id"></template>
    <div x-show="open && matches.length" x-cloak class="absolute z-20 mt-1 max-h-52 w-full overflow-auto rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-[#1c1c1e] py-1 shadow-xl">
        <template x-for="o in matches" :key="o.id">
            <button type="button" @click="add(o.id)" class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-sm hover:bg-accent/5">
                <span class="truncate text-gray-900 dark:text-gray-100" x-text="o.label"></span>
                <span class="truncate text-xs text-gray-400 dark:text-gray-500" x-text="o.sub"></span>
            </button>
        </template>
    </div>
</div>
