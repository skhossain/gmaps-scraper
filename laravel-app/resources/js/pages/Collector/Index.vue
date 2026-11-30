<script setup>
import { ref } from 'vue';
import AppLayout from '@/layouts/AppLayout.vue';
import CollectorPanel from '@/components/CollectorPanel.vue';
import BusinessTable from '@/components/BusinessTable.vue';
import { useAuth } from '@/lib/auth';

const props = defineProps({ settings: Object, types: Array, templates: Array, lastTemplateId: Number });
const { can } = useAuth();
const table = ref(null);
</script>

<template>
    <AppLayout title="Business Collector">
        <CollectorPanel :min-delay="settings.minDelay" @saved="table?.load()" />
        <BusinessTable v-if="can('businesses.view')" ref="table" :initial="props" />
    </AppLayout>
</template>
