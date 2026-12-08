<script setup>
// A chat photo shown over the page. A new tab has no way back in the installed phone app.
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { backCloses } from '@/lib/backClose';

defineProps({ src: { type: String, required: true } });
const emit = defineEmits(['close']);
const zoomed = ref(false);

// The viewer owns one history entry, so the phone's back button closes it instead of leaving the chat.
let closing = false;
const close = () => {
    if (closing) return;
    closing = true;
    history.back();
};
const onKey = (e) => e.key === 'Escape' && close();

let release;
onMounted(() => {
    release = backCloses(() => emit('close'));
    window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => {
    release();
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <Teleport to="body">
        <!-- z-40: the incoming call box (z-50) stays on top. No pinch zoom: it would zoom the whole page and push the buttons off screen. -->
        <div class="fixed inset-0 z-40 flex touch-pan-x touch-pan-y flex-col bg-black/90" role="dialog" aria-modal="true" aria-label="Photo">
            <div class="flex items-center justify-between px-3 pt-[max(0.5rem,env(safe-area-inset-top))] pb-2 text-sm font-medium text-white">
                <button type="button" class="rounded-lg bg-white/15 px-4 py-2 hover:bg-white/25" @click="close">← Back</button>
                <a :href="src" download class="rounded-lg bg-white/15 px-4 py-2 hover:bg-white/25">⬇ Download</a>
            </div>
            <div class="flex min-h-0 flex-1 overflow-auto p-2" @click.self="close">
                <img :src="src" alt="" class="m-auto" :class="zoomed ? 'w-[250%] max-w-none cursor-zoom-out' : 'max-h-full max-w-full cursor-zoom-in'" @click="zoomed = !zoomed" />
            </div>
            <p class="pb-[max(0.5rem,env(safe-area-inset-bottom))] text-center text-xs text-white/60">Tap the photo to zoom</p>
        </div>
    </Teleport>
</template>
