<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { api } from '@/lib/http';
import { formatTime, useAuth } from '@/lib/auth';
import { DIVISIONS, THANAS } from '@/lib/geo';

const { can } = useAuth();
const canPaid = can('whatsapp.paid'); // mass sending is paid by Meta: needs its own permission
const props = defineProps({ configured: Boolean, max: Number, placeholders: Array, types: Array, templates: Array });

/* ---------- 1. who ---------- */
const f = reactive({ district: '', thana: '', type: '', search: '' });
const skipSent = ref(true);
const preview = ref(null);
let previewTimer;
async function refreshPreview() {
    preview.value = await api('POST', '/api/bulk/preview', { filters: f, skipSent: skipSent.value }).catch(() => null);
}
watch([() => ({ ...f }), skipSent], () => { clearTimeout(previewTimer); previewTimer = setTimeout(refreshPreview, 300); }, { deep: true });
watch(() => f.district, () => (f.thana = ''));

/* ---------- 2. message ---------- */
const mode = ref('template');
const text = ref('');
const localTpl = ref('');
watch(localTpl, (id) => { const t = props.templates.find((x) => x.id === Number(id)); if (t) text.value = t.body; });
const meta = reactive({ list: null, error: '', pick: '', name: '', language: 'en', params: 'name' });
async function loadMeta() {
    try { meta.list = (await api('GET', '/api/whatsapp/templates')).templates; } catch (e) { meta.error = e.message; meta.list = []; }
}
const picked = computed(() => meta.list?.[Number(meta.pick)] ?? null);
watch(() => meta.pick, () => {
    if (!picked.value) return;
    meta.name = picked.value.name;
    meta.language = picked.value.language;
    if (picked.value.params) meta.params = picked.value.params.join(', ');
});
const warnings = computed(() => {
    const t = picked.value;
    if (!t) return [];
    const w = [];
    if (t.status !== 'APPROVED') w.push(`Status is ${t.status}; it can only be sent once APPROVED.`);
    if (t.variables && !t.params) w.push(`This template has ${t.variables} variable(s) but was not submitted from here; fill the fields below in order.`);
    if (t.hasMedia) w.push('This template has a media header or buttons, which bulk sending does not support yet.');
    return w;
});

/* ---------- 3. send + progress ---------- */
const limit = ref(100);
const delay = ref(1.5);
const error = ref('');
const run = ref(null);
const active = computed(() => ['queued', 'running'].includes(run.value?.status));
const done = computed(() => (run.value ? run.value.sent + run.value.failed + run.value.skipped : 0));
let poll;
async function tick() {
    run.value = (await api('GET', '/api/bulk/status').catch(() => ({ run: run.value }))).run;
    clearTimeout(poll);
    if (active.value) poll = setTimeout(tick, 1500);
    else refreshPreview();
}
async function start() {
    error.value = '';
    const total = preview.value?.total || 0;
    if (!total) return (error.value = 'No matching businesses.');
    const n = Math.min(Number(limit.value) || 1, props.max);
    if (!confirm(`Send a WhatsApp message to up to ${Math.min(n, total)} businesses now?`)) return;
    const body = { filters: f, skipSent: skipSent.value, mode: mode.value, limit: n, delayMs: Math.round(Number(delay.value) * 1000) };
    if (mode.value === 'text') body.text = text.value;
    else body.template = { name: meta.name.trim(), language: meta.language.trim(), params: meta.params.split(',').map((s) => s.trim()).filter(Boolean) };
    try {
        await api('POST', '/api/bulk/start', body);
        tick();
    } catch (e) {
        error.value = e.message;
    }
}
const stop = () => api('POST', '/api/bulk/stop').then(tick);
const STATE = { queued: 'Waiting for the queue worker...', running: 'Running...', done: 'Finished', stopped: 'Stopped', failed: 'Stopped' };

onMounted(() => { refreshPreview(); loadMeta(); tick(); });
onBeforeUnmount(() => clearTimeout(poll));
</script>

