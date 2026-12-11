<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { api } from '@/lib/http';
import { useAuth, formatTime } from '@/lib/auth';
import { fillTemplate, TEMPLATE_FIELDS } from '@/lib/messaging';

const props = defineProps({ templates: Array, settings: Object, minDelayRange: Array, sample: Object, projects: Array, categories: Object, adSources: Array, adReport: Array, statuses: Object });
const { user, can } = useAuth();

const list = ref([...props.templates]);
const s = reactive({ ...props.settings });
const notice = reactive({ mode: '', contact: '', delay: '', tpl: '', proj: '', fep: '', ai: '', aiKey: '', links: '', meet: '' });
const geminiKey = ref('');
async function saveGeminiKey(value) {
    await save({ geminiKey: value }, 'aiKey');
    geminiKey.value = '';
}
/* ---------- AI: demo / video links per business type, Google Meet times ---------- */
const links = reactive(Object.fromEntries(Object.keys(props.settings.aiBusinessTypes || {}).map((t) => [t, { demo: '', video: '', ...(props.settings.aiLinks?.[t] || {}) }])));
const newMeet = ref('');
const meetLabel = (at) => new Date(`${at}:00+06:00`).toLocaleString('en-GB', { timeZone: 'Asia/Dhaka', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true });
async function saveMeet(slots) {
    await save({ meetSlots: slots }, 'meet');
}
function addMeet() {
    if (!newMeet.value) return;
    saveMeet([...s.meetSlots.map((m) => ({ at: m.at })), { at: newMeet.value }]).then(() => (newMeet.value = ''));
}
function removeMeet(slot) {
    if (slot.wa_id && !slot.past && !confirm(`${slot.name || '+' + slot.wa_id} booked this time. Remove it anyway? Tell the customer yourself.`)) return;
    saveMeet(s.meetSlots.filter((m) => m !== slot).map((m) => ({ at: m.at })));
}
function freeMeet(slot) {
    if (!confirm(`Free this time so the AI can offer it again? Tell ${slot.name || '+' + slot.wa_id} yourself.`)) return;
    saveMeet(s.meetSlots.map((m) => ({ at: m.at, free: m === slot })));
}

function flash(key, text) {
    notice[key] = text;
    setTimeout(() => (notice[key] = ''), 2500);
}

/* ---------- settings ---------- */
async function save(fields, key) {
    try {
        const d = await api('PUT', '/api/settings', fields);
        Object.assign(s, d.settings);
        flash(key, 'Saved');
    } catch (e) {
        flash(key, e.message);
    }
}

/* ---------- templates ---------- */
const editingId = ref(null);
const form = reactive({ title: '', body: '', category: '', project_id: '' });
const filterCat = ref('');
const shown = computed(() => (filterCat.value ? list.value.filter((t) => (filterCat.value === '-' ? !t.category : t.category === filterCat.value)) : list.value));
const projectName = (id) => projectList.value.find((p) => p.id === id)?.name;
const bodyEl = ref(null);
const sampleData = computed(() => ({
    ...(props.sample || { name: 'Rahman Tiles', phone: '01712345678', address: 'House 12, Road 4, Dhanmondi', business_type: 'Tiles showroom', district: 'Dhaka', thana: 'Dhanmondi', map_url: 'https://www.google.com/maps/place/...' }),
    company: s.company, contact: s.contact,
}));
const preview = computed(() => fillTemplate(form.body, sampleData.value) || 'Your message preview appears here.');

