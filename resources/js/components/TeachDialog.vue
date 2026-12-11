<script setup>
// Saves a question and our answer as an example the AI learns from, for customers of the chosen business types.
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { api } from '@/lib/http';

const props = defineProps({
    // { id?, question, answer, types: 'SCH HSP' | null, wa_id?, question_id? }: with id the example is edited.
    example: { type: Object, required: true },
    types: { type: Object, default: () => ({}) }, // business type => label, from the knowledge file
    title: { type: String, default: 'Teach the AI' },
});
const emit = defineEmits(['close', 'saved']);

const form = reactive({ question: props.example.question || '', answer: props.example.answer || '', types: (props.example.types || '').split(' ').filter(Boolean) });
const saving = ref(false);
const error = ref('');

async function save() {
    if (!form.question.trim() || !form.answer.trim() || saving.value) return;
    saving.value = true;
    error.value = '';
    try {
        const payload = { question: form.question.trim(), answer: form.answer.trim(), types: form.types };
        const d = props.example.id
            ? await api('PUT', `/api/ai-examples/${props.example.id}`, payload)
            : await api('POST', '/api/ai-examples', { ...payload, wa_id: props.example.wa_id || null, question_id: props.example.question_id || null });
        emit('saved', d.example);
    } catch (e) {
        error.value = e.message;
    } finally {
        saving.value = false;
    }
}

const onKey = (e) => e.key === 'Escape' && emit('close');
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/50 sm:items-center sm:p-4">
            <div class="flex max-h-[90dvh] w-full flex-col rounded-t-2xl bg-white shadow-xl sm:max-w-xl sm:rounded-2xl" role="dialog" aria-modal="true" :aria-label="title">
                <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
                    <h2 class="font-semibold">⭐ {{ title }}</h2>
                    <button type="button" class="btn-outline shrink-0" @click="emit('close')">Close</button>
                </div>
                <div class="space-y-3 overflow-y-auto px-4 py-3 text-sm">
                    <p class="text-xs text-slate-500">
                        The AI answers customers of these businesses like this. Write it so it fits every such customer: leave out names and one-off deals.
                        Prices and links always come from the knowledge file and settings, never from here.
                    </p>
                    <div>
                        <label class="mb-1 block font-medium">The customer asks</label>
                        <textarea v-model="form.question" rows="3" maxlength="2000" class="input w-full resize-y"></textarea>
                    </div>
                    <div>
                        <label class="mb-1 block font-medium">Our answer</label>
                        <textarea v-model="form.answer" rows="5" maxlength="4000" class="input w-full resize-y"></textarea>
                    </div>
                    <div>
                        <p class="mb-1 font-medium">For customers of <span class="font-normal text-slate-500">(none ticked: every customer)</span></p>
                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                            <label v-for="(label, type) in types" :key="type" class="flex items-center gap-1.5" :title="label">
                                <input v-model="form.types" type="checkbox" :value="type" class="h-4 w-4 accent-brand-600" />
                                <span class="font-mono text-xs font-semibold">{{ type }}</span>
                                <span class="max-w-48 truncate text-xs text-slate-500">{{ label }}</span>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="flex items-center justify-between gap-2 border-t border-slate-100 px-4 py-3">
                    <span class="text-xs text-red-600">{{ error }}</span>
                    <button type="button" class="btn-primary" :disabled="!form.question.trim() || !form.answer.trim() || saving" @click="save">{{ saving ? 'Saving...' : 'Save' }}</button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
