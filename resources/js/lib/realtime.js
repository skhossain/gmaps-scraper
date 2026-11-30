// Page-level realtime subscriptions on top of Laravel Echo (Reverb).
// Inertia remounts layouts and pages on every visit; this keeps exactly one Echo listener per channel+event
// and fans it out to whoever is subscribed right now, so handlers never pile up.
import { echo } from '@laravel/echo-vue';

const handlers = new Map(); // "channel|event" -> Set(callback)

/** on('inbox', 'wa.message', fn) -> returns an unsubscribe function (call it in onBeforeUnmount). */
export function on(channel, event, callback) {
    const key = `${channel}|${event}`;
    if (!handlers.has(key)) {
        handlers.set(key, new Set());
        echo().private(channel).listen('.' + event, (data) => handlers.get(key).forEach((cb) => { try { cb(data); } catch (e) { console.error(e); } }));
    }
    handlers.get(key).add(callback);
    return () => handlers.get(key)?.delete(callback);
}
