<script setup>
// Pick the chats a message is sent to. Only chats with an open 24-hour window can receive it.
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { api } from '@/lib/http';

const props = defineProps({ message: { type: Object, required: true } });
const emit = defineEmits(['close', 'sent']);

const search = ref('');
const chats = ref(null);
const state = reactive({}); // wa_id -> 'sending' | 'sent'
const error = ref('');
let request = 0;
let timer;

async function load() {
    const mine = ++request;
    try {
        const d = await api('GET', '/api/inbox/conversations?limit=100&search=' + encodeURIComponent(search.value.trim()));
        if (mine === request) chats.value = d.conversations;
    } catch (e) {
        if (mine === request) { chats.value = []; error.value = e.message; }
    }
}
const onSearch = () => { clearTimeout(timer); timer = setTimeout(load, 250); };
const titleOf = (c) => c.business_name || c.name || '+' + c.wa_id;

async function send(c) {
    if (state[c.wa_id]) return;
    state[c.wa_id] = 'sending';
    error.value = '';
    try {
        const d = await api('POST', `/api/inbox/messages/${props.message.id}/forward`, { to: c.wa_id });
        state[c.wa_id] = 'sent';
        emit('sent', d);
    } catch (e) {
        delete state[c.wa_id];
        error.value = `${titleOf(c)}: ${e.message}`;
    }
}

const onKey = (e) => e.key === 'Escape' && emit('close');
onMounted(() => { load(); window.addEventListener('keydown', onKey); });
onBeforeUnmount(() => { clearTimeout(timer); window.removeEventListener('keydown', onKey); });
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/50 sm:items-center sm:p-4" @click.self="emit('close')">
            <div class="flex max-h-[85dvh] w-full flex-col rounded-t-2xl bg-white shadow-xl sm:max-w-md sm:rounded-2xl" role="dialog" aria-modal="true" aria-label="Forward message">
                <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3">
                    <h2 class="font-semibold">Forward to</h2>
                    <button type="button" class="btn-outline" @click="emit('close')">Done</button>
                </div>
                <div class="space-y-2 px-4 py-2">
                    <p class="line-clamp-2 rounded-lg bg-slate-100 px-3 py-1.5 text-sm [overflow-wrap:anywhere] text-slate-600">{{ message.body || `[${message.type}]` }}</p>
                    <input v-model="search" class="input w-full" placeholder="Search name or number" @input="onSearch" />
                    <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
                </div>
                <ul class="min-h-0 flex-1 overflow-y-auto pb-[env(safe-area-inset-bottom)]">
                    <li v-if="chats === null" class="px-4 py-3 text-sm text-slate-500">Loading...</li>
                    <li v-else-if="!chats.length" class="px-4 py-3 text-sm text-slate-500">No chats found.</li>
                    <li v-for="c in chats || []" :key="c.wa_id" class="flex items-center gap-3 border-t border-slate-100 px-4 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium">{{ titleOf(c) }}</p>
                            <p class="truncate text-xs text-slate-500">+{{ c.wa_id }}<template v-if="!c.window_open"> · free window closed</template></p>
                        </div>
                        <span v-if="state[c.wa_id] === 'sent'" class="text-sm font-medium text-emerald-700">Sent ✓</span>
                        <button v-else type="button" class="btn bg-emerald-600 text-white hover:bg-emerald-700 disabled:opacity-40" :disabled="!c.window_open || state[c.wa_id] === 'sending'" @click="send(c)">{{ state[c.wa_id] === 'sending' ? 'Sending...' : 'Send' }}</button>
                    </li>
                </ul>
            </div>
        </div>
    </Teleport>
</template>
