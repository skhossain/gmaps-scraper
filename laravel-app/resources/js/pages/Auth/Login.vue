<script setup>
import { Head, useForm } from '@inertiajs/vue3';

const form = useForm({ username: '', password: '' });
const submit = () => form.post('/login', { onFinish: () => form.reset('password') });
</script>

<template>
    <Head title="Sign in" />
    <main class="mx-auto flex min-h-screen max-w-sm items-center px-4">
        <form class="card w-full space-y-4" @submit.prevent="submit">
            <h1 class="text-lg font-semibold">Business CRM</h1>
            <div>
                <label for="username" class="mb-1 block text-sm font-medium">Username</label>
                <input id="username" v-model="form.username" class="input" autocomplete="username" autocapitalize="none" required autofocus />
            </div>
            <div>
                <label for="password" class="mb-1 block text-sm font-medium">Password</label>
                <input id="password" v-model="form.password" type="password" class="input" autocomplete="current-password" required />
            </div>
            <p v-if="form.errors.username" class="text-sm text-red-600">{{ form.errors.username }}</p>
            <button class="btn-primary w-full" :disabled="form.processing">Sign in</button>
        </form>
    </main>
</template>
