<script setup>
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import TeachDialog from '@/components/TeachDialog.vue';
import { api } from '@/lib/http';
import { formatTime } from '@/lib/auth';

const props = defineProps({ questions: Array, examples: Array, types: Object, perPrompt: Number });

const tab = ref('questions');
const showResolved = ref(false);
const openQuestions = computed(() => props.questions.filter((q) => !q.resolved_at));
const shownQuestions = computed(() => (showResolved.value ? props.questions : openQuestions.value));
const typeFilter = ref('');
const shownExamples = computed(() => {
    if (!typeFilter.value) return props.examples;
    if (typeFilter.value === '-') return props.examples.filter((e) => !e.types);
    return props.examples.filter((e) => (e.types || '').split(' ').includes(typeFilter.value));
});
const RESOLUTION = { answered: 'Answered', knowledge: 'Added to knowledge file', ignored: 'Ignored' };

const teaching = ref(null); // the example in the dialog
const reload = () => router.reload({ only: ['questions', 'examples'] });
function answer(q) {
    teaching.value = { question: q.topic, answer: '', types: q.types, question_id: q.id };
}
async function resolve(q, resolution) {
    await api('POST', `/api/ai-questions/${q.id}/resolve`, { resolution }).catch((e) => alert(e.message));
    reload();
}
async function remove(e) {
    if (!confirm('Delete this example? The AI stops using it.')) return;
    await api('DELETE', `/api/ai-examples/${e.id}`).catch((err) => alert(err.message));
    reload();
}
function saved() {
    teaching.value = null;
    reload();
}
</script>

<template>
    <AppLayout title="AI training">
        <nav class="-mb-1 flex gap-1 border-b border-slate-200">
            <button v-for="t in [{ id: 'questions', label: `Questions it could not answer (${openQuestions.length})` }, { id: 'examples', label: `Taught answers (${examples.length})` }]" :key="t.id"
                class="-mb-px border-b-2 px-4 py-2 text-sm font-medium" :class="tab === t.id ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800'" @click="tab = t.id">{{ t.label }}</button>
        </nav>

        <section v-if="tab === 'questions'" class="space-y-3">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <p class="text-slate-500">Questions customers asked that the knowledge file does not answer, most asked first. Answer one here (it becomes a taught answer), or add it to <code>knowledge.md</code> and mark it done.</p>
                <label class="ml-auto flex items-center gap-1.5"><input v-model="showResolved" type="checkbox" class="h-4 w-4 accent-brand-600" /> Show done (30 days)</label>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white">
                <ul class="divide-y divide-slate-100">
                    <li v-for="q in shownQuestions" :key="q.id" class="grid gap-2 px-4 py-3 text-sm lg:grid-cols-[4rem_1fr_auto] lg:items-center" :class="{ 'opacity-60': q.resolved_at }">
                        <span class="text-lg font-semibold text-amber-700" title="Customers who asked">{{ q.asked }}×</span>
                        <span>
                            <span class="block font-medium break-words">{{ q.topic }}</span>
                            <span class="text-xs text-slate-500">
                                <span v-if="q.types" class="font-mono">{{ q.types }} · </span>last asked {{ formatTime(q.last_asked_at) }}
                                <template v-if="q.last_wa_id"> by <Link :href="`/inbox?wa=${q.last_wa_id}`" class="text-brand-700 hover:underline">+{{ q.last_wa_id }}</Link></template>
                                <template v-if="q.resolved_at"> · {{ RESOLUTION[q.resolution] || 'Done' }}</template>
                            </span>
                        </span>
                        <span class="flex flex-wrap gap-2">
                            <template v-if="!q.resolved_at">
                                <button class="btn-primary" @click="answer(q)">⭐ Answer</button>
                                <button class="btn-outline" title="You added the answer to knowledge.md" @click="resolve(q, 'knowledge')">In knowledge file</button>
                                <button class="btn-outline" @click="resolve(q, 'ignored')">Ignore</button>
                            </template>
                            <button v-else-if="q.resolution !== 'answered'" class="btn-outline" @click="resolve(q, null)">Open again</button>
                        </span>
                    </li>
                </ul>
                <p v-if="!shownQuestions.length" class="p-6 text-center text-sm text-slate-500">No unanswered questions.</p>
            </div>
        </section>

        <section v-else class="space-y-3">
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <p class="text-slate-500">The AI follows these answers for customers of their business types (up to the {{ perPrompt }} newest per answer). Save more with ⭐ on your messages in the inbox.</p>
                <select v-model="typeFilter" class="input ml-auto w-auto">
                    <option value="">All business types</option>
                    <option value="-">For every customer</option>
                    <option v-for="(label, t) in types" :key="t" :value="t">{{ t }} · {{ label }}</option>
                </select>
                <button class="btn-primary" @click="teaching = { question: '', answer: '', types: typeFilter && typeFilter !== '-' ? typeFilter : null }">+ Add</button>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white">
                <ul class="divide-y divide-slate-100">
                    <li v-for="e in shownExamples" :key="e.id" class="space-y-1 px-4 py-3 text-sm">
                        <div class="flex flex-wrap items-center gap-2 text-xs text-slate-500">
                            <span class="rounded-full bg-slate-100 px-2 py-0.5 font-mono font-semibold text-slate-700">{{ e.types || 'Every customer' }}</span>
                            <span>{{ formatTime(e.created_at) }}<template v-if="e.by"> · {{ e.by }}</template></span>
                            <Link v-if="e.wa_id" :href="`/inbox?wa=${e.wa_id}`" class="text-brand-700 hover:underline">from chat</Link>
                            <span class="ml-auto flex gap-3">
                                <button class="hover:text-brand-700" @click="teaching = e">Edit</button>
                                <button class="hover:text-red-600" @click="remove(e)">Delete</button>
                            </span>
                        </div>
                        <p class="break-words whitespace-pre-line"><span class="font-semibold text-slate-500">Customer:</span> {{ e.question }}</p>
                        <p class="break-words whitespace-pre-line"><span class="font-semibold text-emerald-700">Our answer:</span> {{ e.answer }}</p>
                    </li>
                </ul>
                <p v-if="!shownExamples.length" class="p-6 text-center text-sm text-slate-500">No taught answers yet.</p>
            </div>
        </section>

        <TeachDialog v-if="teaching" :example="teaching" :types="types" :title="teaching.question_id ? 'Answer this question' : teaching.id ? 'Edit taught answer' : 'Teach the AI'" @close="teaching = null" @saved="saved" />
    </AppLayout>
</template>
