<script setup>
// The team's notes about one number. The customer never sees them.
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { api } from '@/lib/http';
import { useAuth, formatTime } from '@/lib/auth';

const props = defineProps({ waId: { type: String, required: true }, title: { type: String, required: true } });
const emit = defineEmits(['close', 'changed']);
const { user } = useAuth();

const notes = ref(null);
const text = ref('');
const saving = ref(false);
const error = ref('');
const canDelete = (n) => user.value?.role === 'admin' || n.user_id === user.value?.id;

async function load() {
    try {
        notes.value = (await api('GET', `/api/inbox/${props.waId}/notes`)).notes;
    } catch (e) {
        error.value = e.message;
    }
}
async function save() {
    if (!text.value.trim() || saving.value) return;
    saving.value = true;
    error.value = '';
    try {
        const d = await api('POST', `/api/inbox/${props.waId}/notes`, { note: text.value.trim() });
        text.value = '';
        notes.value = [d.note, ...(notes.value || [])];
        emit('changed', d.conversation);
    } catch (e) {
        error.value = e.message;
    } finally {
        saving.value = false;
    }
}
async function remove(n) {
    if (!confirm('Delete this note?')) return;
    try {
        const d = await api('DELETE', `/api/inbox/notes/${n.id}`);
        notes.value = notes.value.filter((x) => x.id !== n.id);
        emit('changed', d.conversation);
    } catch (e) {
        error.value = e.message;
    }
}

// A half-written note is not thrown away by a stray tap outside the box.
const dismiss = () => { if (!text.value.trim()) emit('close'); };
const onKey = (e) => e.key === 'Escape' && dismiss();
onMounted(() => { load(); window.addEventListener('keydown', onKey); });
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/50 sm:items-center sm:p-4" @click.self="dismiss">
            <div class="flex max-h-[85dvh] w-full flex-col rounded-t-2xl bg-white shadow-xl sm:max-w-lg sm:rounded-2xl" role="dialog" aria-modal="true" aria-label="Notes">
                <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
                    <h2 class="min-w-0 truncate font-semibold">Notes · {{ title }}</h2>
                    <button type="button" class="btn-outline shrink-0" @click="emit('close')">Close</button>
                </div>
                <div class="space-y-2 px-4 py-3">
                    <textarea v-model="text" rows="3" maxlength="4000" class="input w-full resize-y" placeholder="Write a note (only your team sees it)" @keydown.ctrl.enter="save" @keydown.meta.enter="save"></textarea>
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs text-red-600">{{ error }}</span>
                        <button type="button" class="btn shrink-0 bg-emerald-600 text-white hover:bg-emerald-700" :disabled="!text.trim() || saving" @click="save">{{ saving ? 'Saving...' : 'Add note' }}</button>
                    </div>
                </div>
                <ul class="min-h-0 flex-1 space-y-2 overflow-y-auto border-t border-slate-100 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                    <li v-if="notes === null && !error" class="text-sm text-slate-500">Loading...</li>
                    <li v-else-if="notes && !notes.length" class="text-sm text-slate-500">No notes yet.</li>
                    <li v-for="n in notes || []" :key="n.id" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
                        <p class="text-sm [overflow-wrap:anywhere] whitespace-pre-wrap">{{ n.note }}</p>
                        <p class="mt-1 flex items-center justify-between gap-2 text-[11px] text-slate-500">
                            <span>{{ n.user?.username || 'Deleted user' }} · {{ formatTime(n.created_at) }}</span>
                            <button v-if="canDelete(n)" type="button" class="rounded px-1.5 py-1 text-slate-400 hover:text-red-600" title="Delete this note" @click="remove(n)">🗑</button>
                        </p>
                    </li>
                </ul>
            </div>
        </div>
    </Teleport>
</template>
