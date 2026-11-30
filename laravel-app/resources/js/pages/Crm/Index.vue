<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { waNumber } from '@/lib/messaging';
import { startCall, callState } from '@/lib/calls';
import { api } from '@/lib/http';
import { useAuth, formatTime } from '@/lib/auth';
import { DIVISIONS, THANAS } from '@/lib/geo';
import { useMessaging } from '@/lib/useMessaging';

const props = defineProps({ settings: Object, types: Array, templates: Array, lastTemplateId: Number, noteKinds: Array, selected: Number });
const { user, can } = useAuth();
const isAdmin = computed(() => user.value.role === 'admin');
const msg = useMessaging(props);
const KIND_LABEL = { note: 'Note', call: 'Call', meeting: 'Meeting', whatsapp: 'WhatsApp', sms: 'SMS', email: 'Email' };

/* ---------- list ---------- */
const f = reactive({ search: '', type: '', district: '', thana: '' });
const list = ref([]);
const searching = ref(false);
const types = ref(props.types);
let req = 0;
async function loadList() {
    const mine = ++req;
    const d = await api('GET', '/api/crm/businesses?' + new URLSearchParams(f));
    if (mine !== req) return;
    list.value = d.businesses;
    searching.value = d.searching;
    types.value = d.types;
}
let timer;
watch(() => f.search, () => { viewing.value = false; clearTimeout(timer); timer = setTimeout(loadList, 150); });
watch(() => [f.type, f.district, f.thana], () => { viewing.value = false; loadList(); });
watch(() => f.district, () => (f.thana = ''));

/* ---------- one business ---------- */
const selectedId = ref(props.selected);
const viewing = ref(!!props.selected); // phones: list or detail, not both
const detail = ref(null);
const compose = ref('');
const noteForm = reactive({ kind: 'note', note: '' });

async function loadDetail() {
    if (!selectedId.value) return;
    try {
        const d = await api('GET', `/api/crm/businesses/${selectedId.value}`);
        const changed = detail.value?.business.id !== d.business.id;
        detail.value = d;
        if (changed) composeFromTemplate();
    } catch {
        selectedId.value = null;
        viewing.value = false;
    }
}
function select(id) {
    selectedId.value = id;
    viewing.value = true;
    history.replaceState(history.state, '', '/crm?business=' + id);
    loadDetail();
}
const refresh = () => Promise.all([loadDetail(), loadList()]);
function composeFromTemplate() {
    if (detail.value) compose.value = msg.buildMessage(detail.value.business);
}
function send(channel) {
    const text = compose.value.trim();
    if (!detail.value || !text) return;
    msg.send(channel, detail.value.business, text).then(refresh).catch((e) => alert('The message could not be logged: ' + e.message));
}
const b = computed(() => detail.value?.business);
const sentCount = computed(() => detail.value?.messages.filter((m) => m.status === 'sent').length ?? 0);
const hint = computed(() => !b.value?.active ? 'This business is inactive. Activate it to send messages.'
    : b.value?.no_whatsapp ? 'This number is marked as having no WhatsApp. Use SMS.' : 'Saved as a draft; mark it sent below once it really went out.');

async function act(method, url, body, confirmText) {
    if (confirmText && !confirm(confirmText)) return;
    try { await api(method, url, body); } catch (e) { alert(e.message); }
    refresh();
}
function toggleActive() {
    const x = b.value;
    act('PUT', `/api/businesses/${x.id}/active`, { active: !x.active }, x.active ? `Deactivate "${x.name}"? It can be activated again later.` : null);
}
async function addNote() {
    if (!noteForm.note.trim()) return;
    await act('POST', `/api/crm/businesses/${selectedId.value}/notes`, { ...noteForm });
    noteForm.note = '';
}

const onVisible = () => { if (!document.hidden) { refresh(); msg.reload().catch(() => {}); } };
onMounted(() => { loadList(); loadDetail(); document.addEventListener('visibilitychange', onVisible); });
onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisible));
</script>

