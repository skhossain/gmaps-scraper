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