function insert(key) {
    const t = bodyEl.value;
    t.setRangeText('{' + key + '}', t.selectionStart, t.selectionEnd, 'end');
    form.body = t.value;
    t.focus();
}
function edit(t) {
    editingId.value = t.id;
    Object.assign(form, { title: t.title, body: t.body, category: t.category || '', project_id: t.project_id || '' });
    window.scrollTo({ top: bodyEl.value.getBoundingClientRect().top + window.scrollY - 120, behavior: 'smooth' });
}
function resetForm() {
    editingId.value = null;
    Object.assign(form, { title: '', body: '', category: '', project_id: '' });
}
async function reloadList() {
    list.value = (await api('GET', '/api/templates')).templates;
}
async function saveTemplate() {
    try {
        const payload = { ...form, category: form.category || null, project_id: form.project_id || null };
        if (editingId.value) await api('PUT', `/api/templates/${editingId.value}`, payload);
        else await api('POST', '/api/templates', payload);
        flash('tpl', 'Saved');
        if (!editingId.value) resetForm();
        reloadList();
    } catch (e) {
        flash('tpl', e.message);
    }
}
/* ---------- projects and Click-to-WhatsApp ads ---------- */
const projectList = ref([...props.projects]);
const ads = ref(props.adSources.map((a) => ({ ...a, project_id: a.project_id || '', category: a.category || '' })));
const newProject = ref('');
async function addProject() {
    if (!newProject.value.trim()) return;
    try {
        const d = await api('POST', '/api/projects', { name: newProject.value });
        projectList.value.push({ ...d.project, active: true });
        newProject.value = '';
        flash('proj', 'Saved');
    } catch (e) { flash('proj', e.message); }
}
async function renameProject(p) {
    const name = prompt('Project name', p.name);
    if (!name || name === p.name) return;
    try { await api('PUT', `/api/projects/${p.id}`, { name, active: p.active }); p.name = name; } catch (e) { flash('proj', e.message); }
}
async function removeProject(p) {
    if (!confirm(`Delete project "${p.name}"? Its chats, templates and ads stay, just without a project.`)) return;
    await api('DELETE', `/api/projects/${p.id}`).catch((e) => flash('proj', e.message));
    projectList.value = projectList.value.filter((x) => x.id !== p.id);
    [...ads.value, ...list.value].forEach((x) => { if (x.project_id === p.id) x.project_id = ''; });
}
async function mapAd(a) {
    try {
        const d = await api('PUT', `/api/ad-sources/${a.id}`, { project_id: a.project_id || null, category: a.category || null });
        flash('proj', d.conversations ? `Saved. ${d.conversations} chat(s) filed.` : 'Saved');
    } catch (e) { flash('proj', e.message); }
}

/** Sends one of our templates to Meta for approval, so it can be used outside the 24-hour window. */
async function submitMeta(t) {
    const name = prompt('Template name for Meta (lowercase letters, numbers, underscore), e.g. shop_offer_1', '');
    if (!name) return;
    const language = prompt('Language code (en, bn, en_US)', 'bn');
    if (!language) return;
    const category = confirm('OK = MARKETING (promotions, default)\nCancel = UTILITY (transactional)') ? 'MARKETING' : 'UTILITY';
    try {
        const r = await api('POST', `/api/templates/${t.id}/submit-meta`, { name, language, category });
        alert(`Submitted to Meta (status: ${r.status}). Approval can take a few minutes to a day; check it on the Bulk WhatsApp page.`);
    } catch (e) {
        alert('Meta rejected it: ' + e.message);
    }
}
async function remove(t) {
    if (!confirm(`Delete the template "${t.title}"?`)) return;
    await api('DELETE', `/api/templates/${t.id}`).catch((e) => alert(e.message));
    if (editingId.value === t.id) resetForm();
    reloadList();
}
const ok = (text) => text.startsWith('Saved');