<template>
    <AppLayout title="CRM">
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))]">
            <input v-model="f.search" type="search" class="input sm:col-span-2 lg:col-span-1" placeholder="Search by name or mobile number" autocomplete="off" />
            <select v-model="f.type" class="input"><option value="">All types</option><option v-for="t in types" :key="t">{{ t }}</option></select>
            <select v-model="f.district" class="input">
                <option value="">All districts</option>
                <optgroup v-for="(ds, div) in DIVISIONS" :key="div" :label="div + ' Division'"><option v-for="d in ds" :key="d">{{ d }}</option></optgroup>
            </select>
            <select v-model="f.thana" class="input" :disabled="!f.district"><option value="">All thanas</option><option v-for="t in THANAS[f.district] || []" :key="t">{{ t }}</option></select>
        </div>

        <div class="grid gap-6 lg:grid-cols-5">
            <section class="card lg:col-span-2" :class="{ 'max-lg:hidden': viewing }">
                <h2 class="mb-3 text-sm font-semibold text-slate-500">{{ searching ? `Search results (${list.length})` : `Contacted businesses (${list.length})` }}</h2>
                <ul class="max-h-[70vh] divide-y divide-slate-100 overflow-y-auto">
                    <li v-for="x in list" :key="x.id">
                        <button class="block w-full px-2 py-3 text-left hover:bg-slate-50" :class="{ 'bg-brand-50': x.id === selectedId }" @click="select(x.id)">
                            <div class="text-sm font-medium" :class="{ 'text-slate-400': !x.active }">{{ x.name }}{{ x.active ? '' : ' (inactive)' }}{{ x.no_whatsapp ? ' · no WA' : '' }}</div>
                            <div class="text-xs text-slate-500">{{ x.phone }}</div>
                            <div class="mt-0.5 text-xs text-slate-400">{{ x.sent_count }} sent<template v-if="x.draft_count"> · {{ x.draft_count }} draft</template><template v-if="x.note_count"> · {{ x.note_count }} notes</template></div>
                        </button>
                    </li>
                </ul>
                <p v-if="!list.length" class="py-6 text-center text-sm text-slate-500">{{ searching ? 'No business matches.' : 'No messages or notes yet. Search to find a business.' }}</p>
            </section>

            <section class="space-y-4 sm:space-y-6 lg:col-span-3" :class="{ 'max-lg:hidden': !viewing }">
                <div v-if="!b" class="rounded-xl border border-dashed border-slate-300 bg-white p-10 text-center text-sm text-slate-500">Select a business from the list, or search above.</div>
                <template v-else>
                    <button class="btn-outline lg:hidden" @click="viewing = false">&larr; All businesses</button>
                    <div class="card">
                        <h2 class="text-lg font-semibold">{{ b.name }}</h2>
                        <p class="mt-1 text-sm font-medium">{{ b.phone }}</p>
                        <p class="mt-1 text-sm text-slate-500">{{ b.address }}</p>
                        <p class="mt-1 text-xs text-slate-400">{{ [b.business_type, b.thana, b.district].filter(Boolean).join(' · ') }}</p>
                        <p v-if="b.no_whatsapp" class="mt-2 text-sm font-semibold text-red-700">No WhatsApp on this number</p>
                        <p v-if="!b.active" class="mt-2 text-sm font-semibold text-amber-700">Inactive</p>
                        <div class="mt-2 flex flex-wrap items-center gap-3">
                            <template v-if="can('crm.write', 'businesses.edit')">
                                <button class="rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold text-slate-600 hover:bg-slate-50" @click="act('PUT', `/api/businesses/${b.id}/no-whatsapp`, { noWhatsapp: !b.no_whatsapp })">{{ b.no_whatsapp ? 'Undo "no WhatsApp"' : 'Mark: no WhatsApp' }}</button>
                                <button class="rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold hover:bg-slate-50" :class="b.active ? 'text-amber-700' : 'text-emerald-700'"
                                    @click="toggleActive">{{ b.active ? 'Deactivate' : 'Activate' }}</button>
                            </template>
                            <a v-if="/^https?:\/\//.test(b.map_url)" :href="b.map_url" target="_blank" rel="noopener" class="text-sm text-brand-600 hover:underline">Open in Maps</a>
                            <Link v-if="can('inbox.view')" :href="`/inbox?wa=${waNumber(b.phone)}`" class="text-sm font-semibold text-emerald-700 hover:underline">Chat in inbox (API)</Link>
                            <button v-if="can('calls.make')" class="rounded-md border border-emerald-600 px-2 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-50 disabled:opacity-40" :disabled="b.no_whatsapp || !!callState.current" @click="startCall(waNumber(b.phone), b.name)">☎ WhatsApp call</button>
                        </div>
                    </div>

                    <div v-if="can('crm.write', 'businesses.edit')" class="card">
                        <h3 class="mb-3 text-base font-semibold">Send message</h3>
                        <div class="space-y-2">
                            <select v-model="msg.templateId.value" class="input" @change="composeFromTemplate(); msg.remember()">
                                <option value="">No template (write your own)</option>
                                <option v-for="t in msg.templates.value" :key="t.id" :value="t.id">{{ t.title }}</option>
                            </select>
                            <textarea v-model="compose" rows="4" maxlength="4000" class="input" placeholder="Write a message, or pick a template"></textarea>
                            <div class="flex flex-wrap items-center gap-2">
                                <button class="btn bg-emerald-600 text-white hover:bg-emerald-700" :disabled="!b.active || b.no_whatsapp" @click="send('whatsapp')">WhatsApp</button>
                                <button class="btn bg-slate-700 text-white hover:bg-slate-900" :disabled="!b.active" @click="send('sms')">SMS</button>
                                <span class="text-xs text-slate-500">{{ hint }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="card">
                        <h3 class="mb-3 text-base font-semibold">Messages <span class="ml-1 text-sm font-normal text-slate-500">{{ sentCount }} sent<template v-if="detail.messages.length > sentCount">, {{ detail.messages.length - sentCount }} draft</template></span></h3>
                        <ul class="space-y-3">
                            <li v-for="m in detail.messages" :key="m.id" class="rounded-lg border p-3" :class="m.status === 'sent' ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/40'">
                                <div class="mb-1 flex flex-wrap items-center gap-2 text-xs">
                                    <span class="rounded-full px-2 py-0.5 font-semibold" :class="m.channel === 'whatsapp' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700'">{{ m.channel === 'whatsapp' ? 'WhatsApp' : 'SMS' }}</span>
                                    <span class="rounded-full px-2 py-0.5 font-semibold" :class="m.status === 'sent' ? 'bg-emerald-600 text-white' : 'bg-amber-200 text-amber-900'">{{ m.status === 'sent' ? 'Sent' : 'Draft' }}</span>
                                    <span class="text-slate-500">{{ formatTime(m.status === 'sent' ? m.sent_at : m.created_at) }}{{ m.user ? ' · ' + m.user.username : '' }}</span>
                                </div>
                                <p class="text-sm whitespace-pre-wrap">{{ m.body }}</p>
                                <div v-if="can('crm.write', 'businesses.edit') && (m.status !== 'sent' || isAdmin)" class="mt-2 flex gap-3 text-xs font-medium">
                                    <button :class="m.status === 'sent' ? 'text-slate-600' : 'text-emerald-700'" class="hover:underline" @click="act('PUT', `/api/messages/${m.id}/status`, { status: m.status === 'sent' ? 'draft' : 'sent' })">{{ m.status === 'sent' ? 'Mark as draft' : 'Mark as sent' }}</button>
                                    <button class="text-red-600 hover:underline" @click="act('DELETE', `/api/messages/${m.id}`, undefined, 'Delete this message record?')">Delete</button>
                                </div>
                            </li>
                        </ul>
                        <p v-if="!detail.messages.length" class="text-sm text-slate-500">No messages yet.</p>
                    </div>

                    <div class="card">
                        <h3 class="mb-3 text-base font-semibold">Contact log</h3>
                        <form v-if="can('crm.write')" class="mb-4 flex flex-col gap-2 sm:flex-row" @submit.prevent="addNote">
                            <select v-model="noteForm.kind" class="input sm:w-36"><option v-for="k in noteKinds" :key="k" :value="k">{{ KIND_LABEL[k] || k }}</option></select>
                            <input v-model="noteForm.note" class="input min-w-0 flex-1" required maxlength="4000" placeholder="What happened? e.g. Called, interested, call back Sunday" />
                            <button class="btn-primary">Add</button>
                        </form>
                        <ul class="space-y-3">
                            <li v-for="n in detail.notes" :key="n.id" class="rounded-lg border border-slate-200 p-3">
                                <div class="mb-1 flex flex-wrap items-center gap-2 text-xs">
                                    <span class="rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">{{ KIND_LABEL[n.kind] || n.kind }}</span>
                                    <span class="text-slate-500">{{ formatTime(n.created_at) }}{{ n.user ? ' · ' + n.user.username : '' }}</span>
                                </div>
                                <p class="text-sm whitespace-pre-wrap">{{ n.note }}</p>
                                <button v-if="isAdmin" class="mt-2 text-xs font-medium text-red-600 hover:underline" @click="act('DELETE', `/api/notes/${n.id}`, undefined, 'Delete this note?')">Delete</button>
                            </li>
                        </ul>
                        <p v-if="!detail.notes.length" class="text-sm text-slate-500">No contact notes yet.</p>
                    </div>
                </template>
            </section>
        </div>
    </AppLayout>
</template>
