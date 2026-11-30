<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useAuth } from '@/lib/auth';

const props = defineProps({ stats: Object });
const { user, can } = useAuth();
const cards = computed(() => [
    { label: 'Businesses', value: props.stats.businesses },
    { label: 'Active', value: props.stats.active },
    { label: 'Contacted', value: props.stats.contacted },
    { label: 'Users', value: props.stats.users },
].filter((c) => c.value !== null));
</script>

<template>
    <AppLayout title="Home">
        <section class="card">
            <h2 class="text-base font-semibold">Welcome, {{ user.username }}</h2>
            <p class="mt-1 text-sm text-slate-500">
                This is the new version of the system. WhatsApp calls are being moved over next.
            </p>
            <div class="mt-4 flex flex-wrap gap-2">
                <Link v-if="can('businesses.view', 'collector.run')" href="/collector" class="btn-outline">Collector</Link>
                <Link v-if="can('crm.view')" href="/crm" class="btn-outline">CRM</Link>
                <Link v-if="can('inbox.view')" href="/inbox" class="btn-outline">WhatsApp inbox</Link>
                <Link v-if="can('bulk.send')" href="/bulk" class="btn-outline">Bulk WhatsApp</Link>
                <Link v-if="can('templates.manage', 'settings.manage')" href="/templates" class="btn-outline">Templates & settings</Link>
                <Link v-if="can('users.manage')" href="/users" class="btn-outline">Manage users</Link>
                <Link v-if="can('logs.view')" href="/logs" class="btn-outline">Activity log</Link>
            </div>
        </section>
        <section v-if="cards.length" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div v-for="c in cards" :key="c.label" class="card">
                <p class="text-xs font-semibold text-slate-500 uppercase">{{ c.label }}</p>
                <p class="mt-1 text-2xl font-bold tabular-nums">{{ c.value.toLocaleString() }}</p>
            </div>
        </section>
    </AppLayout>
</template>
