<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { callState, answer, reject, dismiss, hangup, toggleMute, toggleSpeaker, canSwitchSpeaker } from '@/lib/calls';

// The floating call panel (a bottom sheet on phones), on every page.
const visibleRinging = computed(() => (callState.current ? [] : callState.ringing.filter((r) => !callState.dismissed.has(r.callId))));
const show = computed(() => !!callState.current || visibleRinging.value.length > 0 || !!callState.error || !!callState.notice);

const elapsed = ref('0:00');
let timer;
watch(() => callState.current?.state, (s) => {
    clearInterval(timer);
    if (s !== 'active') return;
    const tick = () => {
        const sec = Math.floor((Date.now() - callState.current.answeredAt) / 1000);
        elapsed.value = `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`;
    };
    tick();
    timer = setInterval(tick, 1000);
}, { immediate: true });
onBeforeUnmount(() => clearInterval(timer));
const status = computed(() => ({ outgoing: 'Calling...', connecting: 'Connecting...', active: elapsed.value })[callState.current?.state] || '');
</script>

<template>
    <div v-if="show" class="fixed inset-x-0 bottom-0 z-50 sm:inset-x-auto sm:right-4 sm:bottom-4 sm:w-80">
        <div class="m-2 rounded-2xl border border-slate-200 bg-white p-4 shadow-2xl sm:m-0">
            <div v-if="callState.current">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">☎</div>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold">{{ callState.current.name }}</p>
                        <p class="text-sm text-slate-500 tabular-nums">{{ status }}<span v-if="callState.current.recording" class="ml-2 text-xs font-semibold text-red-600" title="This call is being recorded">● REC</span></p>
                    </div>
                </div>
                <div class="mt-3 flex gap-2">
                    <button v-if="canSwitchSpeaker() && callState.current.state === 'active'" class="btn-outline flex-1" @click="toggleSpeaker">{{ callState.speaker ? 'Earpiece' : 'Speaker' }}</button>
                    <button v-if="callState.current.state === 'active'" class="btn-outline flex-1" @click="toggleMute">{{ callState.current.muted ? 'Unmute' : 'Mute' }}</button>
                    <button class="btn flex-1 bg-red-600 text-white hover:bg-red-700" @click="hangup">{{ callState.current.state === 'outgoing' ? 'Cancel' : 'Hang up' }}</button>
                </div>
            </div>
            <div v-for="(r, i) in visibleRinging" :key="r.callId" :class="{ 'mt-3 border-t border-slate-100 pt-3': i }">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 animate-pulse items-center justify-center rounded-full bg-emerald-600 text-white">☎</div>
                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-semibold text-emerald-700 uppercase">Incoming WhatsApp call</p>
                        <p class="truncate font-semibold">{{ r.name }}</p>
                        <p class="text-xs text-slate-500">+{{ r.waId }}</p>
                    </div>
                    <button class="self-start text-xl leading-none text-slate-400 hover:text-slate-600" title="Stop ringing on this device" @click="dismiss(r.callId)">&times;</button>
                </div>
                <div class="mt-3 flex gap-2">
                    <button class="btn flex-1 bg-red-600 text-white hover:bg-red-700" @click="reject(r.callId)">Reject</button>
                    <button class="btn flex-1 bg-emerald-600 text-white hover:bg-emerald-700" @click="answer(r.callId)">Answer</button>
                </div>
            </div>
            <p v-if="callState.notice" class="flex items-center gap-2 text-sm text-slate-700"><span class="text-emerald-600">☎</span>{{ callState.notice }}</p>
            <p v-if="callState.error" class="mt-2 flex items-start justify-between gap-2 text-sm text-red-600">
                <span>{{ callState.error }}</span>
                <button class="text-slate-400" @click="callState.error = ''">&times;</button>
            </p>
        </div>
    </div>
</template>
