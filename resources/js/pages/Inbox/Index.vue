<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { api } from '@/lib/http';
import { useAuth, formatTime } from '@/lib/auth';
import { waNumber } from '@/lib/messaging';
import { on } from '@/lib/realtime';
import { startCall, callState } from '@/lib/calls';

const props = defineProps({ configured: Boolean, open: String });
const { can } = useAuth();
// Paid WhatsApp messages (templates, anything outside the free 24-hour window) need their own permission.
const canPaid = computed(() => can('whatsapp.paid'));

/* ---------- conversation list ---------- */
const convs = ref([]);
const search = ref('');
let listReq = 0;
async function loadList() {
    const mine = ++listReq;
    const d = await api('GET', '/api/inbox/conversations?search=' + encodeURIComponent(search.value.trim())).catch(() => null);
    if (d && mine === listReq) convs.value = d.conversations;
}
let searchTimer;
const onSearch = () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadList, 250); };
const titleOf = (c) => c.business_name || c.name || '+' + c.wa_id;
const shortTime = (s) => {
    const d = new Date(s);
    return d.toDateString() === new Date().toDateString() ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { day: 'numeric', month: 'short' });
};

/* ---------- one conversation ---------- */
const current = ref(null);   // wa_id
const conv = ref(null);
const messages = ref([]);
const hasOlder = ref(false);
const thread = ref(null);
const viewing = ref(false);  // phones: list or thread

async function openConversation(waId) {
    current.value = waId;
    viewing.value = true;
    history.replaceState(history.state, '', '/inbox?wa=' + waId);
    try {
        const d = await api('GET', `/api/inbox/${waId}`);
        if (current.value !== waId) return;
        conv.value = d.conversation;
        messages.value = d.messages;
        hasOlder.value = d.messages.length >= 50;
        forceTemplate.value = false;
        if (!conv.value.window_open && canPaid.value) loadTemplates();
        sendError.value = '';
        await nextTick();
        scrollDown();
        if (conv.value.unread) markRead();
        loadList();
    } catch (e) {
        alert(e.message);
    }
}
function markRead() {
    api('POST', `/api/inbox/${current.value}/read`).then(() => {
        loadList();
        window.dispatchEvent(new Event('inbox:read')); // the nav badge updates at once
    }).catch(() => {});
}
async function loadOlder() {
    const h = thread.value.scrollHeight;
    const d = await api('GET', `/api/inbox/${current.value}?before=${messages.value[0].id}`);
    messages.value.unshift(...d.messages);
    hasOlder.value = d.messages.length >= 50;
    await nextTick();
    thread.value.scrollTop = thread.value.scrollHeight - h;
}
/** New messages and delivery ticks for the open conversation. */
async function refreshThread() {
    if (!current.value || !messages.value.length) return current.value && openConversation(current.value);
    const waId = current.value;
    const lastId = messages.value[messages.value.length - 1].id;
    const d = await api('GET', `/api/inbox/${waId}?after=${lastId}`).catch(() => null);
    if (!d || current.value !== waId) return;
    conv.value = d.conversation;
    // Delivery ticks of recent outgoing messages
    messages.value = messages.value.map((m) => {
        const s = d.statuses?.[m.id];
        return s && s.status !== m.status ? { ...m, status: s.status, error: s.error } : m;
    });
    if (d.messages.length) {
        const stick = atBottom();
        messages.value.push(...d.messages.filter((m) => !messages.value.some((x) => x.id === m.id)));
        if (stick) nextTick(scrollDown);
        if (d.messages.some((m) => m.direction === 'in') && !document.hidden) markRead();
    }
}
const atBottom = () => !thread.value || thread.value.scrollHeight - thread.value.scrollTop - thread.value.clientHeight < 80;
const scrollDown = () => thread.value && (thread.value.scrollTop = thread.value.scrollHeight);
function back() {
    viewing.value = false;
    current.value = null;
    history.replaceState(history.state, '', '/inbox');
}
function newChat() {
    const n = prompt('WhatsApp number (e.g. 01712345678 or +8801712345678):');
    if (n && waNumber(n).length >= 8) openConversation(waNumber(n));
}

