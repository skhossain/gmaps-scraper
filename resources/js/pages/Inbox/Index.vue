<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import ImageViewer from '@/components/ImageViewer.vue';
import ForwardDialog from '@/components/ForwardDialog.vue';
import NotesDialog from '@/components/NotesDialog.vue';
import TeachDialog from '@/components/TeachDialog.vue';
import { api } from '@/lib/http';
import { useAuth, formatTime, formatMessageTime } from '@/lib/auth';
import { waNumber, fillTemplate } from '@/lib/messaging';
import { on } from '@/lib/realtime';
import { startCall, callState } from '@/lib/calls';

const props = defineProps({ configured: Boolean, open: String, ad: String, users: { type: Array, default: () => [] }, aiTypes: { type: Object, default: () => ({}) }, categoryAiTypes: { type: Object, default: () => ({}) } });
const { can } = useAuth();
// Paid WhatsApp messages (templates, anything outside the free 24-hour window) need their own permission.
const canPaid = computed(() => can('whatsapp.paid'));
// A customer from an ad that we answered in time has Meta's free entry window: templates cost nothing then.
const canTemplate = computed(() => canPaid.value || !!conv.value?.entry_window_open);
// A customer marked "Not interested" gets messages and calls only from an admin or someone with that permission.
const blockedNotInterested = computed(() => conv.value?.lead_status === 'not_interested' && !can('inbox.not_interested'));

