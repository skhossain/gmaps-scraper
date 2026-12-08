import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/** The signed-in user and a permission check: can('users.manage'), can('a', 'b') = either. */
export function useAuth() {
    const page = usePage();
    const user = computed(() => page.props.auth?.user ?? null);
    const can = (...keys) => !!user.value && (user.value.role === 'admin' || keys.some((k) => user.value.permissions.includes(k)));
    return { user, can };
}

/** Date/time in the viewer's local time zone. */
export function formatTime(value, options = { dateStyle: 'medium', timeStyle: 'short' }) {
    if (!value) return '';
    const d = new Date(value);
    return isNaN(d) ? String(value) : d.toLocaleString([], options);
}

/** "Today, 7:04 AM", "Yesterday, 9:59 AM", then "5/12/2026, 7:04 AM" (day/month/year). */
export function formatMessageTime(value) {
    const d = new Date(value);
    if (!value || isNaN(d)) return '';
    const now = new Date();
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
    const day = d.toDateString() === now.toDateString() ? 'Today'
        : d.toDateString() === yesterday.toDateString() ? 'Yesterday'
        : `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear()}`;
    return `${day}, ${formatTime(d, { timeStyle: 'short' })}`;
}
