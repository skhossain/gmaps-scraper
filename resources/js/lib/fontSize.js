import { ref } from 'vue';

// Site-wide text size, remembered per device (localStorage). Tailwind sizes are rem-based, so scaling the root
// font size scales the whole interface.
const KEY = 'ui.fontScale';
export const MIN = 80;
export const MAX = 160;
const STEP = 10;

function read() {
    const n = Number(localStorage.getItem(KEY));
    return n >= MIN && n <= MAX ? n : 100;
}

export const fontScale = ref(100);

function apply() {
    document.documentElement.style.fontSize = fontScale.value === 100 ? '' : `${fontScale.value}%`;
}

export function initFontSize() {
    fontScale.value = read();
    apply();
}

export function setFontScale(n) {
    fontScale.value = Math.min(MAX, Math.max(MIN, n));
    localStorage.setItem(KEY, String(fontScale.value));
    apply();
}

export const bigger = () => setFontScale(fontScale.value + STEP);
export const smaller = () => setFontScale(fontScale.value - STEP);
export const resetFont = () => setFontScale(100);