const windowUntil = computed(() => (conv.value?.window_open ? new Date(new Date(conv.value.last_inbound_at).getTime() + 86400000) : null));
const TICKS = { sent: '✓', delivered: '✓✓', read: '✓✓', failed: '!' };
const isMedia = (m) => !!m.media_id;

/* ---------- sending ---------- */
const text = ref('');
const sending = ref(false);
const sendError = ref('');
const forceTemplate = ref(false);
const useTemplate = computed(() => !conv.value?.window_open || forceTemplate.value);
watch(useTemplate, (v) => v && conv.value && canPaid.value && loadTemplates());

function appendMessage(m) {
    if (!messages.value.some((x) => x.id === m.id)) messages.value.push(m);
    nextTick(scrollDown);
}
async function sendText() {
    const body = text.value.trim();
    if (!body || !current.value) return;
    sending.value = true;
    sendError.value = '';
    try {
        const d = await api('POST', `/api/inbox/${current.value}/messages`, { text: body });
        text.value = '';
        conv.value = d.conversation;
        appendMessage(d.message);
        loadList();
    } catch (e) {
        sendError.value = e.message;
    } finally {
        sending.value = false;
    }
}
function onKey(e) {
    if (e.key === 'Enter' && !e.shiftKey && !('ontouchstart' in window)) {
        e.preventDefault();
        sendText();
    }
}

// Approved Meta templates: the only thing allowed outside the 24-hour window.
const metaTemplates = ref(null);
const metaError = ref('');
const tplIndex = ref('');
const tplValues = ref([]);
async function loadTemplates() {
    if (metaTemplates.value) return;
    try {
        metaTemplates.value = (await api('GET', '/api/whatsapp/templates')).templates.filter((t) => t.status === 'APPROVED' && !t.hasMedia);
    } catch (e) {
        metaError.value = e.message;
        metaTemplates.value = [];
    }
}
const tpl = computed(() => metaTemplates.value?.[Number(tplIndex.value)] ?? null);
function pickTemplate() {
    const known = { name: conv.value?.business_name || conv.value?.name || '', phone: conv.value ? '+' + conv.value.wa_id : '' };
    tplValues.value = Array.from({ length: tpl.value?.variables || 0 }, (_, i) => known[tpl.value.params?.[i]] || '');
}
const tplPreview = computed(() => (tpl.value ? tpl.value.body.replace(/\{\{(\d+)\}\}/g, (m, k) => tplValues.value[k - 1] || m) : ''));
async function sendTemplate() {
    if (!tpl.value) return;
    if (tplValues.value.some((v) => !v.trim())) return (sendError.value = 'Fill in every template field.');
    sending.value = true;
    sendError.value = '';
    try {
        const d = await api('POST', `/api/inbox/${current.value}/messages`, { template: { name: tpl.value.name, language: tpl.value.language, params: tplValues.value, preview: tplPreview.value } });
        conv.value = d.conversation;
        appendMessage(d.message);
        forceTemplate.value = false;
        loadList();
    } catch (e) {
        sendError.value = e.message;
    } finally {
        sending.value = false;
    }
}

