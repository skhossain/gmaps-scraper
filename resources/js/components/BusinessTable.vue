<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { api } from '@/lib/http';
import { useAuth } from '@/lib/auth';
import { DIVISIONS, THANAS } from '@/lib/geo';
import { waNumber } from '@/lib/messaging';
import { useMessaging } from '@/lib/useMessaging';

const props = defineProps({ initial: { type: Object, required: true } }); // { templates, settings, lastTemplateId, types }
const { can } = useAuth();
const msg = useMessaging(props.initial);

const perPageSaved = (() => { try { return Number(localStorage.getItem('perPage')) || 100; } catch { return 100; } })();
const f = reactive({ search: '', type: '', district: '', thana: '', status: 'active', wa: '' });
const state = reactive({ rows: [], total: 0, page: 1, pages: 1, perPage: perPageSaved, types: props.initial.types || [], loading: false });
const error = ref('');

let req = 0;
async function load() {
    const mine = ++req;
    state.loading = true;
    try {
        const params = new URLSearchParams({ ...f, page: state.page, perPage: state.perPage });
        const d = await api('GET', '/api/businesses?' + params);
        if (mine !== req) return; // a newer request is on its way
        Object.assign(state, { rows: d.rows, total: d.total, page: d.page, pages: d.pages, perPage: d.perPage, types: d.types });
    } catch (e) {
        error.value = e.message;
    } finally {
        if (mine === req) state.loading = false;
    }
}
defineExpose({ load });
onMounted(load);

let timer;
const reload = () => { state.page = 1; load(); };
watch(() => f.search, () => { clearTimeout(timer); timer = setTimeout(reload, 300); });
watch(() => [f.type, f.district, f.thana, f.status, f.wa], reload);
watch(() => f.district, () => (f.thana = ''));
watch(() => state.perPage, (v) => { try { localStorage.setItem('perPage', v); } catch {} });
const go = (p) => { state.page = p; load(); };

const thanaOptions = computed(() => THANAS[f.district] || []);
const shownFrom = computed(() => (state.total ? (state.page - 1) * state.perPage + 1 : 0));
const exportUrl = computed(() => '/collector/export.csv?' + new URLSearchParams(f));

async function toggleNoWa(r) {
    await api('PUT', `/api/businesses/${r.id}/no-whatsapp`, { noWhatsapp: !r.no_whatsapp }).catch((e) => alert(e.message));
    load();
}
async function toggleActive(r) {
    if (r.active && !confirm(`Deactivate "${r.name}"? It can be activated again later.`)) return;
    await api('PUT', `/api/businesses/${r.id}/active`, { active: !r.active }).catch((e) => alert(e.message));
    load();
}
function send(channel, r) {
    msg.send(channel, r).then(load).catch((e) => alert('The message could not be logged: ' + e.message));
}
// Back from WhatsApp: pick up template edits and newly logged drafts.
const onVisible = () => { if (!document.hidden) { msg.reload().catch(() => {}); load(); } };
onMounted(() => document.addEventListener('visibilitychange', onVisible));
onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisible));

/* ---------- add business ---------- */
const dialog = ref(null);
const add = reactive({ name: '', phone: '', address: '', business_type: '', district: '', thana: '', map_url: '' });
const addError = ref('');
const adding = ref(false);
watch(() => add.district, () => (add.thana = ''));
function openAdd() {
    Object.assign(add, { name: '', phone: '', address: '', business_type: '', district: '', thana: '', map_url: '' });
    addError.value = '';
    dialog.value.showModal();
}
async function saveAdd() {
    adding.value = true;
    addError.value = '';
    try {
        await api('POST', '/api/businesses', add);
        dialog.value.close();
        reload();
    } catch (e) {
        addError.value = e.message;
    } finally {
        adding.value = false;
    }
}
</script>