/* ---------- database backup (settings.manage) ---------- */
const backup = ref(null);
const backupMsg = ref('');
async function loadBackup() {
    backup.value = await api('GET', '/api/backup/status').catch(() => null);
}
async function backupNow() {
    try {
        await api('POST', '/api/backup/run');
        backupMsg.value = 'Started. It runs in the background (the queue worker must be running); refresh in a minute.';
    } catch (e) {
        backupMsg.value = e.message;
    }
}
/* ---------- WhatsApp files kept in R2 (admin) ---------- */
const media = ref(null);
const mediaFrom = ref('');
const mediaTo = ref('');
const mediaMsg = ref('');
const fmtBytes = (n) => (n >= 1073741824 ? (n / 1073741824).toFixed(2) + ' GB' : (n / 1048576).toFixed(1) + ' MB');
async function loadMedia() {
    const q = mediaFrom.value && mediaTo.value ? `?from=${mediaFrom.value}&to=${mediaTo.value}` : '';
    media.value = await api('GET', '/api/inbox-media/stats' + q).catch(() => null);
}
async function purgeMedia() {
    const r = media.value?.range;
    if (!r?.count) return;
    if (!confirm(`Delete ${r.count} file(s) (${fmtBytes(r.bytes)}) received or sent from ${mediaFrom.value} to ${mediaTo.value}?\n\nThe messages stay in the chats. A file may still open if WhatsApp (Meta) still has it, otherwise it is gone for good.`)) return;
    try {
        const d = await api('POST', '/api/inbox-media/purge', { from: mediaFrom.value, to: mediaTo.value });
        mediaMsg.value = `Deleted ${d.deleted} file(s), freed ${fmtBytes(d.bytes)}.`;
    } catch (e) { mediaMsg.value = e.message; }
    loadMedia();
}
/* ---------- tabs: one topic at a time instead of one long page ---------- */
const TABS = [
    { id: 'templates', label: 'Templates', show: () => can('templates.manage') },
    { id: 'whatsapp', label: 'WhatsApp & ads', show: () => true },
    { id: 'collector', label: 'Collector', show: () => can('settings.manage') },
    { id: 'storage', label: 'Backup & files', show: () => can('settings.manage') || user.value?.role === 'admin' },
];
const open = reactive(new Set()); // templates shown in full (others are cut to 3 lines)
const tabs = computed(() => TABS.filter((t) => t.show()));
const saved = typeof localStorage !== 'undefined' ? localStorage.getItem('settings.tab') : null;
const tab = ref(tabs.value.some((t) => t.id === saved) ? saved : tabs.value[0].id);
function openTab(id) { tab.value = id; localStorage.setItem('settings.tab', id); }
onMounted(() => { if (can('settings.manage')) loadBackup(); if (user.value?.role === 'admin') loadMedia(); });
</script>