/* ---------- realtime (Reverb), plus a slow check in case the connection was down ---------- */
let listTimer;
const offs = [];
let listSoon;
const reloadListSoon = () => { clearTimeout(listSoon); listSoon = setTimeout(loadList, 300); };
function onMessage(d) {
    if (d.waId === current.value && d.message) {
        if (d.conversation) conv.value = d.conversation;
        if (!messages.value.some((x) => x.id === d.message.id)) {
            const stick = atBottom();
            messages.value.push(d.message);
            if (stick || d.message.direction !== 'in') nextTick(scrollDown);
        }
        if (d.message.direction === 'in' && !document.hidden) markRead();
    }
    reloadListSoon();
    if (d.message?.type === 'call' && tab.value === 'calls') loadCalls();
}
function onStatus(d) {
    if (d.waId !== current.value) return;
    messages.value = messages.value.map((m) => (m.id === d.id ? { ...m, status: d.status, error: d.error } : m));
}
const onVisible = () => { if (!document.hidden) { loadList(); refreshThread(); } };
onMounted(() => {
    loadList();
    if (props.open) openConversation(props.open);
    offs.push(on('inbox', 'wa.message', onMessage), on('inbox', 'wa.status', onStatus));
    listTimer = setInterval(() => { if (!document.hidden) { loadList(); refreshThread(); } }, 60000);
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    clearInterval(listTimer);
    offs.forEach((off) => off());
    document.removeEventListener('visibilitychange', onVisible);
});

/* ---------- calls ---------- */
const tab = ref('chats');
const calls = ref([]);
const CALL_LABEL = { completed: 'Completed', missed: 'Missed', rejected: 'Rejected', no_answer: 'No answer', failed: 'Failed', ringing: 'Ringing', connecting: 'Connecting', accepted: 'In progress' };
const BAD = ['missed', 'rejected', 'failed', 'no_answer'];
const playing = ref(null); // call id whose recording player is open
async function loadCalls() {
    calls.value = (await api('GET', '/api/calls?limit=100').catch(() => ({ calls: [] }))).calls;
}
watch(tab, (t) => { if (t === 'calls') { loadCalls(); if (can('settings.manage')) loadCalling(); } });
const fmtDuration = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

function call() {
    if (conv.value) startCall(conv.value.wa_id, titleOf(conv.value));
}
async function askPermission() {
    if (!confirm('Send this customer a WhatsApp request to allow calls from you?')) return;
    try {
        const p = await api('GET', `/api/inbox/${current.value}/call-permission`);
        if (p.status !== 'no_permission' && p.canCall) return alert(`Already allowed (${p.status}). You can call now.`);
        if (!p.canRequest) return alert('WhatsApp does not allow another permission request yet (max 1 per day, 2 per week).');
        const { message } = await api('POST', `/api/inbox/${current.value}/call-permission`, {});
        appendMessage(message);
    } catch (e) {
        alert(e.message);
    }
}

// Turning calling on for the WhatsApp number (settings.manage)
const calling = ref({ status: null, error: '' });
async function loadCalling() {
    api('GET', '/api/calls/config').then((c) => (recordingOn.value = c.recording !== false)).catch(() => {});
    try { calling.value = { status: (await api('GET', '/api/whatsapp/calling')).calling?.status ?? 'DISABLED', error: '' }; } catch (e) { calling.value = { status: null, error: e.message }; }
}
const recordingOn = ref(true);
async function setRecording(enabled) {
    try { recordingOn.value = (await api('POST', '/api/calls/recording-setting', { enabled })).recording; } catch (e) { alert(e.message); }
}
async function setCalling(enabled) {
    if (!enabled && !confirm('Turn off WhatsApp calling for the number?')) return;
    try { await api('POST', '/api/whatsapp/calling', { enabled }); loadCalling(); } catch (e) { alert(e.message); }
}
</script>

