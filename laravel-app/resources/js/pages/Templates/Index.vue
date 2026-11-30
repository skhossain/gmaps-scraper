<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { api } from '@/lib/http';
import { useAuth, formatTime } from '@/lib/auth';
import { fillTemplate, TEMPLATE_FIELDS } from '@/lib/messaging';

const props = defineProps({ templates: Array, settings: Object, minDelayRange: Array, sample: Object });
const { can } = useAuth();

const list = ref([...props.templates]);
const s = reactive({ ...props.settings });
const notice = reactive({ mode: '', contact: '', delay: '', tpl: '' });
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
const form = reactive({ title: '', body: '' });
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
    Object.assign(form, { title: t.title, body: t.body });
    window.scrollTo({ top: bodyEl.value.getBoundingClientRect().top + window.scrollY - 120, behavior: 'smooth' });
}
function resetForm() {
    editingId.value = null;
    Object.assign(form, { title: '', body: '' });
}
async function reloadList() {
    list.value = (await api('GET', '/api/templates')).templates;
}
async function saveTemplate() {
    try {
        if (editingId.value) await api('PUT', `/api/templates/${editingId.value}`, form);
        else await api('POST', '/api/templates', form);
        flash('tpl', 'Saved');
        if (!editingId.value) resetForm();
        reloadList();
    } catch (e) {
        flash('tpl', e.message);
    }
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
const ok = (text) => text === 'Saved';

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
onMounted(() => { if (can('settings.manage')) loadBackup(); });
</script>

<template>
    <AppLayout title="Templates & settings">
        <section class="card">
            <h2 class="mb-3 text-base font-semibold">WhatsApp settings</h2>
            <label for="mode" class="mb-1 block text-sm font-medium">Open WhatsApp with</label>
            <div class="flex flex-wrap items-center gap-3">
                <select id="mode" v-model="s.whatsappMode" class="input max-w-sm" @change="save({ whatsappMode: s.whatsappMode }, 'mode')">
                    <option value="web">WhatsApp Web (web.whatsapp.com)</option>
                    <option value="app">WhatsApp desktop / mobile app</option>
                </select>
                <span class="text-sm" :class="ok(notice.mode) ? 'text-emerald-600' : 'text-red-600'">{{ notice.mode }}</span>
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

        <section v-if="can('settings.manage')" class="card">
            <h2 class="mb-3 text-base font-semibold">Collector settings</h2>
            <label class="mb-1 block text-sm font-medium">Minimum delay per listing (seconds, {{ minDelayRange[0] }}-{{ minDelayRange[1] }})</label>
            <div class="flex flex-wrap items-center gap-3">
                <input v-model.number="s.minDelay" type="number" :min="minDelayRange[0]" :max="minDelayRange[1]" class="input w-28" />
                <button class="btn-primary" @click="save({ minDelay: s.minDelay }, 'delay')">Save</button>
                <span class="text-sm" :class="ok(notice.delay) ? 'text-emerald-600' : 'text-red-600'">{{ notice.delay }}</span>
            </div>
            <p class="mt-2 text-xs text-slate-500">Nobody can start a search with a shorter delay than this. A longer delay means less server CPU and fewer Google verification pages.</p>
        </section>

        <section v-if="can('settings.manage') && backup" class="card">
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
            </template>
            <p class="mt-2 text-xs text-slate-500">Restore on the server with <code>php artisan crm:backup-restore</code> (see README).</p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <button class="btn-primary" :disabled="!backup.configured" @click="backupNow">Back up now</button>
                <span class="text-sm text-slate-600">{{ backupMsg }}</span>
            </div>
        </section>

        <div v-if="can('templates.manage')" class="grid gap-6 lg:grid-cols-5">
            <section class="card lg:col-span-3">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-base font-semibold">{{ editingId ? 'Edit template' : 'New template' }}</h2>
                    <button v-if="editingId" class="text-sm font-medium text-brand-600 hover:underline" @click="resetForm">+ New template</button>
                </div>
                <div class="space-y-4">
                    <div><label class="mb-1 block text-sm font-medium">Template name</label><input v-model="form.title" class="input" maxlength="100" placeholder="e.g. First offer" /></div>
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
            <section class="card lg:col-span-2">
                <h2 class="mb-4 text-base font-semibold">Saved templates</h2>
                <ul class="space-y-3">
                    <li v-for="t in list" :key="t.id" class="rounded-lg border border-slate-200 p-3" :class="{ 'border-brand-600': t.id === editingId }">
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <strong class="text-sm">{{ t.title }}</strong>
                            <div class="flex gap-3 text-xs">
                                <button v-if="can('bulk.send')" class="text-emerald-700 hover:underline" @click="submitMeta(t)">Submit to Meta</button>
                                <button class="text-brand-600 hover:underline" @click="edit(t)">Edit</button>
                                <button class="text-red-600 hover:underline" @click="remove(t)">Delete</button>
                            </div>
                        </div>
                        <p class="text-sm whitespace-pre-wrap text-slate-600">{{ t.body }}</p>
                    </li>
                </ul>
                <p v-if="!list.length" class="text-sm text-slate-500">No templates yet. Without one, messages start with "Hello {name}".</p>
            </section>
        </div>
    </AppLayout>
</template>