<template>
    <AppLayout title="Bulk WhatsApp">
        <p v-if="!configured" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            WhatsApp API is not configured. Set <code>WHATSAPP_TOKEN</code> and <code>WHATSAPP_PHONE_NUMBER_ID</code> in <code>.env</code>.
        </p>
        <div class="grid gap-4 lg:grid-cols-2">
            <section class="card space-y-3">
                <h2 class="text-base font-semibold">1. Who to send to</h2>
                <div class="grid gap-2 sm:grid-cols-2">
                    <select v-model="f.district" class="input">
                        <option value="">All districts</option>
                        <optgroup v-for="(ds, div) in DIVISIONS" :key="div" :label="div + ' Division'"><option v-for="d in ds" :key="d">{{ d }}</option></optgroup>
                    </select>
                    <select v-model="f.thana" class="input" :disabled="!f.district"><option value="">All thanas</option><option v-for="t in THANAS[f.district] || []" :key="t">{{ t }}</option></select>
                    <select v-model="f.type" class="input sm:col-span-2"><option value="">All business types</option><option v-for="t in types" :key="t">{{ t }}</option></select>
                    <input v-model="f.search" class="input sm:col-span-2" placeholder="Search name / phone / address" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="skipSent" type="checkbox" class="h-4 w-4 accent-brand-600" /> Skip businesses already sent a WhatsApp message</label>
                <p class="text-xs text-slate-500">Inactive businesses and numbers marked "No WhatsApp" are always skipped.</p>
                <div class="rounded-lg bg-slate-50 p-3">
                    <p><span class="text-2xl font-bold">{{ preview ? preview.total.toLocaleString() : '-' }}</span> <span class="text-sm text-slate-500">matching businesses</span></p>
                    <ul class="mt-1 text-xs text-slate-500">
                        <li v-for="s in preview?.sample || []" :key="s.id">{{ s.name }} - {{ s.phone }}</li>
                        <li v-if="preview?.total > 5">...</li>
                    </ul>
                </div>
            </section>

            <section class="card space-y-3">
                <h2 class="text-base font-semibold">2. Message</h2>
                <div class="flex gap-4 text-sm">
                    <label class="flex items-center gap-2"><input v-model="mode" type="radio" value="template" class="accent-brand-600" /> Approved Meta template</label>
                    <label class="flex items-center gap-2"><input v-model="mode" type="radio" value="text" class="accent-brand-600" /> Free text</label>
                </div>
                <div v-if="mode === 'template'" class="space-y-2">
                    <select v-model="meta.pick" class="input">
                        <option value="">{{ meta.list === null ? 'Loading Meta templates...' : meta.error ? 'Could not load Meta templates: ' + meta.error : '- Pick a template from Meta (or type below) -' }}</option>
                        <option v-for="(t, i) in meta.list || []" :key="t.name + t.language" :value="i">{{ t.name }} ({{ t.language }}) - {{ t.status }}</option>
                    </select>
                    <p v-if="picked" class="rounded-lg bg-slate-50 p-2 text-sm whitespace-pre-wrap">{{ picked.body }}</p>
                    <p v-if="warnings.length" class="text-sm text-amber-700">{{ warnings.join(' ') }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <input v-model="meta.name" class="input" placeholder="Template name (e.g. hello_offer)" />
                        <input v-model="meta.language" class="input" placeholder="Language (en, bn, en_US)" />
                    </div>
                    <p class="text-xs text-slate-500">Body variables in order: <code v-pre>{{1}}, {{2}}</code>, ... Pick the field for each one (comma-separated, from: {{ placeholders.join(', ') }}).</p>
                    <input v-model="meta.params" class="input" placeholder="name, company" />
                    <p class="text-xs text-slate-500">Messages to people who haven't written to you in the last 24 hours must use a template approved in Meta Business Manager.</p>
                </div>
                <div v-else class="space-y-2">
                    <select v-model="localTpl" class="input"><option value="">- Pick a saved template -</option><option v-for="t in templates" :key="t.id" :value="t.id">{{ t.title }}</option></select>
                    <textarea v-model="text" rows="6" maxlength="4000" class="input" placeholder="Hello {name}, ..."></textarea>
                    <p class="text-xs text-amber-700">Free text is delivered only if the person messaged you in the last 24 hours. Otherwise WhatsApp rejects it.</p>
                </div>

                <h2 class="pt-2 text-base font-semibold">3. Send</h2>
                <div class="grid grid-cols-2 gap-2 text-sm">
                    <label>Max recipients <input v-model.number="limit" type="number" min="1" :max="max" class="input mt-1" /></label>
                    <label>Delay between messages (s) <input v-model.number="delay" type="number" min="0.3" max="10" step="0.1" class="input mt-1" /></label>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button class="btn bg-emerald-600 text-white hover:bg-emerald-700" :disabled="active || !configured || !canPaid" @click="start">Send to all matching</button>
                    <button v-if="active" class="btn bg-red-600 text-white hover:bg-red-700" @click="stop">Stop</button>
                    <span class="text-sm text-red-600">{{ error }}</span>
                </div>
                <p v-if="!canPaid" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">Bulk sending is paid by Meta. You need the "paid messages" permission; ask an admin.</p>
            </section>
        </div>

        <section v-if="run" class="card">
            <h2 class="mb-2 text-base font-semibold">Progress <span class="ml-2 text-sm font-normal text-slate-500">{{ STATE[run.status] }} · started {{ formatTime(run.created_at) }}</span></h2>
            <div class="h-2 overflow-hidden rounded-full bg-slate-100"><div class="h-full bg-emerald-600 transition-all" :style="{ width: (run.total ? (done / run.total) * 100 : 0) + '%' }"></div></div>
            <p class="mt-2 text-sm">Sent {{ run.sent }} · Failed {{ run.failed }} · Skipped {{ run.skipped }} · Total {{ run.total }}</p>
            <p v-if="run.stop_reason" class="mt-1 text-sm text-red-700">{{ run.stop_reason }}</p>
            <p v-if="run.status === 'queued'" class="mt-1 text-sm text-amber-700">If this does not start, the queue worker is not running (<code>php artisan queue:work</code>).</p>
            <ul v-if="run.errors.length" class="mt-2 space-y-0.5 text-xs text-red-700">
                <li v-for="e in run.errors" :key="e.id">{{ e.name }} ({{ e.phone }}): {{ e.error }}</li>
            </ul>
        </section>
    </AppLayout>
</template>
