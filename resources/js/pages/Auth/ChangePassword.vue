<script setup>
import { useForm, Link } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';

defineProps({ forced: Boolean });
const form = useForm({ current_password: '', password: '', password_confirmation: '' });
const submit = () => form.put('/password', { onFinish: () => form.reset() });
</script>

<template>
    <AppLayout title="Change password" :wide="false">
        <form class="card space-y-4" @submit.prevent="submit">
            <p v-if="forced" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                Your password was set by someone else (or carried over from the old system). Choose your own password to continue.
            </p>
            <div>
                <label for="current" class="mb-1 block text-sm font-medium">{{ forced ? 'Temporary password' : 'Current password' }}</label>
                <input id="current" v-model="form.current_password" type="password" class="input" autocomplete="current-password" required />
                <p v-if="form.errors.current_password" class="mt-1 text-sm text-red-600">{{ form.errors.current_password }}</p>
            </div>
            <div>
                <label for="new" class="mb-1 block text-sm font-medium">New password (min 8 characters)</label>
                <input id="new" v-model="form.password" type="password" class="input" autocomplete="new-password" required />
                <p v-if="form.errors.password" class="mt-1 text-sm text-red-600">{{ form.errors.password }}</p>
            </div>
            <div>
                <label for="confirm" class="mb-1 block text-sm font-medium">Repeat new password</label>
                <input id="confirm" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" required />
            </div>
            <div class="flex items-center gap-3">
                <button class="btn-primary" :disabled="form.processing">Save password</button>
                <Link v-if="forced" href="/logout" method="post" as="button" class="text-sm text-slate-600 hover:underline">Log out</Link>
            </div>
        </form>
    </AppLayout>
</template>