<template>
    <AppLayout title="WhatsApp Inbox">
        <p v-if="!configured" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
            WhatsApp API is not configured. Set <code>WHATSAPP_TOKEN</code> and <code>WHATSAPP_PHONE_NUMBER_ID</code> in <code>.env</code>.
        </p>
        <div class="grid gap-4 lg:grid-cols-[minmax(300px,1fr)_2fr]">
            <!-- conversations -->
            <section class="flex h-[calc(100dvh-9.5rem)] flex-col rounded-xl border border-slate-200 bg-white" :class="{ 'max-lg:hidden': viewing }">
                <div class="flex items-center gap-1 border-b border-slate-100 p-2">
                    <button v-for="t in ['chats', 'calls']" :key="t" class="flex-1 rounded-lg px-3 py-2 text-sm font-semibold capitalize" :class="tab === t ? 'bg-brand-50 text-brand-700' : 'text-slate-600 hover:bg-slate-50'" @click="tab = t">{{ t }}</button>
                    <button v-if="canPaid" class="btn-primary shrink-0" title="A new chat starts with a template (a paid message)" @click="newChat">+ New</button>
                </div>
                <div v-if="tab === 'calls'" class="min-h-0 flex-1 overflow-y-auto">
                    <div v-if="can('settings.manage')" class="m-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
                        <p class="font-semibold">Calling on your WhatsApp number</p>
                        <p class="mt-1 text-slate-600">{{ calling.error || (calling.status === 'ENABLED' ? 'Enabled: customers can call your WhatsApp number.' : calling.status ? 'Disabled: customers cannot call you yet.' : 'Checking...') }}</p>
                        <div class="mt-2 flex gap-2">
                            <button class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700" @click="setCalling(true)">Enable calling</button>
                            <button class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold hover:bg-slate-50" @click="setCalling(false)">Disable</button>
                        </div>
                        <label class="mt-3 flex items-center gap-2 border-t border-slate-200 pt-2">
                            <input type="checkbox" class="h-4 w-4 accent-brand-600" :checked="recordingOn" @change="setRecording($event.target.checked)" />
                            Record calls (saved on the server, then moved to R2)
                        </label>
                    </div>
                    <ul class="divide-y divide-slate-100">
                        <li v-for="c in calls" :key="c.id">
                            <button class="flex w-full items-center gap-3 px-3 py-2.5 text-left hover:bg-slate-50" @click="tab = 'chats'; openConversation(c.wa_id)">
                                <span class="text-lg" :class="BAD.includes(c.status) ? 'text-red-500' : 'text-emerald-600'">{{ c.direction === 'in' ? '↙' : '↗' }}</span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium">{{ c.name || '+' + c.wa_id }}</span>
                                    <span class="block text-xs" :class="BAD.includes(c.status) ? 'text-red-600' : 'text-slate-500'">{{ CALL_LABEL[c.status] || c.status }}<template v-if="c.duration"> · {{ fmtDuration(c.duration) }}</template><template v-if="c.user"> · {{ c.user.username }}</template></span>
                                </span>
                                <span class="shrink-0 text-xs text-slate-400">{{ formatTime(c.created_at, { dateStyle: 'short', timeStyle: 'short' }) }}</span>
                            </button>
                            <div v-if="c.recording_status && can('calls.recordings')" class="px-3 pb-2.5 pl-11">
                                <audio v-if="playing === c.id" :src="`/api/call-recordings/${c.id}`" controls autoplay class="h-9 w-full"></audio>
                                <button v-else class="text-xs font-semibold text-brand-600 hover:underline" @click="playing = c.id">▶ Play recording</button>
                            </div>
                        </li>
                    </ul>
                    <p v-if="!calls.length" class="p-6 text-center text-sm text-slate-500">No calls yet.</p>
                </div>
                <input v-if="tab === 'chats'" v-model="search" type="search" class="input m-2 w-auto" placeholder="Search name or number" @input="onSearch" />
                <p v-if="tab === 'chats' && !convs.length" class="p-6 text-center text-sm text-slate-500">No conversations yet. Messages customers send to your WhatsApp number appear here.</p>
                <ul v-if="tab === 'chats'" class="min-h-0 flex-1 divide-y divide-slate-100 overflow-y-auto">
                    <li v-for="c in convs" :key="c.wa_id">
                        <button class="flex w-full items-start gap-3 px-3 py-2.5 text-left hover:bg-slate-50" :class="{ 'bg-brand-50': c.wa_id === current }" @click="openConversation(c.wa_id)">
                            <span class="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-200 text-sm font-bold text-slate-600">{{ titleOf(c).replace(/^\+/, '').slice(0, 1).toUpperCase() }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="flex items-baseline justify-between gap-2">
                                    <span class="truncate text-sm" :class="c.unread ? 'font-bold' : 'font-medium'">{{ titleOf(c) }}</span>
                                    <span class="shrink-0 text-xs" :class="c.unread ? 'font-semibold text-emerald-600' : 'text-slate-400'">{{ shortTime(c.last_message_at) }}</span>
                                </span>
                                <span class="flex items-center justify-between gap-2">
                                    <span class="truncate text-xs text-slate-500">{{ c.last_preview }}</span>
                                    <span v-if="c.unread" class="shrink-0 rounded-full bg-emerald-600 px-1.5 text-[11px] font-bold text-white">{{ c.unread }}</span>
                                </span>
                            </span>
                        </button>
                    </li>
                </ul>
            </section>

            <!-- one conversation -->
            <section class="flex h-[calc(100dvh-9.5rem)] min-w-0 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white" :class="{ 'max-lg:hidden': !viewing }">
                <div v-if="!conv" class="flex flex-1 items-center justify-center p-8 text-center text-sm text-slate-500">Select a conversation.</div>
                <template v-else>
                    <div class="flex items-center gap-3 border-b border-slate-100 px-3 py-2.5">
                        <button class="rounded-lg px-2 py-1 text-lg lg:hidden" aria-label="Back" @click="back">&larr;</button>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold">{{ titleOf(conv) }}</p>
                            <p class="truncate text-xs text-slate-500">
                                +{{ conv.wa_id }}<template v-if="conv.name && conv.business_name"> · {{ conv.name }}</template>
                                <Link v-if="conv.business_id && can('crm.view')" :href="`/crm?business=${conv.business_id}`" class="ml-1 text-brand-600 hover:underline">Open in CRM</Link>
                            </p>
                        </div>
                        <button v-if="can('calls.make') && conv.window_open && conv.call_permission !== 'permanent'" class="btn-outline px-3 text-xs sm:text-sm" @click="askPermission">Ask call permission</button>
                        <button v-if="can('calls.make')" class="btn bg-emerald-600 px-3 text-white hover:bg-emerald-700" :disabled="!!callState.current" @click="call">☎ Call</button>
                    </div>
                    <p class="border-b px-3 py-1.5 text-xs" :class="conv.window_open ? 'border-emerald-100 bg-emerald-50 text-emerald-800' : 'border-amber-100 bg-amber-50 text-amber-900'">
                        <template v-if="conv.window_open">Free window: normal messages can be sent free until {{ formatTime(windowUntil) }}.</template>
                        <template v-else>Free window closed (the customer has not written in the last 24 hours): only an approved template can be sent, and Meta charges for it.</template>
                    </p>
                    <div ref="thread" class="min-h-0 flex-1 overflow-y-auto bg-[#efeae2] px-3 py-3">
                        <div v-if="hasOlder" class="mb-2 text-center"><button class="rounded-full bg-white/80 px-3 py-1 text-xs font-medium text-slate-600 shadow" @click="loadOlder">Load older messages</button></div>
                        <ul class="space-y-1.5">
                            <li v-for="m in messages" :key="m.id" :class="m.direction === 'system' ? 'text-center' : m.direction === 'out' ? 'flex justify-end' : 'flex justify-start'">
                                <span v-if="m.direction === 'system'" class="inline-block rounded-full bg-white/80 px-3 py-1 text-xs text-slate-600 shadow-sm">{{ m.body }} · {{ formatTime(m.created_at, { timeStyle: 'short' }) }}</span>
                                <div v-else class="max-w-[85%] rounded-xl px-3 py-1.5 text-sm shadow-sm" :class="m.direction === 'out' ? 'bg-[#d9fdd3]' : 'bg-white'">
                                    <p v-if="m.type === 'template'" class="text-[10px] font-semibold text-emerald-700 uppercase">Template</p>
                                    <template v-if="isMedia(m)">
                                        <a v-if="m.type === 'image' || m.type === 'sticker'" :href="`/api/inbox/media/${m.id}`" target="_blank" rel="noopener"><img :src="`/api/inbox/media/${m.id}`" loading="lazy" alt="" class="mb-1 max-h-64 rounded-lg" :class="{ 'w-32': m.type === 'sticker' }" /></a>
                                        <audio v-else-if="m.type === 'audio'" controls preload="none" :src="`/api/inbox/media/${m.id}`" class="mb-1 w-60 max-w-full"></audio>
                                        <video v-else-if="m.type === 'video'" controls preload="none" :src="`/api/inbox/media/${m.id}`" class="mb-1 max-h-64 rounded-lg"></video>
                                        <a v-else :href="`/api/inbox/media/${m.id}`" class="mb-1 inline-block rounded bg-slate-100 px-2 py-1 text-xs font-medium text-brand-700 underline">Download {{ m.type }}</a>
                                    </template>
                                    <p v-if="m.body" class="break-words whitespace-pre-wrap" :class="{ 'font-semibold': m.type === 'call_permission_reply' }">{{ m.body }}</p>
                                    <p class="mt-0.5 text-right text-[11px] text-slate-500">
                                        <template v-if="m.direction === 'out' && m.user">{{ m.user.username }} · </template>{{ formatTime(m.created_at, { timeStyle: 'short' }) }}
                                        <span v-if="m.direction === 'out'" class="ml-0.5" :class="{ 'text-sky-500': m.status === 'read', 'font-bold text-red-600': m.status === 'failed' }" :title="m.status">{{ TICKS[m.status] || '' }}</span>
                                    </p>
                                    <p v-if="m.status === 'failed' && m.error" class="text-[11px] text-red-600">{{ m.error }}</p>
                                </div>
                            </li>
                        </ul>
                    </div>
                    <div v-if="can('inbox.send')" class="border-t border-slate-100 p-2">
                        <div v-if="!useTemplate" class="flex items-end gap-2">
                            <textarea v-model="text" rows="1" maxlength="4096" class="input max-h-40 min-h-[2.75rem] resize-none" placeholder="Type a message" @keydown="onKey"></textarea>
                            <button class="btn bg-emerald-600 text-white hover:bg-emerald-700" :disabled="sending || !text.trim()" @click="sendText">Send</button>
                        </div>
                        <p v-else-if="!canPaid" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                            The free 24-hour window is closed, so a message now would be a paid template. You do not have permission for paid
                            messages: wait for the customer to write, or ask an admin.
                        </p>
                        <div v-else class="space-y-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <select v-model="tplIndex" class="input min-w-0 flex-1" @change="pickTemplate">
                                    <option value="">{{ metaTemplates === null ? 'Loading templates...' : metaError || (metaTemplates.length ? '- Pick an approved template -' : 'No approved text templates (create them on the Templates page)') }}</option>
                                    <option v-for="(t, i) in metaTemplates || []" :key="t.name + t.language" :value="i">{{ t.name }} ({{ t.language }})</option>
                                </select>
                                <button class="btn bg-emerald-600 text-white hover:bg-emerald-700" :disabled="!tpl || sending" @click="sendTemplate">Send template</button>
                            </div>
                            <div v-if="tpl && tplValues.length" class="grid gap-2 sm:grid-cols-2">
                                <input v-for="(v, i) in tplValues" :key="i" v-model="tplValues[i]" class="input" :placeholder="`{{${i + 1}}}` + (tpl.params?.[i] ? ' ' + tpl.params[i] : '')" />
                            </div>
                            <p v-if="tpl" class="rounded-lg bg-slate-50 p-2 text-sm whitespace-pre-wrap text-slate-700">{{ tplPreview }}</p>
                        </div>
                        <div class="mt-1 flex items-center justify-between text-xs">
                            <span class="text-red-600">{{ sendError }}</span>
                            <button v-if="conv.window_open && canPaid" class="font-medium text-brand-600 hover:underline" @click="forceTemplate = !forceTemplate; loadTemplates()">{{ forceTemplate ? 'Write a normal message' : 'Use a template' }}</button>
                        </div>
                    </div>
                </template>
            </section>
        </div>
    </AppLayout>
</template>
