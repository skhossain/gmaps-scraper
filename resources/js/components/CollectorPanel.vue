<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { api } from '@/lib/http';
import { useAuth, formatTime } from '@/lib/auth';
import DistrictPicker from '@/components/DistrictPicker.vue';

const props = defineProps({ minDelay: { type: Number, required: true } });
const emit = defineEmits(['saved']); // new businesses were saved -> the table reloads
const { can } = useAuth();

const form = reactive({ businessType: '', delay: props.minDelay, maxResults: 20, jobs: [] });
const error = ref('');
const run = ref(null);
const logs = ref([]);
const worker = ref('ok');
const busy = ref(false);
const logBox = ref(null);

const active = computed(() => ['queued', 'running'].includes(run.value?.status));
const progress = computed(() => run.value?.progress || {});
const pct = computed(() => (progress.value.total ? Math.round((progress.value.current / progress.value.total) * 100) : 0));
const STATUS = { queued: 'Waiting for the worker', running: 'Running', done: 'Finished', stopped: 'Stopped', failed: 'Failed' };
const where = (j) => (j.thana ? `${j.thana}, ${j.district}` : j.district);

let timer = null;
let lastLogId = 0;
let lastSaved = 0;
async function poll() {
    clearTimeout(timer);
    try {
        const params = new URLSearchParams();
        if (lastLogId) params.set('after', lastLogId);
        if (run.value) params.set('run', run.value.id);
        const d = await api('GET', '/api/collector/status?' + params);
        if (d.run && run.value && d.run.id !== run.value.id) { logs.value = []; lastLogId = 0; } // a different run
        const wasActive = active.value;
        run.value = d.run;
        worker.value = d.worker;
        if (d.logs.length) {
            const stick = logBox.value && logBox.value.scrollHeight - logBox.value.scrollTop - logBox.value.clientHeight < 40;
            logs.value.push(...d.logs);
            if (logs.value.length > 500) logs.value.splice(0, logs.value.length - 500);
            lastLogId = d.logs[d.logs.length - 1].id;
            if (stick || !wasActive) nextTick(() => logBox.value && (logBox.value.scrollTop = logBox.value.scrollHeight));
        }
        const saved = d.run?.totals?.saved ?? 0;
        if (saved !== lastSaved || (wasActive && !active.value)) emit('saved');
        lastSaved = saved;
    } catch { /* keep polling */ }
    // Fast while something runs; slowly otherwise, to notice a run someone else started.
    if (!document.hidden) timer = setTimeout(poll, active.value ? 2000 : 15000);
}
const onVisible = () => { if (!document.hidden) poll(); };
onMounted(() => { poll(); document.addEventListener('visibilitychange', onVisible); });
onBeforeUnmount(() => { clearTimeout(timer); document.removeEventListener('visibilitychange', onVisible); });

