<script setup>
import { reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatTime } from '@/lib/auth';

const props = defineProps({ rows: Array, filters: Object, users: Array, pageSize: Number });

const GROUPS = {
    '': 'All actions', auth: 'Sign-in / sign-out', user: 'Users & permissions', call: 'WhatsApp calls', wa: 'WhatsApp messages',
    bulk: 'Bulk WhatsApp', message: 'CRM messages', note: 'CRM notes', business: 'Businesses', scrape: 'Collector runs',
    template: 'Templates', settings: 'Settings', export: 'Exports', backup: 'Backups',
};
const LABELS = {
    'auth.login': 'Signed in', 'auth.logout': 'Signed out', 'auth.login_failed': 'Failed sign-in', 'auth.login_blocked': 'Sign-in blocked (too many tries)',
    'auth.password_change': 'Changed own password',
    'user.create': 'Created user', 'user.delete': 'Deleted user', 'user.password': 'Reset password', 'user.access': 'Changed access',
    'call.incoming': 'Incoming call', 'call.answer': 'Answered call', 'call.reject': 'Rejected call', 'call.hangup': 'Hung up', 'call.start': 'Placed call', 'call.ended': 'Call ended',
    'wa.send': 'Sent WhatsApp message', 'wa.forward': 'Forwarded WhatsApp message', 'wa.note': 'Added WhatsApp note', 'wa.status': 'Changed customer status', 'wa.delete_note': 'Deleted WhatsApp note', 'wa.template': 'Sent WhatsApp template', 'wa.call_permission_request': 'Asked call permission',
    'bulk.start': 'Started bulk send', 'bulk.stop': 'Stopped bulk send',
    'message.log': 'Logged message', 'message.status': 'Changed message status', 'message.delete': 'Deleted message',
    'note.add': 'Added note', 'note.delete': 'Deleted note',
    'business.add': 'Added business', 'business.active': 'Activated/deactivated', 'business.no_whatsapp': 'Marked WhatsApp status',
    'scrape.start': 'Started collector', 'scrape.stop': 'Stopped collector',
    'template.create': 'Created template', 'template.update': 'Edited template', 'template.delete': 'Deleted template', 'template.submit_meta': 'Submitted template to Meta',
    'settings.update': 'Changed settings', 'settings.calling': 'Changed calling setting', 'export.csv': 'Exported CSV', 'backup.run': 'Ran backup',
};
const DANGER = new Set(['auth.login_failed', 'auth.login_blocked', 'user.delete', 'message.delete', 'note.delete', 'template.delete']);

const f = reactive({
    user: props.filters.user ?? '', action: props.filters.action ?? '', target: props.filters.target ?? '',
    from: props.filters.from ?? '', to: props.filters.to ?? '',
});
const list = ref([...props.rows]);
const hasMore = ref(props.rows.length >= props.pageSize);
watch(() => props.rows, (r) => { list.value = [...r]; hasMore.value = r.length >= props.pageSize; });

const query = () => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== null));
let timer;
function apply(delay = 0) {
    clearTimeout(timer);
    timer = setTimeout(() => router.get('/logs', query(), { preserveState: true, preserveScroll: true, replace: true }), delay);
}
function clearFilters() {
    Object.assign(f, { user: '', action: '', target: '', from: '', to: '' });
    apply();
}
const loading = ref(false);
async function loadMore() {
    loading.value = true;
    try {
        const params = new URLSearchParams({ ...query(), before: list.value[list.value.length - 1].id });
        const res = await fetch('/logs?' + params, { headers: { Accept: 'application/json' } });
        const { rows } = await res.json();
        list.value.push(...rows);
        hasMore.value = rows.length >= props.pageSize;
    } finally {
        loading.value = false;
    }
}

function details(d) {
    if (d == null) return [];
    if (typeof d !== 'object') return [['', String(d)]];
    return Object.entries(d).filter(([, v]) => v !== null && v !== '' && !(Array.isArray(v) && !v.length))
        .map(([k, v]) => [k, typeof v === 'object' ? JSON.stringify(v) : String(v)]);
}
</script>

<template>
    <AppLayout title="Activity log">
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
            <select v-model="f.user" class="input col-span-2 sm:col-span-1" @change="apply()">
                <option value="">All users</option>
                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.username }}</option>
            </select>
            <select v-model="f.action" class="input col-span-2 sm:col-span-1" @change="apply()">
                <option v-for="(label, key) in GROUPS" :key="key" :value="key">{{ label }}</option>
            </select>
            <label class="text-xs text-slate-500">From<input v-model="f.from" type="date" class="input mt-0.5" @change="apply()" /></label>
            <label class="text-xs text-slate-500">To<input v-model="f.to" type="date" class="input mt-0.5" @change="apply()" /></label>
            <input v-model="f.target" class="input col-span-2 sm:col-span-1" placeholder="Number / business id" @input="apply(300)" />
            <button class="btn-outline col-span-2 sm:col-span-1" @click="clearFilters">Clear filters</button>
        </div>

        <section class="rounded-xl border border-slate-200 bg-white">
            <div class="hidden grid-cols-[11rem_8rem_14rem_1fr_8rem] gap-3 border-b border-slate-100 px-4 py-2 text-xs font-semibold text-slate-500 uppercase lg:grid">
                <span>Time</span><span>User</span><span>Action</span><span>Details</span><span>IP</span>
            </div>
            <ul class="divide-y divide-slate-100">
                <li v-for="r in list" :key="r.id" class="grid gap-1 px-4 py-3 text-sm lg:grid-cols-[11rem_8rem_14rem_1fr_8rem] lg:gap-3">
                    <span class="text-xs text-slate-500 lg:text-sm">{{ formatTime(r.created_at, { dateStyle: 'medium', timeStyle: 'medium' }) }}</span>
                    <span class="font-medium">{{ r.username || '' }}<span v-if="!r.username" class="text-slate-400">system</span></span>
                    <span :class="{ 'font-semibold text-red-700': DANGER.has(r.action) }">
                        {{ LABELS[r.action] || r.action }}
                        <template v-if="r.target_type === 'wa'"> <span class="text-brand-600">+{{ r.target_id }}</span></template>
                        <template v-else-if="r.target_type === 'user'"> #{{ r.target_id }}<template v-if="r.details?.username"> ({{ r.details.username }})</template></template>
                        <template v-else-if="r.target_type"> {{ r.target_type }} #{{ r.target_id }}</template>
                    </span>
                    <span class="text-xs break-words text-slate-600">
                        <template v-for="([k, v], i) in details(r.details)" :key="i"><span v-if="i"> · </span><span v-if="k" class="text-slate-400">{{ k }}: </span>{{ v }}</template>
                    </span>
                    <span class="text-xs text-slate-400">{{ r.ip }}</span>
                </li>
            </ul>
            <p v-if="!list.length" class="p-6 text-center text-sm text-slate-500">Nothing logged for these filters.</p>
            <div v-if="hasMore" class="p-3 text-center">
                <button class="btn-outline" :disabled="loading" @click="loadMore">{{ loading ? 'Loading...' : 'Load more' }}</button>
            </div>
        </section>
    </AppLayout>
</template>
