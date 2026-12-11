<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { api } from '@/lib/http';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import CallWidget from '@/components/CallWidget.vue';
import { initCalls } from '@/lib/calls';
import { on } from '@/lib/realtime';
import { alertsNeeded, enablePush, disablePush } from '@/lib/push';
import { useAuth } from '@/lib/auth';
import { fontScale, bigger, smaller, resetFont, MIN, MAX } from '@/lib/fontSize';

const props = defineProps({ title: { type: String, required: true }, wide: { type: Boolean, default: true } });
const page = usePage();
const { user, can } = useAuth();

// Pages appear here as each phase is built. `perms`: any one of them shows the link.
const NAV = [
    { href: '/', label: 'Home', perms: null },
    { href: '/collector', label: 'Collector', perms: ['businesses.view', 'collector.run'] },
    { href: '/crm', label: 'CRM', perms: ['crm.view'] },
    { href: '/inbox', label: 'Inbox', perms: ['inbox.view'], badge: 'unread' },
    { href: '/ai-alerts', label: 'AI alerts', perms: ['inbox.view'], badge: 'alerts' },
    { href: '/ai-training', label: 'AI training', perms: ['ai.teach'] },
    { href: '/bulk', label: 'Bulk WhatsApp', perms: ['bulk.send'] },
    { href: '/templates', label: 'Templates & settings', perms: ['templates.manage', 'settings.manage'] },
    { href: '/users', label: 'Users', perms: ['users.manage'] },
    { href: '/logs', label: 'Activity log', perms: ['logs.view'] },
];
const links = computed(() => NAV.filter((n) => !n.perms || can(...n.perms)));
const isCurrent = (href) => (href === '/' ? page.url === '/' : page.url.startsWith(href));
const flash = computed(() => page.props.flash || {});

// Unread WhatsApp messages next to "Inbox": updated live, plus a slow check in case the socket was down.
const unread = ref(0);
const alerts = ref(0); // new AI alerts (deals, questions the AI could not answer)
const badges = { unread, alerts };
let unreadTimer;
let off = null;
let offAlerts = null;
async function checkUnread() {
    if (!can('inbox.view') || document.hidden) return;
    unread.value = (await api('GET', '/api/inbox/unread').catch(() => ({ unread: unread.value }))).unread;
}
async function checkAlerts() {
    if (!can('inbox.view') || document.hidden) return;
    alerts.value = (await api('GET', '/api/ai-alerts/unread').catch(() => ({ unread: alerts.value }))).unread;
}
const wantsAlerts = computed(() => can('calls.receive', 'inbox.view'));
onMounted(() => {
    checkUnread();
    checkAlerts();
    unreadTimer = setInterval(() => { checkUnread(); checkAlerts(); }, 120000);
    window.addEventListener('inbox:read', checkUnread);
    window.addEventListener('ai-alerts:read', checkAlerts);
    if (can('inbox.view')) {
        off = on('inbox', 'wa.message', (d) => { if (d.message?.direction === 'in') checkUnread(); });
        offAlerts = on('inbox', 'ai.alert', checkAlerts);
    }
    initCalls(user.value); // once per page load; survives page changes
    if (wantsAlerts.value) enablePush(false).catch(() => {});
});
onBeforeUnmount(() => {
    clearInterval(unreadTimer);
    window.removeEventListener('inbox:read', checkUnread);
    window.removeEventListener('ai-alerts:read', checkAlerts);
    off?.();
    offAlerts?.();
});

async function turnOnAlerts() {
    try { await enablePush(true); } catch (e) { alert(e.message); }
}
async function logout() {
    await disablePush();
    router.post('/logout');
}
</script>

<template>
    <Head :title="props.title" />
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-[1920px] flex-wrap items-center justify-between gap-x-4 gap-y-2 px-3 py-2.5 sm:px-4 sm:py-3">
            <h1 class="text-lg font-semibold">{{ props.title }}</h1>
            <nav class="flex w-full items-center gap-1 overflow-x-auto text-sm whitespace-nowrap [scrollbar-width:none] sm:w-auto">
                <Link v-for="n in links" :key="n.href" :href="n.href"
                    class="shrink-0 rounded-md px-2.5 py-1.5 font-medium"
                    :class="isCurrent(n.href) ? 'bg-brand-50 text-brand-700' : 'text-slate-600 hover:bg-slate-100'">{{ n.label }}<span v-if="n.badge && badges[n.badge].value" class="ml-1 rounded-full px-1.5 py-0.5 text-[10px] font-bold text-white" :class="n.badge === 'alerts' ? 'bg-amber-500' : 'bg-emerald-600'">{{ badges[n.badge].value > 99 ? '99+' : badges[n.badge].value }}</span></Link>
                <span class="mx-1 h-5 w-px shrink-0 bg-slate-200"></span>
                <span class="flex shrink-0 items-center rounded-md border border-slate-200 text-slate-600" title="Text size (saved on this device)">
                    <button class="px-2 py-1 text-xs font-semibold hover:bg-slate-100 disabled:opacity-40" :disabled="fontScale <= MIN" aria-label="Smaller text" @click="smaller">A−</button>
                    <button class="min-w-[3rem] border-x border-slate-200 px-1.5 py-1 text-xs hover:bg-slate-100" title="Reset to 100%" @click="resetFont">{{ fontScale }}%</button>
                    <button class="px-2 py-1 text-sm font-semibold hover:bg-slate-100 disabled:opacity-40" :disabled="fontScale >= MAX" aria-label="Larger text" @click="bigger">A+</button>
                </span>
                <Link href="/password" class="shrink-0 rounded-md px-2.5 py-1.5 text-slate-500 hover:bg-slate-100" title="Change password">{{ user?.username }}</Link>
                <button v-if="wantsAlerts && alertsNeeded" class="shrink-0 rounded-md px-2.5 py-1.5 font-medium text-amber-700 hover:bg-amber-50" title="Get notified about calls and messages" @click="turnOnAlerts">Enable alerts</button>
                <button class="shrink-0 rounded-md px-2.5 py-1.5 font-medium text-slate-600 hover:bg-slate-100" @click="logout">Log out</button>
            </nav>
        </div>
    </header>
    <main class="mx-auto space-y-4 px-3 py-4 sm:space-y-6 sm:px-4 sm:py-6" :class="props.wide ? 'max-w-[1920px]' : 'max-w-xl'">
        <p v-if="flash.success" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ flash.success }}</p>
        <p v-if="flash.error" class="rounded-lg border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800">{{ flash.error }}</p>
        <slot />
    </main>
    <CallWidget />
</template>