async function start() {
    error.value = '';
    if (!form.businessType.trim()) return (error.value = 'Enter a business type.');
    if (!form.jobs.length) return (error.value = 'Select at least one district.');
    busy.value = true;
    try {
        await api('POST', '/api/collector/start', { ...form, delay: Math.max(props.minDelay, Number(form.delay) || props.minDelay) });
        logs.value = [];
        lastLogId = 0;
        run.value = null;
        await poll();
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
async function stop() {
    await api('POST', '/api/collector/stop').catch((e) => (error.value = e.message));
    poll();
}
const LEVEL = { info: 'text-slate-300', success: 'text-emerald-400', warn: 'text-amber-300', error: 'text-red-400' };
</script>

<template>
    <div class="grid gap-6 lg:grid-cols-5">
        <section v-if="can('collector.run')" class="card lg:col-span-2">
            <h2 class="mb-4 text-base font-semibold">New search</h2>
            <div class="space-y-4">
                <div>
                    <label for="businessType" class="mb-1 block text-sm font-medium">Business type</label>
                    <input id="businessType" v-model="form.businessType" class="input" placeholder="e.g. Tiles showroom" :disabled="active" />
                </div>
                <DistrictPicker v-model="form.jobs" :disabled="active" />
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-sm font-medium">Delay per listing (s)</label>
                        <input v-model.number="form.delay" type="number" :min="minDelay" step="1" class="input" :disabled="active" />
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium">Max listings</label>
                        <input v-model.number="form.maxResults" type="number" min="1" max="200" step="1" class="input" :disabled="active" />
                    </div>
                </div>
                <p class="text-xs text-slate-500">
                    Longer delays lower the chance of Google asking for verification and keep the server load low. The minimum
                    {{ minDelay }} seconds is set in <Link href="/templates" class="text-brand-600 hover:underline">settings</Link>.
                </p>
                <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
                <div class="flex gap-2">
                    <button class="btn-primary" :disabled="active || busy" @click="start">Start scraping</button>
                    <button class="btn-outline" :disabled="!active || run?.stop_requested" @click="stop">Stop</button>
                </div>
            </div>
        </section>

        <section class="card" :class="can('collector.run') ? 'lg:col-span-3' : 'lg:col-span-5'">
            <div class="mb-3 flex items-baseline justify-between gap-2">
                <h2 class="text-base font-semibold">
                    Progress
                    <span v-if="run" class="ml-2 rounded-full px-2.5 py-0.5 text-xs font-medium"
                        :class="active ? 'bg-brand-50 text-brand-700' : run.status === 'failed' ? 'bg-red-50 text-red-700' : 'bg-slate-100 text-slate-600'">{{ STATUS[run.status] }}</span>
                </h2>
                <span class="text-sm text-slate-500">{{ progress.current || 0 }} / {{ progress.total || 0 }} listings</span>
            </div>
            <p v-if="worker === 'offline'" class="mb-3 rounded-lg bg-red-50 p-2.5 text-sm text-red-800">
                The collector worker is not running, so nothing will happen. Start it on the server: <code>node collector-worker/worker.js</code> (see README).
            </p>
            <p v-else-if="worker === 'waiting'" class="mb-3 rounded-lg bg-amber-50 p-2.5 text-sm text-amber-900">Waiting for the collector worker to pick this up...</p>
            <div class="h-2 overflow-hidden rounded-full bg-slate-100"><div class="h-full bg-brand-600 transition-all" :style="{ width: pct + '%' }"></div></div>
            <div class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm text-slate-600">
                <span>Saved <strong>{{ run?.totals?.saved ?? 0 }}</strong></span>
                <span>Skipped <strong>{{ run?.totals?.skipped ?? 0 }}</strong></span>
                <span>Duplicates <strong>{{ run?.totals?.duplicates ?? 0 }}</strong></span>
            </div>
            <div v-if="run && run.jobs.length > 1" class="mt-3 rounded-lg bg-slate-50 p-2.5 text-xs text-slate-600">
                <p v-if="active"><b>Now:</b> {{ where(run.jobs[run.current_job] || run.jobs[0]) }} ({{ run.current_job + 1 }}/{{ run.jobs.length }})</p>
                <p v-if="active && run.current_job + 1 < run.jobs.length"><b>Next:</b> {{ run.jobs.slice(run.current_job + 1, run.current_job + 6).map(where).join(', ') }}{{ run.jobs.length - run.current_job - 1 > 5 ? ` +${run.jobs.length - run.current_job - 6} more` : '' }}</p>
                <p v-if="!active">{{ run.jobs.length }} locations: {{ run.jobs.slice(0, 6).map(where).join(', ') }}{{ run.jobs.length > 6 ? '...' : '' }}</p>
            </div>
            <div ref="logBox" class="mt-3 h-72 overflow-y-auto rounded-lg bg-[#1f2a28] p-3 font-mono text-xs leading-relaxed">
                <div v-if="!logs.length" class="text-slate-400">Logs will appear here once a search starts.</div>
                <div v-for="l in logs" :key="l.id" :class="LEVEL[l.level] || LEVEL.info">{{ formatTime(l.created_at, { timeStyle: 'medium' }) }}  {{ l.message }}</div>
            </div>
        </section>
    </div>
</template>