<template>
    <section class="card">
        <div class="mb-4 flex flex-col gap-3">
            <h2 class="text-base font-semibold">Saved businesses <span class="ml-1 text-sm font-normal text-slate-500">{{ state.total ? `${state.total.toLocaleString()} found` : '' }}</span></h2>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(5,minmax(0,1fr))_auto_auto]">
                <input v-model="f.search" type="search" class="input" placeholder="Search name, phone, address" />
                <select v-model="f.type" class="input"><option value="">All types</option><option v-for="t in state.types" :key="t">{{ t }}</option></select>
                <select v-model="f.district" class="input">
                    <option value="">All districts</option>
                    <optgroup v-for="(ds, div) in DIVISIONS" :key="div" :label="div + ' Division'"><option v-for="d in ds" :key="d">{{ d }}</option></optgroup>
                </select>
                <select v-model="f.thana" class="input" :disabled="!f.district"><option value="">All thanas</option><option v-for="t in thanaOptions" :key="t">{{ t }}</option></select>
                <select v-model="f.status" class="input"><option value="active">Active</option><option value="inactive">Inactive</option><option value="all">All</option></select>
                <select v-model="f.wa" class="input"><option value="">WhatsApp: all</option><option value="yes">Has WhatsApp / unmarked</option><option value="no">No WhatsApp</option></select>
                <button v-if="can('businesses.edit')" class="btn-primary" @click="openAdd">+ Add business</button>
                <a v-if="can('businesses.export')" :href="exportUrl" class="btn bg-slate-900 text-white hover:bg-slate-700">Download CSV</a>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <label class="font-medium" for="tpl">Message template</label>
                <select id="tpl" v-model="msg.templateId.value" class="input max-w-xs" @change="msg.remember()">
                    <option value="">{{ msg.templates.value.length ? '- No template (Hello {name}) -' : 'No templates yet' }}</option>
                    <option v-for="t in msg.templates.value" :key="t.id" :value="t.id">{{ t.title }}</option>
                </select>
                <Link v-if="can('templates.manage')" href="/templates" class="text-brand-600 hover:underline">Manage templates</Link>
            </div>
        </div>
        <p v-if="error" class="mb-2 text-sm text-red-600">{{ error }}</p>

        <!-- Desktop: table -->
        <div class="hidden overflow-x-auto md:block" :class="{ 'opacity-60': state.loading }">
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-slate-500 uppercase">
                    <tr class="border-b border-slate-100">
                        <th class="py-2 pr-4">Name</th><th class="pr-4">Phone</th><th class="pr-4">Address</th><th class="pr-4">Type</th>
                        <th class="pr-4">District</th><th class="pr-4">Thana</th><th class="pr-4">Map</th><th class="pr-4">Send message</th><th class="pr-4">Sent</th><th>Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="r in state.rows" :key="r.id" :class="{ 'bg-slate-50 text-slate-400': !r.active }">
                        <td class="py-2.5 pr-4 align-top font-medium">{{ r.name }}</td>
                        <td class="py-2.5 pr-4 align-top whitespace-nowrap"><a :href="'tel:+' + waNumber(r.phone)">{{ r.phone }}</a></td>
                        <td class="min-w-[16rem] py-2.5 pr-4 align-top">{{ r.address || '-' }}</td>
                        <td class="py-2.5 pr-4 align-top">{{ r.business_type || '-' }}</td>
                        <td class="py-2.5 pr-4 align-top">{{ r.district || '-' }}</td>
                        <td class="py-2.5 pr-4 align-top">{{ r.thana || '-' }}</td>
                        <td class="py-2.5 pr-4 align-top"><a v-if="/^https?:\/\//.test(r.map_url)" :href="r.map_url" target="_blank" rel="noopener" class="text-brand-600 hover:underline">Open</a><span v-else>-</span></td>
                        <td class="space-x-2 py-2.5 pr-4 align-top whitespace-nowrap">
                            <button class="rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-40" :disabled="!r.active || r.no_whatsapp" :title="r.no_whatsapp ? 'No WhatsApp on this number' : ''" @click="send('whatsapp', r)">WhatsApp</button>
                            <button class="rounded-md bg-slate-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-slate-900 disabled:opacity-40" :disabled="!r.active" @click="send('sms', r)">SMS</button>
                            <button class="rounded-md border px-2 py-1 text-xs font-semibold" :class="r.no_whatsapp ? 'border-red-300 bg-red-50 text-red-700' : 'border-slate-300 text-slate-500 hover:bg-slate-50'"
                                :title="r.no_whatsapp ? 'Marked: no WhatsApp on this number. Click to undo.' : 'Mark: this number has no WhatsApp'" @click="toggleNoWa(r)">{{ r.no_whatsapp ? 'No WhatsApp ✕' : 'No WA' }}</button>
                        </td>
                        <td class="py-2.5 pr-4 align-top whitespace-nowrap">
                            <Link :href="`/crm?business=${r.id}`" title="Open message history" class="inline-block min-w-[2rem] rounded-md border border-slate-300 px-2 py-1 text-center text-xs font-semibold hover:bg-slate-50" :class="r.sent_count ? 'text-brand-700' : 'text-slate-400'">{{ r.sent_count }}</Link>
                            <span v-if="r.draft_count" class="ml-1.5 text-xs text-amber-600">+{{ r.draft_count }} draft</span>
                        </td>
                        <td class="py-2.5 align-top">
                            <button class="rounded-md p-1.5 hover:bg-slate-100" :class="r.active ? 'text-emerald-600' : 'text-slate-400'" :title="r.active ? 'Active - click to deactivate' : 'Inactive - click to activate'" @click="toggleActive(r)">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4"><path d="M12 2v10" /><path d="M18.4 6.6a9 9 0 1 1-12.8 0" /></svg>
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Phones: cards -->
        <ul class="divide-y divide-slate-100 md:hidden" :class="{ 'opacity-60': state.loading }">
            <li v-for="r in state.rows" :key="r.id" class="space-y-1.5 py-3.5" :class="{ 'text-slate-400': !r.active }">
                <p class="text-base font-medium">{{ r.name }}</p>
                <a :href="'tel:+' + waNumber(r.phone)" class="block text-[0.95rem]">{{ r.phone }}</a>
                <p v-if="r.address" class="text-sm text-slate-500">{{ r.address }}</p>
                <div class="flex flex-wrap gap-1.5 text-xs">
                    <span v-for="c in [r.business_type, r.district, r.thana].filter(Boolean)" :key="c" class="rounded-full bg-slate-100 px-2.5 py-0.5 text-slate-600">{{ c }}</span>
                    <a v-if="/^https?:\/\//.test(r.map_url)" :href="r.map_url" target="_blank" rel="noopener" class="rounded-full bg-slate-100 px-2.5 py-0.5 text-brand-600">Map</a>
                </div>
                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <button class="rounded-md bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white disabled:opacity-40" :disabled="!r.active || r.no_whatsapp" @click="send('whatsapp', r)">WhatsApp</button>
                    <button class="rounded-md bg-slate-700 px-3.5 py-2 text-sm font-semibold text-white disabled:opacity-40" :disabled="!r.active" @click="send('sms', r)">SMS</button>
                    <button class="rounded-md border px-3 py-2 text-sm font-semibold" :class="r.no_whatsapp ? 'border-red-300 bg-red-50 text-red-700' : 'border-slate-300 text-slate-500'" @click="toggleNoWa(r)">{{ r.no_whatsapp ? 'No WhatsApp ✕' : 'No WA' }}</button>
                    <Link :href="`/crm?business=${r.id}`" class="rounded-md border border-slate-300 px-3 py-2 text-sm font-semibold" :class="r.sent_count ? 'text-brand-700' : 'text-slate-400'">{{ r.sent_count }} sent<span v-if="r.draft_count" class="text-amber-600"> +{{ r.draft_count }}</span></Link>
                    <button class="rounded-md border border-slate-200 p-2.5" :class="r.active ? 'text-emerald-600' : 'text-slate-400'" :aria-label="r.active ? 'Deactivate' : 'Activate'" @click="toggleActive(r)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4"><path d="M12 2v10" /><path d="M18.4 6.6a9 9 0 1 1-12.8 0" /></svg>
                    </button>
                </div>
            </li>
        </ul>

        <p v-if="!state.rows.length && !state.loading" class="py-8 text-center text-sm text-slate-500">No businesses match. Run a search or change the filters.</p>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm">
            <label class="flex items-center gap-2">Per page
                <select v-model.number="state.perPage" class="input w-auto" @change="reload"><option v-for="n in [100, 200, 400, 500]" :key="n" :value="n">{{ n }}</option></select>
            </label>
            <span class="text-slate-500">{{ state.total ? `Showing ${shownFrom}-${shownFrom + state.rows.length - 1} of ${state.total.toLocaleString()}` : '' }}</span>
            <div class="flex items-center gap-2">
                <button class="btn-outline" :disabled="state.page <= 1" @click="go(state.page - 1)">Previous</button>
                <span class="text-slate-500">Page {{ state.page }} of {{ state.pages }}</span>
                <button class="btn-outline" :disabled="state.page >= state.pages" @click="go(state.page + 1)">Next</button>
            </div>
        </div>
    </section>

    <dialog ref="dialog" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-xl p-0 backdrop:bg-black/40">
        <form class="max-h-[90vh] space-y-4 overflow-y-auto p-5" @submit.prevent="saveAdd">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold">Add business</h2>
                <button type="button" class="text-2xl leading-none text-slate-400" aria-label="Close" @click="dialog.close()">&times;</button>
            </div>
            <div><label class="mb-1 block text-sm font-medium">Name <span class="text-red-600">*</span></label><input v-model="add.name" class="input" required maxlength="200" autocomplete="off" /></div>
            <div><label class="mb-1 block text-sm font-medium">Phone <span class="text-red-600">*</span></label><input v-model="add.phone" class="input" required type="tel" inputmode="tel" maxlength="40" placeholder="01XXXXXXXXX" autocomplete="off" /></div>
            <div><label class="mb-1 block text-sm font-medium">Address</label><input v-model="add.address" class="input" maxlength="500" autocomplete="off" /></div>
            <div>
                <label class="mb-1 block text-sm font-medium">Type</label>
                <input v-model="add.business_type" class="input" list="typeList" maxlength="100" placeholder="e.g. Tiles showroom" autocomplete="off" />
                <datalist id="typeList"><option v-for="t in state.types" :key="t" :value="t" /></datalist>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="mb-1 block text-sm font-medium">District</label>
                    <select v-model="add.district" class="input">
                        <option value="">Select a district</option>
                        <optgroup v-for="(ds, div) in DIVISIONS" :key="div" :label="div + ' Division'"><option v-for="d in ds" :key="d">{{ d }}</option></optgroup>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Thana</label>
                    <select v-model="add.thana" class="input" :disabled="!add.district">
                        <option value="">{{ add.district ? 'Select a thana' : 'Select a district first' }}</option>
                        <option v-for="t in THANAS[add.district] || []" :key="t">{{ t }}</option>
                    </select>
                </div>
            </div>
            <div><label class="mb-1 block text-sm font-medium">Map link</label><input v-model="add.map_url" class="input" type="url" maxlength="1000" placeholder="https://maps.google.com/..." autocomplete="off" /></div>
            <p v-if="addError" class="text-sm text-red-600">{{ addError }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn-outline" @click="dialog.close()">Cancel</button>
                <button class="btn-primary" :disabled="adding">Save</button>
            </div>
        </form>
    </dialog>
</template>
