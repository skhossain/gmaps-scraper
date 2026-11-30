<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useAuth, formatTime } from '@/lib/auth';

const props = defineProps({ users: Array, permissions: Array, presets: Object });
const { user: me } = useAuth();

const groups = computed(() => {
    const g = {};
    props.permissions.forEach((p) => (g[p.group] ||= []).push(p));
    return g;
});
const labelOf = computed(() => Object.fromEntries(props.permissions.map((p) => [p.key, p.label])));
// A non-admin user manager can only hand out what they have themselves.
// Only an admin gives or changes permissions; other managers add users (with none) and reset passwords.
const isAdmin = computed(() => me.value.role === 'admin');
const canGrant = () => isAdmin.value;

const editing = ref(null); // the user whose access is being edited, or null = "Add user"
const form = useForm({ username: '', password: '', role: 'user', permissions: me.value.role === 'admin' ? [...props.presets.agent] : [] });

function startEdit(u) {
    editing.value = u;
    form.clearErrors();
    form.role = u.role;
    form.permissions = u.role === 'admin' ? [] : [...u.permissions];
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
function cancelEdit() {
    editing.value = null;
    form.reset();
    form.clearErrors();
}
function submit() {
    const opts = { preserveScroll: true, onSuccess: () => cancelEdit() };
    if (editing.value) form.transform((d) => ({ role: d.role, permissions: d.permissions })).put(`/users/${editing.value.id}/access`, opts);
    else form.transform((d) => d).post('/users', opts);
}
const preset = (name) => (form.permissions = (props.presets[name] || []).filter(canGrant));

function resetPassword(u) {
    const password = prompt(`New temporary password for ${u.username} (min 8 characters).\nThey will have to choose their own at next sign-in.`);
    if (!password) return;
    router.put(`/users/${u.id}/password`, { password }, { preserveScroll: true, onError: (e) => alert(Object.values(e)[0]) });
}
function remove(u) {
    if (confirm(`Delete user "${u.username}"? Their activity log stays.`)) router.delete(`/users/${u.id}`, { preserveScroll: true });
}
</script>

<template>
    <AppLayout title="Users">
        <div class="grid gap-6 lg:grid-cols-5">
            <section class="card lg:col-span-2">
                <h2 class="mb-4 text-base font-semibold">{{ editing ? `Edit access: ${editing.username}` : 'Add user' }}</h2>
                <form class="space-y-4" @submit.prevent="submit">
                    <template v-if="!editing">
                        <div>
                            <input v-model="form.username" class="input" placeholder="Username" autocomplete="off" autocapitalize="none" required />
                            <p v-if="form.errors.username" class="mt-1 text-sm text-red-600">{{ form.errors.username }}</p>
                        </div>
                        <div>
                            <input v-model="form.password" type="password" class="input" placeholder="Temporary password (min 8 chars)" autocomplete="new-password" required />
                            <p v-if="form.errors.password" class="mt-1 text-sm text-red-600">{{ form.errors.password }}</p>
                        </div>
                    </template>
                    <p v-if="!isAdmin" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">The new user starts without permissions. Only an admin can give or change permissions.</p>
                    <div v-if="isAdmin">
                        <select v-model="form.role" class="input">
                            <option value="user">User (only the permissions ticked below)</option>
                            <option value="admin" :disabled="me.role !== 'admin'">Admin (everything)</option>
                        </select>
                        <p v-if="form.errors.role" class="mt-1 text-sm text-red-600">{{ form.errors.role }}</p>
                    </div>
                    <div v-if="isAdmin && form.role === 'user'">
                        <div class="mb-2 flex flex-wrap items-center gap-2 text-xs">
                            <span class="font-semibold text-slate-400 uppercase">Presets</span>
                            <button type="button" class="rounded-full border border-slate-300 px-2.5 py-1 hover:bg-slate-50" @click="preset('agent')">Call / chat agent</button>
                            <button type="button" class="rounded-full border border-slate-300 px-2.5 py-1 hover:bg-slate-50" @click="preset('collector')">Data collector</button>
                            <button type="button" class="rounded-full border border-slate-300 px-2.5 py-1 hover:bg-slate-50" @click="preset('viewer')">Viewer</button>
                            <button type="button" class="rounded-full border border-slate-300 px-2.5 py-1 hover:bg-slate-50" @click="form.permissions = []">Clear</button>
                        </div>
                        <div class="space-y-3">
                            <fieldset v-for="(items, group) in groups" :key="group" class="rounded-lg border border-slate-200 p-3">
                                <legend class="px-1 text-xs font-semibold text-slate-500 uppercase">{{ group }}</legend>
                                <label v-for="p in items" :key="p.key" class="flex items-start gap-2 py-1 text-sm" :class="{ 'opacity-50': !canGrant(p.key) }">
                                    <input v-model="form.permissions" type="checkbox" :value="p.key" :disabled="!canGrant(p.key)" class="mt-0.5 h-4 w-4 accent-brand-600" />
                                    <span>{{ p.label }}<span v-if="p.paid" class="ml-1.5 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 uppercase" title="Meta charges for this">Meta charges</span></span>
                                </label>
                            </fieldset>
                        </div>
                        <p v-if="form.errors.permissions" class="mt-1 text-sm text-red-600">{{ form.errors.permissions }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button class="btn-primary" :disabled="form.processing">{{ editing ? 'Save access' : 'Create user' }}</button>
                        <button v-if="editing" type="button" class="btn-outline" @click="cancelEdit">Cancel</button>
                    </div>
                </form>
            </section>

            <section class="card lg:col-span-3">
                <h2 class="mb-4 text-base font-semibold">All users</h2>
                <ul class="divide-y divide-slate-100">
                    <li v-for="u in users" :key="u.id" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0">
                            <p class="font-medium">
                                {{ u.username }}
                                <span v-if="u.id === me.id" class="text-xs text-slate-400">(you)</span>
                                <span class="ml-1 rounded-full px-2 py-0.5 text-xs font-semibold" :class="u.role === 'admin' ? 'bg-brand-600 text-white' : 'bg-slate-100 text-slate-600'">{{ u.role === 'admin' ? 'Admin' : 'User' }}</span>
                                <span v-if="u.must_change_password" class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">must set password</span>
                            </p>
                            <p class="mt-1 text-xs text-slate-500">
                                <template v-if="u.role === 'admin'">All permissions</template>
                                <template v-else-if="u.permissions.length">{{ u.permissions.map((k) => labelOf[k] || k).join(' · ') }}</template>
                                <span v-else class="text-red-600">No permissions</span>
                            </p>
                            <p class="mt-0.5 text-xs text-slate-400">Created {{ formatTime(u.created_at) }}</p>
                        </div>
                        <div class="flex shrink-0 gap-3 text-sm">
                            <button v-if="isAdmin" class="font-medium text-brand-600 hover:underline" @click="startEdit(u)">Edit access</button>
                            <!-- only an admin touches an admin account (the server enforces it too) -->
                            <button v-if="isAdmin || u.role !== 'admin'" class="font-medium text-brand-600 hover:underline" @click="resetPassword(u)">Reset password</button>
                            <button v-if="u.id !== me.id && (isAdmin || u.role !== 'admin')" class="font-medium text-red-600 hover:underline" @click="remove(u)">Delete</button>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>