<template>
    <AppLayout title="Templates & settings">
        <nav v-if="tabs.length > 1" class="-mb-1 flex gap-1 overflow-x-auto border-b border-slate-200 whitespace-nowrap [scrollbar-width:none]">
            <button v-for="t in tabs" :key="t.id" class="-mb-px shrink-0 border-b-2 px-4 py-2 text-sm font-medium"
                :class="tab === t.id ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800'" @click="openTab(t.id)">{{ t.label }}</button>
        </nav>

        <section v-show="tab === 'whatsapp'" class="card">
            <h2 class="mb-3 text-base font-semibold">WhatsApp settings</h2>
            <label for="mode" class="mb-1 block text-sm font-medium">Open WhatsApp with</label>
            <div class="flex flex-wrap items-center gap-3">
                <select id="mode" v-model="s.whatsappMode" class="input max-w-sm" @change="save({ whatsappMode: s.whatsappMode }, 'mode')">
                    <option value="web">WhatsApp Web (web.whatsapp.com)</option>
                    <option value="app">WhatsApp desktop / mobile app</option>
                </select>
                <span class="text-sm" :class="ok(notice.mode) ? 'text-emerald-600' : 'text-red-600'">{{ notice.mode }}</span>
            </div>
            <div v-if="can('settings.manage')" class="mt-5 border-t border-slate-100 pt-4">
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" class="mt-0.5 h-4 w-4 accent-brand-600" :checked="s.freeEntryWindow" @change="save({ freeEntryWindow: $event.target.checked }, 'fep')" />
                    <span>
                        <span class="font-medium">Free window for Click-to-WhatsApp ad customers (up to 7 days)</span><br />
                        <span class="text-xs text-slate-500">
                            When a customer messages from a Facebook/Instagram ad and we reply within 24 hours, Meta does not charge for templates for up to 7 days from the customer's ad message
                            ("free entry point" window). While it is open, the inbox shows it and agents without the paid-messages permission can send templates to that customer.
                            Normal text, photos and files can also be sent in these 7 days, but Meta may reject them after the usual 24 hours. Turn this off to allow normal messages in the 24-hour window only.
                        </span>
                    </span>
                </label>
                <span class="text-sm" :class="ok(notice.fep) ? 'text-emerald-600' : 'text-red-600'">{{ notice.fep }}</span>
            </div>
            <div v-if="can('settings.manage')" class="mt-5 space-y-3 border-t border-slate-100 pt-4">
                <h3 class="text-sm font-semibold">AI reply (Gemini)</h3>
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" class="mt-0.5 h-4 w-4 accent-brand-600" :checked="s.aiReply" @change="save({ aiReply: $event.target.checked }, 'ai')" />
                    <span>
                        <span class="font-medium">Answer customers with AI</span><br />
                        <span class="text-xs text-slate-500">
                            Only inside the free 24-hour window, at least 1 minute after the customer's last message, and never while an agent wrote in the last hour.
                            Confirmed deals and questions it cannot answer go to the AI alerts page. It answers only from <code>storage/app/ai/knowledge.md</code>.
                        </span>
                    </span>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" class="mt-0.5 h-4 w-4 accent-brand-600" :checked="s.aiMedia" @change="save({ aiMedia: $event.target.checked }, 'ai')" />
                    <span>
                        <span class="font-medium">Also send voice notes, photos and PDFs to the AI</span><br />
                        <span class="text-xs text-slate-500">
                            The AI listens to voice notes and looks at photos and PDFs (videos are left to the team), and saves a transcript under each file in the inbox.
                            Payment screenshots are never confirmed by the AI: they go to the AI alerts page. Customers may send ID cards or other private files: on a free key Google may use them.
                        </span>
                    </span>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" class="mt-0.5 h-4 w-4 accent-brand-600" :checked="s.aiPricing" @change="save({ aiPricing: $event.target.checked }, 'ai')" />
                    <span>
                        <span class="font-medium">AI tells prices and bargains</span><br />
                        <span class="text-xs text-slate-500">
                            On: when a customer asks, the AI tells the price and bargains by the rules in the knowledge file.
                            Off: the AI never talks about prices; it invites the customer to the live demo, sends the demo link, and leaves a "Price asked" alert so an agent tells the price.
                        </span>
                    </span>
                </label>
                <span class="text-sm" :class="ok(notice.ai) ? 'text-emerald-600' : 'text-red-600'">{{ notice.ai }}</span>
                <p v-if="s.aiReply && !s.geminiKeyHint" class="text-sm text-red-600">AI is on, but no Gemini key is saved: it will not answer.</p>
                <p v-if="s.aiReply && !s.aiKnowledgeFound" class="text-sm text-red-600">AI is on, but storage/app/ai/knowledge.md is missing: it will not answer.</p>
                <div>
                    <label class="mb-1 block text-sm font-medium">Google AI Studio API key <span class="font-normal text-slate-500">{{ s.geminiKeyHint ? `(saved: ${s.geminiKeyHint})` : '(none saved)' }}</span></label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input v-model="geminiKey" type="password" autocomplete="off" class="input max-w-sm" placeholder="Paste a new key to replace it" />
                        <button class="btn-primary" :disabled="!geminiKey.trim()" @click="saveGeminiKey(geminiKey.trim())">Save key</button>
                        <button v-if="s.geminiKeyHint" class="btn-outline" @click="saveGeminiKey('')">Remove saved key</button>
                        <span class="text-sm" :class="ok(notice.aiKey) ? 'text-emerald-600' : 'text-red-600'">{{ notice.aiKey }}</span>
                    </div>
                    <p class="mt-1 text-xs text-slate-500">Free key: aistudio.google.com/apikey. On the free tier Google may use the chats to improve its models; a paid key does not. Stored encrypted; nobody can read it back here.</p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Model</label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input v-model="s.geminiModel" class="input max-w-sm" maxlength="80" placeholder="gemini-flash-lite-latest" />
                        <button class="btn-outline" @click="save({ geminiModel: s.geminiModel }, 'ai')">Save model</button>
                    </div>
                    <p class="mt-1 text-xs text-slate-500">gemini-flash-lite-latest has the most free requests per day; gemini-flash-latest writes better answers.</p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Demo and video presentation links</label>
                    <p class="mb-2 text-xs text-slate-500">
                        Per business type of the knowledge file. The AI sends only the link of the customer's business, exactly as saved here; change a link any time and the next answer uses it.
                        A business without a link is sent to the AI alerts page as a demo request. A link with a username / password in it is sent as it is, so use a demo account customers may use.
                    </p>
                    <p v-if="!Object.keys(links).length" class="text-sm text-slate-500">No business types are tagged in the knowledge file.</p>
                    <div v-for="(l, type) in links" :key="type" class="mb-2 grid gap-2 lg:grid-cols-[14rem_1fr_1fr]">
                        <span class="text-sm"><span class="font-mono font-semibold">{{ type }}</span> <span class="text-xs text-slate-500">{{ s.aiBusinessTypes[type] }}</span></span>
                        <input v-model="l.demo" type="url" class="input" maxlength="500" placeholder="Demo link (https://...)" />
                        <input v-model="l.video" type="url" class="input" maxlength="500" placeholder="Video presentation link (https://...)" />
                    </div>
                    <div v-if="Object.keys(links).length" class="flex items-center gap-3">
                        <button class="btn-outline" @click="save({ aiLinks: links }, 'links')">Save links</button>
                        <span class="text-sm" :class="ok(notice.links) ? 'text-emerald-600' : 'text-red-600'">{{ notice.links }}</span>
                    </div>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Google Meet times (Bangladesh time)</label>
                    <p class="mb-2 text-xs text-slate-500">
                        The AI offers the free times to customers who want a live presentation; each time is for one customer, and a time is no longer offered from 1 hour before it starts.
                        When a customer picks one you get a "Meet booked" alert: send them the Meet link. With no free time left, customers who want a Meet go to the AI alerts page as demo requests.
                    </p>
                    <ul class="mb-2 space-y-1 text-sm">
                        <li v-for="m in s.meetSlots" :key="m.at" class="flex flex-wrap items-center gap-2" :class="{ 'text-slate-400': m.past }">
                            <span class="w-56">{{ meetLabel(m.at) }}</span>
                            <span v-if="m.wa_id">booked by <Link :href="`/inbox?wa=${m.wa_id}`" class="text-brand-700 hover:underline">{{ m.name || '+' + m.wa_id }}</Link></span>
                            <span v-else-if="m.past">expired</span>
                            <span v-else class="text-emerald-700">free</span>
                            <button v-if="m.wa_id && !m.past" class="text-xs text-slate-500 hover:underline" @click="freeMeet(m)">Free it</button>
                            <button class="text-xs text-red-600 hover:underline" @click="removeMeet(m)">Remove</button>
                        </li>
                        <li v-if="!s.meetSlots.length" class="text-slate-500">No times set.</li>
                    </ul>
                    <div class="flex flex-wrap items-center gap-2">
                        <input v-model="newMeet" type="datetime-local" class="input max-w-60" />
                        <button class="btn-outline" :disabled="!newMeet" @click="addMeet">Add time</button>
                        <span class="text-sm" :class="ok(notice.meet) ? 'text-emerald-600' : 'text-red-600'">{{ notice.meet }}</span>
                    </div>
                </div>
            </div>
            <div class="mt-5 space-y-3 border-t border-slate-100 pt-4">
                <div><label class="mb-1 block text-sm font-medium">My company name</label><input v-model="s.company" class="input" maxlength="100" placeholder="e.g. Probal Dip Software" /></div>
                <div><label class="mb-1 block text-sm font-medium">My contact (phone / link)</label><input v-model="s.contact" class="input" maxlength="300" placeholder="e.g. 01XXXXXXXXX or https://your-demo-link.com" /></div>
                <p class="text-xs text-slate-500">Use <code>{company}</code> and <code>{contact}</code> in a template; they are filled from here when you send.</p>
                <div class="flex items-center gap-3">
                    <button class="btn-primary" @click="save({ company: s.company, contact: s.contact }, 'contact')">Save</button>
                    <span class="text-sm" :class="ok(notice.contact) ? 'text-emerald-600' : 'text-red-600'">{{ notice.contact }}</span>
                </div>
            </div>
        </section>

        <section v-if="can('settings.manage')" v-show="tab === 'collector'" class="card">
            <h2 class="mb-3 text-base font-semibold">Collector settings</h2>
            <label class="mb-1 block text-sm font-medium">Minimum delay per listing (seconds, {{ minDelayRange[0] }}-{{ minDelayRange[1] }})</label>
            <div class="flex flex-wrap items-center gap-3">
                <input v-model.number="s.minDelay" type="number" :min="minDelayRange[0]" :max="minDelayRange[1]" class="input w-28" />
                <button class="btn-primary" @click="save({ minDelay: s.minDelay }, 'delay')">Save</button>
                <span class="text-sm" :class="ok(notice.delay) ? 'text-emerald-600' : 'text-red-600'">{{ notice.delay }}</span>
            </div>
            <p class="mt-2 text-xs text-slate-500">Nobody can start a search with a shorter delay than this. A longer delay means less server CPU and fewer Google verification pages.</p>
        </section>

        <section v-if="can('settings.manage') && backup" v-show="tab === 'storage'" class="card">
            <h2 class="mb-2 text-base font-semibold">Database backup (Cloudflare R2)</h2>
            <p v-if="!backup.configured" class="text-sm text-slate-600">
                Not configured. Set <code>R2_ENDPOINT</code>, <code>R2_ACCESS_KEY_ID</code>, <code>R2_SECRET_ACCESS_KEY</code> and <code>R2_BUCKET</code> in <code>.env</code>.
            </p>
            <template v-else>
                <p class="text-sm text-slate-600">
                    <template v-if="backup.last">Last backup: <b>{{ formatTime(backup.last.at) }}</b> ({{ Math.round(backup.last.size / 1024).toLocaleString() }} KB)</template>
                    <template v-else>No backup yet.</template>
                    · checked every {{ backup.everyMinutes }} min, uploaded when something changed
                </p>
                <p v-if="backup.error" class="mt-1 text-sm text-red-600">Last error ({{ formatTime(backup.error.at) }}): {{ backup.error.message }}</p>
                <p v-if="backup.pruneError" class="mt-1 text-sm text-red-600">Old backups could not be deleted ({{ formatTime(backup.pruneError.at) }}): {{ backup.pruneError.message }}</p>
            </template>
            <p class="mt-2 text-xs text-slate-500">Restore on the server with <code>php artisan crm:backup-restore</code> (see README).</p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <button class="btn-primary" :disabled="!backup.configured" @click="backupNow">Back up now</button>
                <span class="text-sm text-slate-600">{{ backupMsg }}</span>
            </div>
        </section>

        <section v-if="user?.role === 'admin' && media" v-show="tab === 'storage'" class="card">
            <h2 class="mb-2 text-base font-semibold">WhatsApp photos &amp; files (Cloudflare R2)</h2>
            <p v-if="!media.configured" class="text-sm text-slate-600">R2 is not configured, so files are only fetched from WhatsApp when opened (WhatsApp keeps them for a limited time).</p>
            <template v-else>
                <p class="text-sm text-slate-600">
                    Every photo, voice note, video and document in the chats is copied here, with no time limit:
                    <b>{{ media.count.toLocaleString() }}</b> file(s), <b>{{ fmtBytes(media.bytes) }}</b>.
                    <template v-if="media.pending"> {{ media.pending.toLocaleString() }} still waiting to be copied.</template>
                </p>
                <div class="mt-3 flex flex-wrap items-end gap-3">
                    <label class="text-sm">From <input v-model="mediaFrom" type="date" class="input" @change="loadMedia" /></label>
                    <label class="text-sm">To <input v-model="mediaTo" type="date" class="input" @change="loadMedia" /></label>
                    <button class="btn bg-red-600 text-white hover:bg-red-700 disabled:opacity-50" :disabled="!media.range?.count" @click="purgeMedia">Delete files in this range</button>
                </div>
                <p v-if="media.range" class="mt-2 text-sm text-slate-600">In this range: {{ media.range.count.toLocaleString() }} file(s), {{ fmtBytes(media.range.bytes) }}.</p>
                <p class="mt-1 text-sm text-slate-600">{{ mediaMsg }}</p>
            </template>
        </section>

        <div v-if="can('templates.manage')" v-show="tab === 'templates'" class="grid items-start gap-6 lg:grid-cols-5">
            <section class="card lg:sticky lg:top-3 lg:col-span-3 lg:max-h-[calc(100dvh-1.5rem)] lg:overflow-y-auto">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-base font-semibold">{{ editingId ? 'Edit template' : 'New template' }}</h2>
                    <button v-if="editingId" class="text-sm font-medium text-brand-600 hover:underline" @click="resetForm">+ New template</button>
                </div>
                <div class="space-y-4">
                    <div><label class="mb-1 block text-sm font-medium">Template name</label><input v-model="form.title" class="input" maxlength="100" placeholder="e.g. First offer" /></div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium">Business type</label>
                            <select v-model="form.category" class="input"><option value="">Any (shown for every chat)</option><option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option></select>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">Project</label>
                            <select v-model="form.project_id" class="input"><option value="">Any project</option><option v-for="p in projectList" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium">Message</label>
                        <textarea ref="bodyEl" v-model="form.body" rows="8" maxlength="2000" class="input" placeholder="Hello {name}, ..."></textarea>
                        <p class="mt-2 text-xs text-slate-500">Click to insert a field. It is replaced with each business's own data when you send.</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button v-for="[key, label] in TEMPLATE_FIELDS" :key="key" type="button" class="rounded-full border border-slate-300 px-3 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50" @click="insert(key)">
                                <code>{{ '{' + key + '}' }}</code> {{ label }}
                            </button>
                        </div>
                    </div>
                    <div>
                        <p class="mb-1 text-sm font-medium">Preview <span v-if="sample" class="font-normal text-slate-400">(using "{{ sample.name }}")</span></p>
                        <div class="min-h-[3rem] rounded-lg bg-slate-50 p-3 text-sm whitespace-pre-wrap text-slate-700">{{ preview }}</div>
                    </div>
                    <div class="flex items-center gap-3">
                        <button class="btn-primary" @click="saveTemplate">Save template</button>
                        <span class="text-sm" :class="ok(notice.tpl) ? 'text-emerald-600' : 'text-red-600'">{{ notice.tpl }}</span>
                    </div>
                </div>
            </section>
            <section class="card lg:sticky lg:top-3 lg:col-span-2 lg:max-h-[calc(100dvh-1.5rem)] lg:overflow-y-auto">
                <div class="sticky -top-5 z-10 -mx-1 mb-3 flex items-center justify-between gap-2 bg-white px-1 pb-2">
                    <h2 class="text-base font-semibold">Saved templates <span class="text-sm font-normal text-slate-400">({{ shown.length }})</span></h2>
                    <select v-model="filterCat" class="input w-auto text-sm"><option value="">All types</option><option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option><option value="-">No type</option></select>
                </div>
                <ul class="space-y-3">
                    <li v-for="t in shown" :key="t.id" class="rounded-lg border border-slate-200 p-3" :class="{ 'border-brand-600': t.id === editingId }">
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <strong class="text-sm">{{ t.title }}</strong>
                            <div class="flex gap-3 text-xs">
                                <button v-if="can('bulk.send')" class="text-emerald-700 hover:underline" @click="submitMeta(t)">Submit to Meta</button>
                                <button class="text-brand-600 hover:underline" @click="edit(t)">Edit</button>
                                <button class="text-red-600 hover:underline" @click="remove(t)">Delete</button>
                            </div>
                        </div>
                        <p v-if="t.category || t.project_id" class="mb-1 flex flex-wrap gap-1 text-[11px]">
                            <span v-if="t.category" class="rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">{{ categories[t.category] || t.category }}</span>
                            <span v-if="t.project_id && projectName(t.project_id)" class="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-600">{{ projectName(t.project_id) }}</span>
                        </p>
                        <p class="cursor-pointer text-sm whitespace-pre-wrap text-slate-600" :class="{ 'line-clamp-3': !open.has(t.id) }" title="Click to show all / less" @click="open.has(t.id) ? open.delete(t.id) : open.add(t.id)">{{ t.body }}</p>
                    </li>
                </ul>
                <p v-if="!shown.length" class="text-sm text-slate-500">No templates here yet. Without one, messages start with "Hello {name}".</p>
            </section>
        </div>

        <section v-if="can('settings.manage')" v-show="tab === 'whatsapp'" class="card">
            <h2 class="text-base font-semibold">Projects &amp; Click-to-WhatsApp ads</h2>
            <p class="mt-1 text-sm text-slate-500">
                Add each business you run ads for. When a customer taps a Click-to-WhatsApp ad, Meta sends the ad's id with their first message;
                it appears below once, and you choose its project and business type here. After that every customer from that ad is filed automatically.
            </p>
            <div class="mt-4 flex flex-wrap items-center gap-2">
                <input v-model="newProject" class="input max-w-xs" maxlength="100" placeholder="New project name" @keydown.enter="addProject" />
                <button class="btn-primary" @click="addProject">Add project</button>
                <span class="text-sm" :class="ok(notice.proj) ? 'text-emerald-600' : 'text-red-600'">{{ notice.proj }}</span>
            </div>
            <ul class="mt-3 flex flex-wrap gap-2">
                <li v-for="p in projectList" :key="p.id" class="flex items-center gap-2 rounded-full border border-slate-200 px-3 py-1 text-sm">
                    {{ p.name }}
                    <button class="text-xs text-brand-600 hover:underline" @click="renameProject(p)">Rename</button>
                    <button class="text-xs text-red-600 hover:underline" @click="removeProject(p)">Delete</button>
                </li>
            </ul>
            <h3 class="mt-6 text-sm font-semibold">Ad report</h3>
            <p class="mt-1 mb-2 text-xs text-slate-500">Customers from each ad by their status in the inbox (all time). A customer who came from several ads counts under the last one. Click a number of customers to see their chats.</p>
            <div class="overflow-x-auto">
                <table v-if="adReport.length" class="w-full text-left text-sm">
                    <thead class="text-xs text-slate-500 uppercase">
                        <tr><th class="py-1 pr-3">Ad</th><th class="py-1 pr-3 text-right">Customers</th><th v-for="(label, key) in statuses" :key="key" class="py-1 pr-3 text-right">{{ label }}</th><th class="py-1 text-right">No status</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in adReport" :key="r.id || 'unknown'" class="border-t border-slate-100">
                            <td class="py-2 pr-3"><span class="font-medium">{{ r.id ? r.headline || 'Ad ' + r.source_id : 'Ad not known (marked by hand)' }}</span><br v-if="r.id" /><span v-if="r.id" class="text-xs text-slate-400">{{ r.source_id }}</span></td>
                            <td class="py-2 pr-3 text-right"><a :href="`/inbox?ad=${r.id || 'unknown'}`" class="font-semibold text-brand-600 hover:underline">{{ r.total }}</a></td>
                            <td v-for="(label, key) in statuses" :key="key" class="py-2 pr-3 text-right">{{ r.statuses[key] || 0 }}</td>
                            <td class="py-2 text-right">{{ r.statuses.none || 0 }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="py-3 text-sm text-slate-500">No ad customers yet.</p>
            </div>
            <h3 class="mt-6 mb-2 text-sm font-semibold">Ads seen so far</h3>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-slate-500 uppercase"><tr><th class="py-1 pr-3">Ad</th><th class="py-1 pr-3">Project</th><th class="py-1 pr-3">Business type</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="a in ads" :key="a.id" class="border-t border-slate-100">
                            <td class="py-2 pr-3"><span class="font-medium">{{ a.headline || 'Ad ' + a.source_id }}</span><br /><span class="text-xs text-slate-400">{{ a.source_id }}</span></td>
                            <td class="py-2 pr-3"><select v-model="a.project_id" class="input w-auto"><option value="">-</option><option v-for="p in projectList" :key="p.id" :value="p.id">{{ p.name }}</option></select></td>
                            <td class="py-2 pr-3"><select v-model="a.category" class="input w-auto"><option value="">-</option><option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option></select></td>
                            <td class="py-2"><button class="btn-primary" @click="mapAd(a)">Save</button></td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!ads.length" class="py-3 text-sm text-slate-500">No ads yet. They appear here after the first customer taps a Click-to-WhatsApp ad.</p>
            </div>
        </section>
    </AppLayout>
</template>
