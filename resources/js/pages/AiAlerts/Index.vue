<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { api } from '@/lib/http';
import { formatTime } from '@/lib/auth';
import { on } from '@/lib/realtime';

const props = defineProps({ alerts: Array, noFreeMeetTime: Boolean });

const KIND = {
    deal: { label: 'Deal confirmed', cls: 'bg-emerald-100 text-emerald-800' },
    confused: { label: 'AI needs help', cls: 'bg-amber-100 text-amber-800' },
};
const TYPE = {
    DEAL_READY: 'Deal ready', DEAL_REQUEST: 'Price to approve', MEET_BOOKED: 'Meet booked', PRICE_ASKED: 'Price asked', PRICE_TOO_LOW: 'Offer too low', PRODUCT_UNCLEAR: 'Product unclear',
    FEATURE_UNKNOWN: 'Unknown feature', PRICE_NOT_SET: 'Price not set', CUSTOM_NEED: 'Custom need', DEMO_REQUEST: 'Demo request',
    SUPPORT: 'Support', NOT_INTERESTED: 'Not interested?', SECURITY: 'Security', OTHER: 'Needs a look',
};
const SECURITY_CLS = 'bg-red-100 text-red-800';
const DETAIL = {
    name: 'Name', business: 'Business', branches: 'Branches', package: 'Package', features: 'Features',
    cycle: 'Billing', last_offer: 'Our last offer', customer_offer: 'Customer offer', institution: 'Institution', address: 'Address', size: 'Size', meet_time: 'Meet time',
};
const label = (a) => TYPE[a.type] || KIND[a.kind]?.label || a.type || a.kind;
const badge = (a) => (a.type === 'SECURITY' ? SECURITY_CLS : KIND[a.kind]?.cls);
const show = ref('unread');
const list = computed(() => (show.value === 'unread' ? props.alerts.filter((a) => !a.read_at) : props.alerts));
const unreadCount = computed(() => props.alerts.filter((a) => !a.read_at).length);

/** Opening the chat marks the alert as seen; the inbox opens either way. */
function open(alert) {
    if (!alert.read_at) {
        alert.read_at = new Date().toISOString();
        api('POST', `/api/ai-alerts/${alert.id}/read`, null, { keepalive: true }).catch(() => {});
        window.dispatchEvent(new Event('ai-alerts:read'));
    }
}
async function markAllRead() {
    await api('POST', '/api/ai-alerts/read-all');
    props.alerts.forEach((a) => { a.read_at ??= new Date().toISOString(); });
    window.dispatchEvent(new Event('ai-alerts:read'));
}

let off = null;
onMounted(() => { off = on('inbox', 'ai.alert', () => router.reload({ only: ['alerts'] })); });
onBeforeUnmount(() => off?.());
</script>

<template>
    <AppLayout title="AI alerts">
        <div class="flex flex-wrap items-center gap-2">
            <button class="btn-outline" :class="{ 'bg-brand-50 text-brand-700': show === 'unread' }" @click="show = 'unread'">New ({{ unreadCount }})</button>
            <button class="btn-outline" :class="{ 'bg-brand-50 text-brand-700': show === 'all' }" @click="show = 'all'">All</button>
            <button v-if="unreadCount" class="btn-outline ml-auto" @click="markAllRead">Mark all as seen</button>
        </div>

        <p v-if="noFreeMeetTime" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800">
            No free Google Meet time is set: customers who want a Meet are sent here as demo requests. Add times under Templates &amp; settings → WhatsApp &amp; ads → AI reply.
        </p>

        <section class="rounded-xl border border-slate-200 bg-white">
            <ul class="divide-y divide-slate-100">
                <li v-for="a in list" :key="a.id" class="grid gap-1 px-4 py-3 text-sm lg:grid-cols-[11rem_9rem_16rem_1fr] lg:gap-3" :class="{ 'bg-slate-50/60': !a.read_at }">
                    <span class="text-xs text-slate-500 lg:text-sm">{{ formatTime(a.created_at) }}</span>
                    <span><span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="badge(a)">{{ label(a) }}</span></span>
                    <Link :href="`/inbox?wa=${a.wa_id}`" class="font-medium text-brand-700 hover:underline" :class="{ 'font-semibold': !a.read_at }" @click="open(a)">
                        {{ a.name || '+' + a.wa_id }}<span v-if="a.name" class="ml-1 text-xs font-normal text-slate-400">+{{ a.wa_id }}</span>
                    </Link>
                    <span class="text-slate-700">
                        <span class="block break-words whitespace-pre-line">{{ a.note }}</span>
                        <span v-if="a.details" class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-slate-500">
                            <span v-for="(v, k) in a.details" :key="k"><span class="text-slate-400">{{ DETAIL[k] || k }}:</span> {{ v }}</span>
                        </span>
                    </span>
                </li>
            </ul>
            <p v-if="!list.length" class="p-6 text-center text-sm text-slate-500">{{ show === 'unread' ? 'No new alerts.' : 'No alerts yet.' }}</p>
        </section>
    </AppLayout>
</template>