/* ---------- conversation list ---------- */
const convs = ref([]);
const search = ref('');
const showInfo = ref(false); // phone: the free-window note and the tag dropdowns are folded away to leave room for the chat
const projectFilter = ref(''); // '' = all, 'none' = chats without a project, or a project id
const projects = ref([]);
const categories = ref({});
const sources = ref({});
const statuses = ref({});
const categoryFilter = ref(''); // '' = all, 'none', or a business type key
const statusFilter = ref('');   // '' = all, 'none', or a status key
const adFilter = ref(props.ad || ''); // '' = all, 'any' = from any ad, 'unknown', or an ad's id
const ads = ref([]);
const userFilter = ref(''); // '' = anyone, or the id of the staff member who sent a message
const fromFilter = ref(''); // datetime-local values, in the browser's time zone
const toFilter = ref('');
const filtered = computed(() => !!(search.value.trim() || projectFilter.value || categoryFilter.value || statusFilter.value || adFilter.value || userFilter.value || fromFilter.value || toFilter.value));
const isoOf = (local) => (local ? new Date(local).toISOString() : '');
// The filters fold away behind one button; its badge counts the ones in use (the time range counts once).
const showFilters = ref(false);
const activeFilters = computed(() => [projectFilter, categoryFilter, statusFilter, adFilter, userFilter].filter((f) => f.value).length + (fromFilter.value || toFilter.value ? 1 : 0));
function clearFilters() {
    for (const f of [projectFilter, categoryFilter, statusFilter, adFilter, userFilter, fromFilter, toFilter]) f.value = '';
}
// What Meta says our message costs (from its delivery reports).
const PRICING = { regular: 'Charged', free_entry_point: 'Free (ad)', free_customer_service: 'Free' };
const PRICING_LINE = { regular: 'Meta is charging for your last message to this customer.', free_entry_point: 'Meta confirmed: your last message was free (ad window).', free_customer_service: 'Meta: your last message was free, but not because of an ad window.' };
const STATUS_COLORS = { most_interested: 'bg-emerald-600 text-white', interested: 'bg-emerald-100 text-emerald-800', follow_up: 'bg-amber-100 text-amber-800', demo_done: 'bg-sky-100 text-sky-800', customer: 'bg-violet-100 text-violet-800', not_interested: 'bg-red-100 text-red-700' };
watch([projectFilter, categoryFilter, statusFilter, adFilter, userFilter, fromFilter, toFilter], () => loadList());
const listTotal = ref(0); // all chats matching the search / project filter (the list itself loads 50 at a time)
let listReq = 0;
async function loadList() {
    const mine = ++listReq;
    const d = await api('GET', '/api/inbox/conversations?search=' + encodeURIComponent(search.value.trim()) + (projectFilter.value ? '&project=' + projectFilter.value : '') + (categoryFilter.value ? '&category=' + categoryFilter.value : '') + (statusFilter.value ? '&status=' + statusFilter.value : '') + (adFilter.value ? '&ad=' + adFilter.value : '') + (userFilter.value ? '&user=' + userFilter.value : '') + (fromFilter.value ? '&from=' + encodeURIComponent(isoOf(fromFilter.value)) : '') + (toFilter.value ? '&to=' + encodeURIComponent(isoOf(toFilter.value)) : '')).catch(() => null);
    if (d && mine === listReq) { convs.value = d.conversations; listTotal.value = d.total ?? d.conversations.length; }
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
        if (!conv.value.can_send && canTemplate.value) loadTemplates();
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
        return s && (s.status !== m.status || s.pricing_type !== m.pricing_type) ? { ...m, status: s.status, error: s.error, pricing_type: s.pricing_type } : m;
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
const photo = ref(null); // URL of the photo open in the viewer

/* ---------- media loads only when needed ---------- */
// Each file is a request to the server: a chat full of photos must not ask for all of them at once.
// The newest 10 load when the chat opens; an older one loads when it is scrolled near the screen. Once loaded it stays.
const RECENT_MEDIA = 10;
const LAZY_MEDIA = ['image', 'sticker', 'audio', 'video'];
const mediaShown = reactive(new Set());
const mediaReady = (m) => !LAZY_MEDIA.includes(m.type) || mediaShown.has(m.id);
watch(current, () => mediaShown.clear());
// The newest files of the chat, as the list grows at either end (opened, new message, older loaded).
watch(() => messages.value.filter(isMedia).slice(-RECENT_MEDIA).map((m) => m.id), (ids) => ids.forEach((id) => mediaShown.add(id)), { immediate: true });
/** v-near="fn": calls fn once, when the element comes within 300px of the screen (an older file, the next page of calls). */
const vNear = {
    mounted(el, { value }) {
        el._near = new IntersectionObserver((entries) => {
            if (!entries.some((e) => e.isIntersecting)) return;
            el._near.disconnect();
            value();
        }, { rootMargin: '300px 0px' });
        el._near.observe(el);
    },
    beforeUnmount(el) {
        el._near?.disconnect();
    },
};

/* ---------- reply, copy, forward ---------- */
const replying = ref(null);   // the message the next one quotes
const forwarding = ref(null); // the message being forwarded
const copiedId = ref(null);
const showNotes = ref(false);
watch(current, () => { replying.value = null; forwarding.value = null; showNotes.value = false; });
function onNotesChanged(c) {
    if (c.wa_id === current.value) conv.value = c;
    loadList();
}
const FORWARDABLE = ['text', 'template', 'button', 'interactive'];
const canForward = (m) => can('inbox.send') && (isMedia(m) || (FORWARDABLE.includes(m.type) && !!m.body));
const canReply = (m) => can('inbox.send') && !blockedNotInterested.value && !!conv.value?.can_send && !!m.wa_message_id && m.status !== 'failed';
const snippet = (m) => m.body || { image: '📷 Photo', video: '🎬 Video', audio: '🎵 Audio', document: '📄 Document', sticker: 'Sticker' }[m.type] || `[${m.type}]`;
const authorOf = (m) => (m.direction === 'out' ? 'You' : titleOf(conv.value));
/* ---------- ⭐ teach the AI an answer ---------- */
const teaching = ref(null);   // the example in the dialog
const aiQuestion = ref(null); // a question the AI could not answer in this chat lately
const teachOffer = ref(null); // our message that may answer it
const chatTypes = () => conv.value?.ai_business || props.categoryAiTypes[conv.value?.category] || null;
const canTeach = (m) => can('ai.teach') && m.direction === 'out' && !!m.user && !!m.body;
/** The customer's messages right before ours: what our message answered. */
function askedBefore(m) {
    const i = messages.value.findIndex((x) => x.id === m.id);
    const asked = [];
    for (let j = i - 1; j >= 0 && messages.value[j].direction !== 'out'; j--) {
        const x = messages.value[j];
        if (x.direction === 'in' && (x.body || x.media_text)) asked.unshift(x.body || x.media_text);
    }
    return asked.join('\n');
}
function teachFrom(m) {
    teaching.value = { question: askedBefore(m), answer: m.body, types: chatTypes(), wa_id: current.value };
}
function teachOffered() {
    teaching.value = { question: aiQuestion.value.topic, answer: teachOffer.value.body, types: aiQuestion.value.types || chatTypes(), wa_id: current.value, question_id: aiQuestion.value.id };
}
function taught(example) {
    if (teaching.value?.question_id) aiQuestion.value = null;
    teaching.value = null;
    teachOffer.value = null;
}
watch(current, async (wa) => {
    aiQuestion.value = null;
    teachOffer.value = null;
    if (!wa || !can('ai.teach')) return;
    const d = await api('GET', `/api/inbox/${wa}/ai-question`).catch(() => null);
    if (current.value === wa) aiQuestion.value = d?.question || null;
}, { immediate: true });

function startReply(m) {
    replying.value = m;
    forceTemplate.value = false; // a template cannot quote a message
    nextTick(() => field.value?.focus());
}
async function copyMessage(m) {
    await copyText(m.body, '');
    copiedId.value = m.id;
    setTimeout(() => { if (copiedId.value === m.id) copiedId.value = null; }, 1500);
}
function showQuoted(id) {
    const el = thread.value?.querySelector(`[data-message="${id}"]`);
    if (!el) return;
    el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    el.animate([{ backgroundColor: 'rgb(16 185 129 / 0.25)' }, { backgroundColor: 'transparent' }], 1500);
}
function onForwarded(d) {
    if (d.message.wa_id === current.value) { conv.value = d.conversation; appendMessage(d.message); }
    loadList();
}

/* ---------- sending ---------- */
const text = ref('');
const sending = ref(false);
const sendError = ref('');
const forceTemplate = ref(false);
const useTemplate = computed(() => !conv.value?.can_send || forceTemplate.value);
watch(useTemplate, (v) => v && conv.value && canTemplate.value && loadTemplates());

function appendMessage(m) {
    if (!messages.value.some((x) => x.id === m.id)) messages.value.push(m);
    nextTick(scrollDown);
}
const file = ref(null);          // a photo / document / audio / video waiting to be sent (the text becomes its caption)
const fileInput = ref(null);
const field = ref(null);         // the message box
const expanded = ref(false);     // taller message box (the drag handle does not work on a phone)
const fmtSize = (n) => (n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB');
const LIMITS = { image: 5, video: 16, audio: 16, document: 16 }; // MB, WhatsApp's own limits (documents allow more, this app 16)
function kindOf(f) {
    if (['image/jpeg', 'image/png'].includes(f.type)) return 'image';
    if (['video/mp4', 'video/3gpp'].includes(f.type)) return 'video';
    if (/^audio\//.test(f.type)) return 'audio';
    return /^(image|video)\//.test(f.type) ? null : 'document';
}
function setFile(f) {
    sendError.value = '';
    if (!f) return;
    const kind = kindOf(f);
    if (!kind) return (sendError.value = 'WhatsApp accepts photos as JPG or PNG and videos as MP4. Send other files as a document.');
    if (f.size > LIMITS[kind] * 1048576) return (sendError.value = `${kind[0].toUpperCase() + kind.slice(1)} files can be at most ${LIMITS[kind]} MB.`);
    file.value = f;
    isVoice.value = false;
}
/* ---------- voice message: record, listen, send ---------- */
const isVoice = ref(false);      // the waiting file is a recording (the server converts it to a WhatsApp voice note)
const rec = reactive({ on: false, secs: 0 });
const voiceUrl = computed(() => (isVoice.value && file.value ? URL.createObjectURL(file.value) : ''));
let recorder = null, recStream = null, recTimer = null, recChunks = [], recCancel = false;
async function startRecording() {
    sendError.value = '';
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') return (sendError.value = 'This browser cannot record audio (it needs https).');
    try {
        recStream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
    } catch {
        return (sendError.value = 'Microphone is blocked. Allow the microphone for this site in the browser settings.');
    }
    const type = ['audio/ogg;codecs=opus', 'audio/mp4', 'audio/webm;codecs=opus', 'audio/webm'].find((t) => MediaRecorder.isTypeSupported(t));
    recorder = new MediaRecorder(recStream, type ? { mimeType: type } : undefined);
    recChunks = []; recCancel = false;
    recorder.ondataavailable = (e) => e.data.size && recChunks.push(e.data);
    recorder.onstop = () => {
        clearInterval(recTimer);
        recStream?.getTracks().forEach((t) => t.stop());
        rec.on = false;
        if (recCancel || !recChunks.length) return;
        const mime = recorder.mimeType || 'audio/webm';
        const blob = new Blob(recChunks, { type: mime });
        if (blob.size > LIMITS.audio * 1048576) return (sendError.value = 'The recording is too long (16 MB at most).');
        file.value = new File([blob], 'voice-message.' + (mime.includes('ogg') ? 'ogg' : mime.includes('mp4') ? 'm4a' : 'webm'), { type: mime });
        isVoice.value = true;
    };
    recorder.start();
    rec.on = true; rec.secs = 0;
    recTimer = setInterval(() => { if (++rec.secs >= 600) stopRecording(); }, 1000); // 10 minutes at most
}
function stopRecording() { if (recorder?.state === 'recording') recorder.stop(); }
function cancelRecording() { recCancel = true; stopRecording(); }
const mmss = (n) => `${Math.floor(n / 60)}:${String(n % 60).padStart(2, '0')}`;
onBeforeUnmount(() => { recCancel = true; stopRecording(); });

/* ---------- voice typing: speak and the words appear in the message box (Chrome / Edge / Android) ---------- */
const SR = typeof window !== 'undefined' ? window.SpeechRecognition || window.webkitSpeechRecognition : null;
const dictating = ref(false);
const dictLang = ref((typeof localStorage !== 'undefined' && localStorage.getItem('inbox.dictLang')) || 'bn-BD');
let recog = null;
function toggleDictation() {
    if (dictating.value) return recog?.stop();
    sendError.value = '';
    recog = new SR();
    recog.lang = dictLang.value;
    recog.continuous = true;
    recog.interimResults = false;
    recog.onresult = (e) => {
        for (let i = e.resultIndex; i < e.results.length; i++) {
            if (e.results[i].isFinal) text.value += (text.value && !/\s$/.test(text.value) ? ' ' : '') + e.results[i][0].transcript.trim();
        }
    };
    recog.onerror = (e) => { if (e.error === 'not-allowed') sendError.value = 'Microphone is blocked. Allow it for this site.'; else if (e.error === 'network') sendError.value = 'Voice typing needs an internet connection.'; };
    recog.onend = () => { dictating.value = false; };
    recog.start();
    dictating.value = true;
}
function switchDictLang() {
    dictLang.value = dictLang.value === 'bn-BD' ? 'en-US' : 'bn-BD';
    localStorage.setItem('inbox.dictLang', dictLang.value);
    if (dictating.value) { recog?.stop(); }
}
const onPick = (e) => { setFile(e.target.files?.[0]); e.target.value = ''; };
const onPaste = (e) => { const f = [...(e.clipboardData?.files || [])][0]; if (f) { e.preventDefault(); setFile(f); } };
/** WhatsApp text formatting: *bold* _italic_ ~strike~ ```mono```. Wraps the selection (or just puts the marks in). */
function wrap(mark) {
    const el = field.value;
    if (!el) return;
    const [s, e] = [el.selectionStart, el.selectionEnd];
    const sel = text.value.slice(s, e);
    text.value = text.value.slice(0, s) + mark + sel + mark + text.value.slice(e);
    nextTick(() => { el.focus(); el.setSelectionRange(s + mark.length, s + mark.length + sel.length); });
}
async function sendText() {
    const body = text.value.trim();
    if ((!body && !file.value) || !current.value) return;
    sending.value = true;
    sendError.value = '';
    try {
        const quoted = replying.value?.id;
        let payload = { text: body, reply_to: quoted };
        if (file.value) {
            payload = new FormData();
            payload.append('file', file.value);
            if (body) payload.append('text', body);
            if (isVoice.value) payload.append('voice', '1');
            if (quoted) payload.append('reply_to', quoted);
        }
        const d = await api('POST', `/api/inbox/${current.value}/messages`, payload);
        text.value = '';
        file.value = null;
        isVoice.value = false;
        replying.value = null;
        conv.value = d.conversation;
        appendMessage(d.message);
        if (aiQuestion.value && d.message?.body) teachOffer.value = d.message;
        loadList();
    } catch (e) {
        sendError.value = e.message;
    } finally {
        sending.value = false;
    }
}

/* ---------- project / business type of this chat ---------- */
/* Tap the name to copy it. Tap the number: copied on a computer; on a phone a small menu offers copy / phone call / WhatsApp. */
const copied = ref('');
const numberMenu = ref(false);
async function copyText(text, label) {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        const t = document.createElement('textarea');
        t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
        document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove();
    }
    copied.value = label;
    setTimeout(() => { if (copied.value === label) copied.value = ''; }, 1500);
}
const numberBox = ref(null);
function closeMenu(e) { if (numberMenu.value && !numberBox.value?.contains(e.target)) numberMenu.value = false; }
onMounted(() => document.addEventListener('pointerdown', closeMenu));
onBeforeUnmount(() => document.removeEventListener('pointerdown', closeMenu));
watch(() => conv.value?.wa_id, () => { numberMenu.value = false; }); // switching chats closes it
function tapNumber() {
    if (window.matchMedia('(pointer: coarse)').matches) numberMenu.value = !numberMenu.value;
    else copyText('+' + conv.value.wa_id, 'Number copied');
}
async function setEntryWindow(enabled) {
    if (enabled && !confirm('Open the free ad window for this customer? It runs 7 days from their FIRST message. Only do this if you are sure they came from a Click-to-WhatsApp ad.')) return;
    try {
        conv.value = (await api('POST', `/api/inbox/${current.value}/entry-window`, { enabled })).conversation;
        loadList();
    } catch (e) {
        alert(e.message);
    }
}
async function saveStatus(status) {
    try {
        conv.value = (await api('PUT', `/api/inbox/${current.value}/status`, { status })).conversation;
        loadList();
    } catch (e) {
        sendError.value = e.message;
    }
}
async function saveTag(patch) {
    try {
        const d = await api('PUT', `/api/inbox/${current.value}/tag`, { project_id: conv.value.project_id || null, category: conv.value.category || null, source: conv.value.source || null, ...patch });
        conv.value = d.conversation;
        loadList();
    } catch (e) {
        sendError.value = e.message;
    }
}

/* ---------- quick templates: pick one, see it with the customer's name filled in, send ---------- */
const quick = reactive({ templates: [], settings: {} });
const quickOpen = ref(false);
const quickPick = ref(null);
const customer = computed(() => conv.value?.business_name || conv.value?.name || 'Sir/Madam');
const forThisChat = (t) => !t.project_id || t.project_id === conv.value?.project_id;
const quickGroups = computed(() => {
    const c = conv.value?.category;
    const mine = quick.templates.filter((t) => c && t.category === c && forThisChat(t));
    const general = quick.templates.filter((t) => !t.category && forThisChat(t));
    const rest = quick.templates.filter((t) => !mine.includes(t) && !general.includes(t));
    return [[c ? `For ${categories.value[c] || c}` : '', mine], ['General', general], ['Other types', rest]].filter(([, l]) => l.length);
});
const quickText = computed(() => (quickPick.value ? fillTemplate(quickPick.value.body, { name: customer.value, phone: '+' + conv.value.wa_id, company: quick.settings.company || '', contact: quick.settings.contact || '' }) : ''));
const quickMissing = computed(() => [...new Set(quickText.value.match(/\{\w+\}/g) || [])]);
function closeQuick() { quickOpen.value = false; quickPick.value = null; }
function quickEdit() {
    text.value = quickText.value;
    closeQuick();
    nextTick(() => field.value?.focus());
}
async function quickSend() {
    sending.value = true;
    sendError.value = '';
    try {
        const d = await api('POST', `/api/inbox/${current.value}/messages`, { text: quickText.value });
        conv.value = d.conversation;
        appendMessage(d.message);
        closeQuick();
        loadList();
    } catch (e) {
        sendError.value = e.message;
    } finally {
        sending.value = false;
    }
}

/* ---------- deleting (this CRM only: WhatsApp cannot take a message back from the customer's phone) ---------- */
async function deleteMessage(m) {
    if (!confirm('Delete this message from the CRM inbox?\n\nThe customer still has it on their WhatsApp: it cannot be taken back from their phone.')) return;
    try {
        const d = await api('DELETE', `/api/inbox/messages/${m.id}`);
        messages.value = messages.value.filter((x) => x.id !== m.id);
        if (d.conversation) conv.value = d.conversation;
        loadList();
    } catch (e) {
        sendError.value = e.message;
    }
}
function onDeleted(d) {
    if (d.waId === current.value) {
        messages.value = messages.value.filter((x) => x.id !== d.id);
        if (d.conversation) conv.value = d.conversation;
    }
    reloadListSoon();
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
    if (d.waId === current.value && d.conversation) conv.value = d.conversation; // also a change of status, tag or notes
    if (d.waId === current.value && d.message) {
        if (!messages.value.some((x) => x.id === d.message.id)) {
            const stick = atBottom();
            messages.value.push(d.message);
            if (stick || d.message.direction !== 'in') nextTick(scrollDown);
        }
        if (d.message.direction === 'in' && !document.hidden) markRead();
    }
    reloadListSoon();
    if (d.message?.type === 'call' && tab.value === 'calls') loadCalls(true);
}
function onStatus(d) {
    if (d.waId !== current.value) return;
    messages.value = messages.value.map((m) => (m.id === d.id ? { ...m, status: d.status, error: d.error, pricing_type: d.pricing_type } : m));
}
const onVisible = () => { if (!document.hidden) { loadList(); refreshThread(); } };
// The Android app's back button asks the page first: an open chat returns to the chat list.
// An open photo is closed by the app's ordinary "go back", so it is left to that.
const appBack = () => {
    if (forwarding.value) { forwarding.value = null; return true; }
    if (showNotes.value) { showNotes.value = false; return true; }
    if (photo.value || !viewing.value) return false;
    back();
    return true;
};
onMounted(() => {
    window.__crmBack = appBack;
    loadList();
    api('GET', '/api/projects').then((d) => { projects.value = d.projects.filter((p) => p.active); categories.value = d.categories; sources.value = d.sources || {}; statuses.value = d.statuses || {}; ads.value = d.ads || []; }).catch(() => {});
    api('GET', '/api/templates').then((d) => { quick.templates = d.templates; Object.assign(quick.settings, d.settings || {}); }).catch(() => {});
    if (props.open) openConversation(props.open);
    offs.push(on('inbox', 'wa.message', onMessage), on('inbox', 'wa.status', onStatus), on('inbox', 'wa.deleted', onDeleted));
    listTimer = setInterval(() => { if (!document.hidden) { loadList(); refreshThread(); } }, 60000);
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    delete window.__crmBack;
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
const playError = ref(''); // why the open recording would not play (the server's message, or the HTTP status)
watch(playing, () => (playError.value = ''));
async function onPlayError(id) {
    const res = await fetch(`/api/call-recordings/${id}`, { headers: { Accept: 'application/json', Range: 'bytes=1-1' } }).catch(() => null);
    if (!res) return (playError.value = 'Could not reach the server.');
    if (res.ok) return (playError.value = 'The file downloaded, but this browser cannot play it (it may be empty or damaged).');
    const body = await res.json().catch(() => null);
    playError.value = (body?.message || 'The server answered with an error') + ` (HTTP ${res.status})`;
}
// 10 calls at first; the next 10 load as the list is scrolled to its end.
const CALLS_PAGE = 10;
const callsTotal = ref(0);
const moreCalls = ref(false);
let loadingCalls = false;
/** The newest calls. keep: as many as are already shown (a call came in), else the first page (the tab was opened). */
async function loadCalls(keep = false) {
    const limit = keep ? Math.min(200, Math.max(CALLS_PAGE, calls.value.length)) : CALLS_PAGE;
    const d = await api('GET', `/api/calls?limit=${limit}`).catch(() => null);
    if (!d) return;
    calls.value = d.calls;
    callsTotal.value = d.total;
    moreCalls.value = d.calls.length >= limit;
}
async function loadMoreCalls() {
    if (loadingCalls || !moreCalls.value || !calls.value.length) return;
    loadingCalls = true;
    try {
        const d = await api('GET', `/api/calls?limit=${CALLS_PAGE}&before=${calls.value[calls.value.length - 1].id}`);
        calls.value.push(...d.calls.filter((c) => !calls.value.some((x) => x.id === c.id)));
        callsTotal.value = d.total;
        moreCalls.value = d.calls.length >= CALLS_PAGE;
    } catch {
        moreCalls.value = false;
    } finally {
        loadingCalls = false;
    }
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
        <!-- grid-cols-1 = minmax(0,1fr): without it a long one-line preview widens the whole page on a phone -->
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(300px,1fr)_2fr]">
            <!-- conversations -->
            <section class="flex h-[calc(100dvh-9.5rem)] min-w-0 flex-col rounded-xl border border-slate-200 bg-white" :class="{ 'max-lg:hidden': viewing }">
                <div class="flex items-center gap-1 border-b border-slate-100 p-2">
                    <button v-for="t in ['chats', 'calls']" :key="t" class="flex-1 rounded-lg px-3 py-2 text-sm font-semibold capitalize" :class="tab === t ? 'bg-brand-50 text-brand-700' : 'text-slate-600 hover:bg-slate-50'" @click="tab = t">{{ t }} <span class="ml-0.5 rounded-full px-1.5 py-0.5 text-[11px] font-bold tabular-nums" :class="tab === t ? 'bg-brand-100' : 'bg-slate-100'">{{ t === 'chats' ? listTotal : callsTotal }}</span></button>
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
                            <p v-if="c.recording_status === 'failed' && can('calls.recordings')" class="px-3 pb-2.5 pl-11 text-xs text-slate-400">Recording could not be saved.</p>
                            <div v-else-if="c.recording_status && can('calls.recordings')" class="px-3 pb-2.5 pl-11">
                                <template v-if="playing === c.id">
                                    <audio :src="`/api/call-recordings/${c.id}`" controls autoplay class="h-9 w-full" @error="onPlayError(c.id)"></audio>
                                    <p v-if="playError" class="mt-1 text-xs text-red-600">Recording cannot be played: {{ playError }}</p>
                                </template>
                                <button v-else class="text-xs font-semibold text-brand-600 hover:underline" @click="playing = c.id">▶ Play recording</button>
                            </div>
                        </li>
                    </ul>
                    <!-- Keyed by the count so it is put back after each page: if the end is still on screen, the next page loads too. -->
                    <p v-if="moreCalls" :key="calls.length" v-near="loadMoreCalls" class="p-3 text-center text-xs text-slate-400">Loading more calls...</p>
                    <p v-if="!calls.length" class="p-6 text-center text-sm text-slate-500">No calls yet.</p>
                </div>
                <div v-if="tab === 'chats'" class="flex flex-col gap-2 p-2">
                    <div class="flex gap-2">
                        <input v-model="search" type="search" class="input min-w-0 flex-1" placeholder="Search name, number or message" @input="onSearch" />
                        <button type="button" class="btn-outline relative shrink-0 px-3 text-sm" :class="{ 'border-brand-600 text-brand-700': showFilters || activeFilters }" :aria-expanded="showFilters" @click="showFilters = !showFilters">
                            Filters<span v-if="activeFilters" class="ml-1.5 rounded-full bg-brand-600 px-1.5 text-[11px] font-semibold text-white">{{ activeFilters }}</span>
                        </button>
                    </div>
                    <div v-if="showFilters" class="grid grid-cols-2 gap-1.5 rounded-lg border border-slate-200 bg-slate-50 p-2 text-xs">
                        <select v-if="projects.length" v-model="projectFilter" class="input min-w-0 px-1 py-1 text-xs" title="Show one project's chats">
                            <option value="">All projects</option><option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option><option value="none">No project</option>
                        </select>
                        <select v-model="categoryFilter" class="input min-w-0 px-1 py-1 text-xs" title="Show one business type">
                            <option value="">All types</option><option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option><option value="none">No type</option>
                        </select>
                        <select v-model="statusFilter" class="input min-w-0 px-1 py-1 text-xs" title="Show customers with one status">
                            <option value="">All statuses</option><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option><option value="none">No status</option>
                        </select>
                        <select v-if="users.length" v-model="userFilter" class="input min-w-0 px-1 py-1 text-xs" title="Show chats where this team member sent a message">
                            <option value="">Any team member</option><option v-for="u in users" :key="u.id" :value="String(u.id)">Sent by {{ u.username }}</option>
                        </select>
                        <select v-model="adFilter" class="input col-span-2 min-w-0 px-1 py-1 text-xs" title="Show customers who came from an ad">
                            <option value="">All customers (ad or not)</option><option value="any">From any ad</option>
                            <option v-for="a in ads" :key="a.id" :value="String(a.id)">Ad: {{ a.headline || a.source_id }} ({{ String(a.source_id).slice(-6) }})</option>
                            <option value="unknown">Ad not known (marked by hand)</option>
                        </select>
                        <label class="flex min-w-0 flex-col gap-0.5 text-[11px] text-slate-500">From<input v-model="fromFilter" type="datetime-local" class="input min-w-0 px-1 py-1 text-xs" title="Chats with a message from this time" /></label>
                        <label class="flex min-w-0 flex-col gap-0.5 text-[11px] text-slate-500">To<input v-model="toFilter" type="datetime-local" class="input min-w-0 px-1 py-1 text-xs" title="Chats with a message up to this time" /></label>
                        <button v-if="activeFilters" type="button" class="col-span-2 justify-self-end text-xs font-medium text-brand-600 hover:underline" @click="clearFilters">Clear all filters</button>
                    </div>
                </div>
                <p v-if="tab === 'chats' && !convs.length" class="p-6 text-center text-sm text-slate-500">{{ filtered ? 'No chats match this search or filter.' : 'No conversations yet. Messages customers send to your WhatsApp number appear here.' }}</p>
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
                                <span v-if="c.lead_status || c.project_name || c.category || c.notes_count" class="mt-0.5 flex flex-wrap gap-1 text-[10px] font-semibold">
                                    <span v-if="c.lead_status" class="rounded-full px-1.5" :class="STATUS_COLORS[c.lead_status] || 'bg-slate-100 text-slate-600'">{{ statuses[c.lead_status] || c.lead_status }}</span>
                                    <span v-if="c.project_name" class="rounded-full bg-slate-100 px-1.5 text-slate-600">{{ c.project_name }}</span>
                                    <span v-if="c.category" class="rounded-full bg-brand-50 px-1.5 text-brand-700">{{ categories[c.category] || c.category }}</span>
                                    <span v-if="c.notes_count" class="rounded-full bg-amber-100 px-1.5 text-amber-800" title="Has notes">📝 {{ c.notes_count }}</span>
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
                        <div ref="numberBox" class="relative min-w-0 flex-1">
                            <p class="cursor-pointer font-semibold break-words [overflow-wrap:anywhere] hover:text-brand-700" title="Tap to copy the name" @click="copyText(titleOf(conv), 'Name copied')">{{ titleOf(conv) }}</p>
                            <p class="text-xs break-words text-slate-500">
                                <button class="hover:text-brand-700 hover:underline" title="Tap for number options" @click="tapNumber">+{{ conv.wa_id }}</button><template v-if="conv.name && conv.business_name"> · {{ conv.name }}</template>
                                <Link v-if="conv.business_id && can('crm.view')" :href="`/crm?business=${conv.business_id}`" class="ml-1 text-brand-600 hover:underline">Open in CRM</Link>
                                <span v-if="copied" class="ml-1 rounded bg-emerald-100 px-1.5 py-0.5 font-medium text-emerald-800">{{ copied }} ✓</span>
                            </p>
                            <div v-if="numberMenu" class="absolute left-0 z-20 mt-1 w-52 rounded-lg border border-slate-200 bg-white py-1 text-sm shadow-lg" @click="numberMenu = false">
                                <button class="block w-full px-3 py-2 text-left hover:bg-slate-50" @click="copyText('+' + conv.wa_id, 'Number copied')">📋 Copy number</button>
                                <a :href="`tel:+${conv.wa_id}`" class="block px-3 py-2 hover:bg-slate-50">📞 Phone call / SIP app</a>
                                <a :href="`https://wa.me/${conv.wa_id}`" target="_blank" rel="noopener" class="block px-3 py-2 hover:bg-slate-50">💬 Open in WhatsApp</a>
                            </div>
                        </div>
                        <button class="btn-outline shrink-0 px-3 text-xs sm:text-sm" title="Notes about this customer (only your team sees them)" aria-label="Notes" @click="showNotes = true">📝<span class="max-sm:hidden"> Notes</span><span v-if="conv.notes_count" class="ml-1 rounded-full bg-amber-500 px-1.5 text-[10px] font-bold text-white">{{ conv.notes_count }}</span></button>
                        <button v-if="can('calls.make') && !blockedNotInterested && conv.can_send && conv.call_permission !== 'permanent'" class="btn-outline shrink-0 px-3 text-xs sm:text-sm" title="Ask the customer's permission to call them on WhatsApp" aria-label="Ask call permission" @click="askPermission"><span class="sm:hidden">🔔</span><span class="max-sm:hidden">Ask call permission</span></button>
                        <button v-if="can('calls.make') && !blockedNotInterested" class="btn bg-emerald-600 px-3 text-white hover:bg-emerald-700" :disabled="!!callState.current" @click="call">☎ Call</button>
                    </div>
                    <button class="flex w-full items-center justify-between gap-2 border-b px-3 py-1.5 text-left text-xs lg:hidden" :class="conv.window_open || conv.entry_window_open ? 'border-emerald-100 bg-emerald-50 text-emerald-800' : 'border-amber-100 bg-amber-50 text-amber-900'" @click="showInfo = !showInfo">
                        <span class="truncate">{{ conv.window_open ? 'Window open until ' + formatTime(windowUntil, { dateStyle: 'short', timeStyle: 'short' }) : conv.entry_window_open ? 'Ad customer window until ' + formatTime(conv.entry_window_until, { dateStyle: 'short', timeStyle: 'short' }) : 'Free window closed' }}<template v-if="conv.lead_status || conv.project_name || conv.category"> · {{ [statuses[conv.lead_status] || conv.lead_status, conv.project_name, categories[conv.category] || conv.category].filter(Boolean).join(' · ') }}</template></span>
                        <span class="shrink-0 font-semibold">{{ showInfo ? 'Hide ▴' : 'Details ▾' }}</span>
                    </button>
                    <p class="border-b px-3 py-1.5 text-xs" :class="[{ 'max-lg:hidden': !showInfo }, conv.window_open || conv.entry_window_open ? 'border-emerald-100 bg-emerald-50 text-emerald-800' : 'border-amber-100 bg-amber-50 text-amber-900']">
                        <template v-if="conv.window_open">Normal messages can be sent until {{ formatTime(windowUntil) }}.<template v-if="conv.entry_window_open"> Templates are also free until {{ formatTime(conv.entry_window_until) }} (ad customer).</template></template>
                        <template v-else-if="conv.entry_window_open">Normal window closed, but this customer came from an ad and we replied in time: the ad customer window is open until {{ formatTime(conv.entry_window_until) }}. You can send any message. Meta may reject a normal message after 24 hours (it shows as failed); an approved template still goes.</template>
                        <template v-else>Free window closed (the customer has not written in the last 24 hours): only an approved template can be sent, and Meta charges for it.</template>
                    </p>
                    <p v-if="PRICING_LINE[conv.meta_pricing]" class="border-b px-3 py-1 text-xs" :class="conv.meta_pricing === 'regular' ? 'border-amber-100 bg-amber-50 font-semibold text-amber-900' : 'border-emerald-100 bg-emerald-50 text-emerald-800'">
                        {{ PRICING_LINE[conv.meta_pricing] }}<template v-if="conv.entry_denied"> The 7-day ad window was closed in the app.</template>
                    </p>
                    <div v-if="can('inbox.tag') || can('inbox.ad_window') || conv.lead_status || conv.project_name || conv.category || conv.ad_headline" class="flex flex-wrap items-center gap-2 border-b border-slate-100 px-3 py-1.5 text-xs" :class="{ 'max-lg:hidden': !showInfo }">
                        <template v-if="can('inbox.tag')">
                            <select class="input w-auto py-1 text-xs font-semibold" :value="conv.lead_status || ''" title="Customer status" @change="saveStatus($event.target.value || null)">
                                <option value="">No status</option><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <select v-if="projects.length" class="input w-auto py-1 text-xs" :value="conv.project_id || ''" title="Project" @change="saveTag({ project_id: $event.target.value || null })">
                                <option value="">No project</option><option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                            <select class="input w-auto py-1 text-xs" :value="conv.category || ''" title="Business type" @change="saveTag({ category: $event.target.value || null })">
                                <option value="">No business type</option><option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <select class="input w-auto py-1 text-xs" :value="conv.source || ''" title="Where the customer came from" @change="saveTag({ source: $event.target.value || null })">
                                <option value="">Source unknown</option><option v-for="(label, key) in sources" :key="key" :value="key">{{ label }}</option>
                            </select>
</template>
                        <template v-else>
                            <span v-if="conv.lead_status" class="rounded-full px-2 py-0.5 font-semibold" :class="STATUS_COLORS[conv.lead_status]">{{ statuses[conv.lead_status] || conv.lead_status }}</span>
                            <span v-if="conv.project_name" class="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-600">{{ conv.project_name }}</span>
                            <span v-if="conv.category" class="rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">{{ categories[conv.category] || conv.category }}</span>
                        </template>
                        <button v-if="can('inbox.ad_window') && !conv.entry_window_open" class="btn-outline px-2 py-1 text-xs" title="Customer came from an ad but the app did not detect it: open the free 7-day window, counted from their first message" @click="setEntryWindow(true)">Mark as ad customer</button>
                        <button v-else-if="can('inbox.ad_window')" class="btn-outline px-2 py-1 text-xs" title="Remove the free ad window from this chat" @click="setEntryWindow(false)">Remove ad window</button>
                                                <span class="min-w-0 truncate text-slate-500" :title="conv.ad_headline || ''">
                            {{ conv.tag_manual ? 'Set by hand' : conv.source === 'ad' ? 'Set automatically from the ad' : '' }}<template v-if="conv.ad_headline"> · {{ conv.ad_headline }}</template>
                        </span>
                    </div>
                    <div ref="thread" class="min-h-0 flex-1 overflow-y-auto bg-[#efeae2] px-3 py-3">
                        <div v-if="hasOlder" class="mb-2 text-center"><button class="rounded-full bg-white/80 px-3 py-1 text-xs font-medium text-slate-600 shadow" @click="loadOlder">Load older messages</button></div>
                        <ul class="space-y-1.5">
                            <li v-for="m in messages" :key="m.id" :data-message="m.id" class="rounded-lg" :class="m.direction === 'system' ? 'text-center' : m.direction === 'out' ? 'flex justify-end' : 'flex justify-start'">
                                <span v-if="m.direction === 'system'" class="inline-block rounded-full bg-white/80 px-3 py-1 text-xs text-slate-600 shadow-sm">{{ m.body }} · {{ formatMessageTime(m.created_at) }}</span>
                                <div v-else class="max-w-[85%] min-w-0 rounded-xl px-3 py-1.5 text-sm shadow-sm" :class="m.direction === 'out' ? 'bg-[#d9fdd3]' : 'bg-white'">
                                    <p v-if="m.type === 'template'" class="text-[10px] font-semibold text-emerald-700 uppercase">Template</p>
                                    <p v-if="m.forwarded" class="text-[11px] text-slate-500 italic">↪ Forwarded</p>
                                    <button v-if="m.reply_to" type="button" class="mb-1 block w-full rounded-md border-l-4 border-emerald-600 bg-black/5 px-2 py-1 text-left text-xs" title="Show this message" @click="showQuoted(m.reply_to.id)">
                                        <span class="block font-semibold text-emerald-700">{{ authorOf(m.reply_to) }}</span>
                                        <span class="line-clamp-2 [overflow-wrap:anywhere] text-slate-600">{{ snippet(m.reply_to) }}</span>
                                    </button>
                                    <template v-if="isMedia(m)">
                                        <div v-if="!mediaReady(m)" v-near="() => mediaShown.add(m.id)" class="mb-1 flex h-32 w-48 max-w-full items-center justify-center rounded-lg bg-black/5 text-xs text-slate-500">{{ snippet({ type: m.type }) }}</div>
                                        <button v-else-if="m.type === 'image' || m.type === 'sticker'" type="button" class="block cursor-zoom-in" title="View photo" @click="photo = `/api/inbox/media/${m.id}`"><img :src="`/api/inbox/media/${m.id}`" loading="lazy" alt="" class="mb-1 max-h-64 rounded-lg" :class="{ 'w-32': m.type === 'sticker' }" /></button>
                                        <audio v-else-if="m.type === 'audio'" controls preload="none" :src="`/api/inbox/media/${m.id}`" class="mb-1 w-60 max-w-full"></audio>
                                        <video v-else-if="m.type === 'video'" controls preload="none" :src="`/api/inbox/media/${m.id}`" class="mb-1 max-h-64 rounded-lg"></video>
                                        <a v-else :href="`/api/inbox/media/${m.id}`" class="mb-1 inline-block rounded bg-slate-100 px-2 py-1 text-xs font-medium text-brand-700 underline">Download {{ m.type }}</a>
                                        <p v-if="m.media_text" class="mb-1 rounded bg-black/5 px-2 py-1 text-xs [overflow-wrap:anywhere] whitespace-pre-wrap text-slate-600" :title="m.type === 'audio' ? 'Transcript by AI' : 'Description by AI'">🤖 {{ m.media_text }}</p>
                                    </template>
                                    <p v-if="m.body" class="[overflow-wrap:anywhere] whitespace-pre-wrap" :class="{ 'font-semibold': m.type === 'call_permission_reply' }">{{ m.body }}</p>
                                    <!-- Delete sits at the far end, away from Copy, so it is not tapped by mistake. -->
                                    <div class="mt-1 flex flex-wrap items-center justify-end gap-x-3 text-[11px] text-slate-500">
                                        <span class="mr-auto flex items-center gap-1">
                                            <button v-if="canReply(m)" type="button" class="rounded px-1.5 py-1 hover:bg-black/5 hover:text-brand-700" title="Reply to this message" @click="startReply(m)">↩ Reply</button>
                                            <button v-if="m.body" type="button" class="rounded px-1.5 py-1 hover:bg-black/5 hover:text-brand-700" title="Copy the text" @click="copyMessage(m)">{{ copiedId === m.id ? '✓ Copied' : '⧉ Copy' }}</button>
                                            <button v-if="canForward(m)" type="button" class="rounded px-1.5 py-1 hover:bg-black/5 hover:text-brand-700" title="Forward to another chat" @click="forwarding = m">↪ Forward</button>
                                            <button v-if="canTeach(m)" type="button" class="rounded px-1.5 py-1 hover:bg-black/5 hover:text-amber-600" title="Teach the AI to answer like this" @click="teachFrom(m)">⭐ Teach AI</button>
                                        </span>
                                        <span>
                                            <template v-if="m.direction === 'out' && m.user">{{ m.user.username }} · </template><template v-else-if="m.direction === 'out' && m.ai">AI · </template>{{ formatMessageTime(m.created_at) }}
                                            <span v-if="m.direction === 'out' && PRICING[m.pricing_type]" :class="m.pricing_type === 'regular' ? 'font-semibold text-amber-700' : 'text-emerald-700'">· {{ PRICING[m.pricing_type] }}</span>
                                            <span v-if="m.direction === 'out'" class="ml-0.5" :class="{ 'text-sky-500': m.status === 'read', 'font-bold text-red-600': m.status === 'failed' }" :title="m.status">{{ TICKS[m.status] || '' }}</span>
                                        </span>
                                        <button v-if="can('inbox.delete')" type="button" class="rounded px-1.5 py-1 text-slate-400 hover:text-red-600" title="Delete from this CRM inbox (the customer keeps it)" @click="deleteMessage(m)">🗑</button>
                                    </div>
                                    <p v-if="m.status === 'failed' && m.error" class="text-[11px] text-red-600">{{ m.error }}</p>
                                </div>
                            </li>
                        </ul>
                    </div>
                    <p v-if="can('inbox.send') && blockedNotInterested" class="border-t border-slate-100 bg-red-50 p-3 text-center text-sm text-red-700">This customer is marked "Not interested". Only an admin or someone with permission can message or call them.</p>
                    <div v-else-if="can('inbox.send')" class="border-t border-slate-100 p-2">
                        <div v-if="teachOffer && aiQuestion" class="mb-2 flex flex-wrap items-center gap-2 rounded-lg bg-amber-50 px-3 py-1.5 text-sm text-amber-900">
                            <span class="min-w-0 flex-1">The AI could not answer “{{ aiQuestion.topic }}”. Teach it your answer?</span>
                            <button type="button" class="btn-outline shrink-0" @click="teachOffered">⭐ Teach</button>
                            <button type="button" class="px-2 text-lg text-slate-500 hover:text-red-600" title="Not now" @click="teachOffer = null">&times;</button>
                        </div>
                        <div v-if="!useTemplate">
                            <div v-if="replying" class="mb-2 flex items-center gap-2 rounded-lg border-l-4 border-emerald-600 bg-slate-100 px-3 py-1.5 text-sm">
                                <div class="min-w-0 flex-1">
                                    <p class="text-xs font-semibold text-emerald-700">Replying to {{ authorOf(replying) }}</p>
                                    <p class="truncate text-slate-600">{{ snippet(replying) }}</p>
                                </div>
                                <button type="button" class="px-2 text-lg text-slate-500 hover:text-red-600" title="Cancel the reply" @click="replying = null">&times;</button>
                            </div>
                            <div v-if="file" class="mb-2 flex items-center gap-2 rounded-lg bg-slate-100 px-3 py-2 text-sm">
                                <span>{{ { image: '🖼', video: '🎬', audio: '🎵', document: '📄' }[kindOf(file)] }}</span>
                                <audio v-if="voiceUrl" :src="voiceUrl" controls class="h-8 min-w-0 flex-1"></audio>
                                <span v-else class="min-w-0 flex-1 truncate">{{ file.name }} <span class="text-xs text-slate-500">({{ fmtSize(file.size) }})</span></span>
                                <button class="text-slate-500 hover:text-red-600" title="Remove the file" @click="file = null">&times;</button>
                            </div>
                            <div class="mb-1 flex flex-wrap items-center gap-1 text-sm">
                                <button class="rounded px-2 py-1 font-bold hover:bg-slate-100" title="Bold: *text*" @click="wrap('*')">B</button>
                                <button class="rounded px-2 py-1 italic hover:bg-slate-100" title="Italic: _text_" @click="wrap('_')">I</button>
                                <button class="rounded px-2 py-1 line-through hover:bg-slate-100" title="Strikethrough: ~text~" @click="wrap('~')">S</button>
                                <button class="rounded px-2 py-1 font-mono hover:bg-slate-100" title="Monospace: ```text```" @click="wrap('```')">&lt;/&gt;</button>
                                <span class="mx-1 h-4 w-px bg-slate-200"></span>
                                <button class="rounded px-2 py-1 font-medium text-emerald-700 hover:bg-emerald-50" title="Ready-made messages with the customer's name filled in" @click="quickOpen ? closeQuick() : (quickOpen = true)">⚡<span class="hidden sm:inline"> Quick</span></button>
                                <button class="rounded px-2 py-1 hover:bg-slate-100" title="Send a photo, video, audio or document (PDF, Word, Excel...)" @click="fileInput.click()">📎<span class="hidden sm:inline"> Attach</span></button>
                                <input ref="fileInput" type="file" class="hidden" accept="image/jpeg,image/png,video/mp4,video/3gpp,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip" @change="onPick" />
                                <template v-if="!rec.on">
                                    <button class="rounded px-2 py-1 hover:bg-slate-100" title="Record a voice message" @click="startRecording">🎤<span class="hidden sm:inline"> Voice</span></button>
                                    <button v-if="SR" class="rounded px-2 py-1 hover:bg-slate-100" :class="{ 'animate-pulse bg-red-50 text-red-600': dictating }" :title="dictating ? 'Stop voice typing' : 'Voice typing: speak and the words are typed'" @click="toggleDictation">{{ dictating ? '⏹' : '🗣' }}<span class="hidden sm:inline"> {{ dictating ? 'Typing…' : 'Type' }}</span></button>
                                    <button v-if="SR" class="rounded px-1.5 py-1 text-xs text-slate-500 hover:bg-slate-100" title="Voice typing language (tap to switch)" @click="switchDictLang">{{ dictLang === 'bn-BD' ? 'বাং' : 'EN' }}</button>
                                </template>
                                <template v-else>
                                    <span class="flex items-center gap-1 rounded bg-red-50 px-2 py-1 font-medium text-red-600"><span class="h-2 w-2 animate-pulse rounded-full bg-red-600"></span>{{ mmss(rec.secs) }}</span>
                                    <button class="rounded bg-red-600 px-2 py-1 font-medium text-white" @click="stopRecording">■ Stop</button>
                                    <button class="rounded px-2 py-1 text-slate-500 hover:bg-slate-100" @click="cancelRecording">Cancel</button>
                                </template>
                                <button class="ml-auto rounded px-2 py-1 hover:bg-slate-100" :title="expanded ? 'Smaller box' : 'Bigger box'" @click="expanded = !expanded">{{ expanded ? '⤡' : '⤢' }}</button>
                            </div>
                            <div v-if="quickOpen" class="mb-2 rounded-lg border border-emerald-200 bg-emerald-50/50 p-2">
                                <template v-if="!quickPick">
                                    <p v-if="!quickGroups.length" class="p-2 text-sm text-slate-500">No templates yet. Add them on the Templates page.</p>
                                    <div v-for="[label, list] in quickGroups" :key="label" class="mb-1">
                                        <p v-if="label" class="px-1 text-[11px] font-semibold text-slate-500 uppercase">{{ label }}</p>
                                        <div class="max-h-40 overflow-y-auto">
                                            <button v-for="t in list" :key="t.id" class="block w-full truncate rounded px-2 py-1.5 text-left text-sm hover:bg-white" @click="quickPick = t">{{ t.title }}</button>
                                        </div>
                                    </div>
                                </template>
                                <template v-else>
                                    <p class="mb-1 text-xs font-semibold text-slate-500">{{ quickPick.title }} · to {{ customer }}</p>
                                    <div class="max-h-48 overflow-y-auto rounded-xl bg-[#d9fdd3] px-3 py-2 text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">{{ quickText }}</div>
                                    <p v-if="quickMissing.length" class="mt-1 text-xs text-amber-700">{{ quickMissing.join(' ') }} cannot be filled in here: use Edit and write it in.</p>
                                    <div class="mt-2 flex gap-2">
                                        <button class="btn-outline" @click="quickPick = null">Back</button>
                                        <button class="btn-outline" @click="quickEdit">Edit</button>
                                        <button class="btn ml-auto bg-emerald-600 text-white hover:bg-emerald-700" :disabled="sending || quickMissing.length > 0" @click="quickSend">{{ sending ? 'Sending...' : 'Send now' }}</button>
                                    </div>
                                </template>
                            </div>
                            <div class="flex items-end gap-2">
                                <textarea ref="field" v-model="text" rows="1" maxlength="4096" class="input min-h-[2.75rem] resize-y" :class="expanded ? 'h-56 max-h-[60vh]' : 'max-h-[60vh]'"
                                    :placeholder="file ? 'Add a caption (optional)' : 'Type a message'" @keydown="onKey" @paste="onPaste"></textarea>
                                <button class="btn bg-emerald-600 text-white hover:bg-emerald-700" :disabled="sending || (!text.trim() && !file)" @click="sendText">{{ sending ? 'Sending...' : 'Send' }}</button>
                            </div>
                        </div>
                        <p v-else-if="!canTemplate" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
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
                            <button v-if="conv.can_send && canTemplate" class="font-medium text-brand-600 hover:underline" @click="forceTemplate = !forceTemplate; loadTemplates()">{{ forceTemplate ? 'Write a normal message' : 'Use a template' }}</button>
                        </div>
                    </div>
                </template>
            </section>
        </div>
        <ImageViewer v-if="photo" :src="photo" @close="photo = null" />
        <NotesDialog v-if="showNotes && conv" :wa-id="conv.wa_id" :title="titleOf(conv)" @close="showNotes = false" @changed="onNotesChanged" />
        <TeachDialog v-if="teaching" :example="teaching" :types="aiTypes" @close="teaching = null" @saved="taught" />
        <ForwardDialog v-if="forwarding" :message="forwarding" @close="forwarding = null" @sent="onForwarded" />
    </AppLayout>
</template>
