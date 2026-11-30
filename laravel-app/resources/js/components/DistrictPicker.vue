<script setup>
import { computed, ref } from 'vue';
import { DIVISIONS, THANAS } from '@/lib/geo';

// v-model: list of jobs [{district, thana}] - one per ticked thana; a district with no thana ticked = whole district.
const jobs = defineModel({ type: Array, default: () => [] });
const props = defineProps({ disabled: Boolean });

const districts = ref(new Set());
const thanas = ref(new Set()); // "district|thana"
const search = ref('');

const shownDivisions = computed(() => {
    const q = search.value.trim().toLowerCase();
    return Object.entries(DIVISIONS).map(([div, ds]) => [div, ds.filter((d) => d.toLowerCase().includes(q))]).filter(([, ds]) => ds.length);
});
const picked = computed(() => [...districts.value].sort());

function emit() {
    const out = [];
    for (const d of districts.value) {
        const ts = (THANAS[d] || []).filter((t) => thanas.value.has(`${d}|${t}`));
        if (ts.length) ts.forEach((t) => out.push({ district: d, thana: t }));
        else out.push({ district: d, thana: '' });
    }
    jobs.value = out;
}
function toggleDistrict(d, on) {
    const s = new Set(districts.value);
    if (on) s.add(d);
    else {
        s.delete(d);
        const t = new Set(thanas.value);
        (THANAS[d] || []).forEach((x) => t.delete(`${d}|${x}`));
        thanas.value = t;
    }
    districts.value = s;
    emit();
}
function toggleDivision(ds) {
    const on = !ds.every((d) => districts.value.has(d));
    ds.forEach((d) => toggleDistrict(d, on));
}
function toggleThana(key, on) {
    const t = new Set(thanas.value);
    on ? t.add(key) : t.delete(key);
    thanas.value = t;
    emit();
}
function clearAll() {
    districts.value = new Set();
    thanas.value = new Set();
    emit();
}
const summary = computed(() => jobs.value.length
    ? `${jobs.value.length} queue job${jobs.value.length > 1 ? 's' : ''}: ` + jobs.value.map((j) => (j.thana ? `${j.thana} (${j.district})` : j.district)).join(', ')
    : 'Nothing selected yet.');
</script>

<template>
    <div class="space-y-3" :class="{ 'pointer-events-none opacity-60': props.disabled }">
        <div>
            <div class="mb-1 flex items-center justify-between">
                <label class="text-sm font-medium">Districts <span class="font-normal text-slate-400">(select one or more)</span></label>
                <button type="button" class="text-xs text-brand-600 hover:underline" @click="clearAll">Clear</button>
            </div>
            <input v-model="search" class="input" placeholder="Search district..." />
            <div class="mt-2 max-h-56 overflow-y-auto rounded-lg border border-slate-200 p-1 text-sm">
                <template v-for="[div, ds] in shownDivisions" :key="div">
                    <div class="mt-1 flex items-center justify-between px-1 text-xs font-semibold tracking-wide text-slate-400 uppercase">
                        {{ div }}
                        <button type="button" class="font-normal text-brand-600 normal-case hover:underline" @click="toggleDivision(ds)">
                            {{ ds.every((d) => districts.has(d)) ? 'unselect all' : 'select all' }}
                        </button>
                    </div>
                    <div class="grid grid-cols-2 gap-x-2">
                        <label v-for="d in ds" :key="d" class="flex cursor-pointer items-center gap-2 rounded px-1 py-1 hover:bg-slate-50">
                            <input type="checkbox" class="h-4 w-4 accent-brand-600" :checked="districts.has(d)" @change="toggleDistrict(d, $event.target.checked)" />{{ d }}
                        </label>
                    </div>
                </template>
                <p v-if="!shownDivisions.length" class="p-2 text-slate-400">No match.</p>
            </div>
        </div>
        <div v-if="picked.length">
            <div class="mb-1 flex items-center justify-between">
                <span class="text-sm font-medium">Thana / Upazila <span class="font-normal text-slate-400">(optional)</span></span>
                <button type="button" class="text-xs text-brand-600 hover:underline" @click="thanas = new Set(); emit()">Clear</button>
            </div>
            <div class="max-h-56 overflow-y-auto rounded-lg border border-slate-200 p-1 text-sm">
                <template v-for="d in picked" :key="d">
                    <div class="mt-1 px-1 text-xs font-semibold tracking-wide text-slate-400 uppercase">{{ d }}</div>
                    <div class="grid grid-cols-2 gap-x-2">
                        <label v-for="t in THANAS[d] || []" :key="t" class="flex cursor-pointer items-center gap-2 rounded px-1 py-1 hover:bg-slate-50">
                            <input type="checkbox" class="h-4 w-4 accent-brand-600" :checked="thanas.has(`${d}|${t}`)" @change="toggleThana(`${d}|${t}`, $event.target.checked)" />{{ t }}
                        </label>
                    </div>
                </template>
            </div>
            <p class="mt-1 text-xs text-slate-500">A district with no thana ticked is scraped as a whole district.</p>
        </div>
        <p class="text-xs text-slate-600">{{ summary }}</p>
    </div>
</template>
