// Push notifications for this device: web push in browsers / the installed PWA, FCM inside the Capacitor app.
import { ref } from 'vue';
import { api } from '@/lib/http';

/** True when the "Enable alerts" button should show (permission not given yet). */
export const alertsNeeded = ref(false);

const isNative = () => !!window.Capacitor?.isNativePlatform?.();
const store = { get: (k) => { try { return localStorage.getItem(k); } catch { return null; } }, set: (k, v) => { try { localStorage.setItem(k, v); } catch { /* private mode */ } } };
const b64ToBytes = (b64) => {
    const s = atob((b64 + '='.repeat((4 - (b64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(s, (c) => c.charCodeAt(0));
};
const swReady = () => ('serviceWorker' in navigator ? navigator.serviceWorker.ready : Promise.resolve(null));

/**
 * Registers this device. `fromClick`: browsers only show the permission prompt after a tap, so without a
 * click this only refreshes an existing subscription, or shows the "Enable alerts" button.
 */
export async function enablePush(fromClick = false) {
    if (isNative()) return enableNative(fromClick);
    if (!('PushManager' in window) || !window.Notification) {
        if (fromClick) throw new Error(/iPhone|iPad/.test(navigator.userAgent)
            ? 'On iPhone: tap Share → "Add to Home Screen", open the app from there, then enable alerts.'
            : 'This browser does not support notifications.');
        return;
    }
    if (Notification.permission === 'default' && !fromClick) { alertsNeeded.value = true; return; }
    if ((await Notification.requestPermission()) !== 'granted') {
        alertsNeeded.value = true;
        if (fromClick) throw new Error('Notifications are blocked. Allow them in the browser/site settings.');
        return;
    }
    const reg = await swReady();
    const { publicKey } = await api('GET', '/api/push/config');
    let sub = await reg.pushManager.getSubscription();
    if (sub && store.get('pushKey') !== publicKey) { await sub.unsubscribe(); sub = null; } // server key changed
    sub ||= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(publicKey) });
    const j = sub.toJSON();
    await api('POST', '/api/push/subscribe', { kind: 'web', endpoint: j.endpoint, keys: j.keys });
    store.set('pushKey', publicKey);
    alertsNeeded.value = false;
}

// Capacitor app: Firebase Cloud Messaging through @capacitor/push-notifications.
async function enableNative(fromClick) {
    const P = window.Capacitor?.Plugins?.PushNotifications;
    if (!P) return;
    // An app built without Firebase (no google-services.json) would crash on register(): skip push there.
    const s = await window.Capacitor?.Plugins?.CallAlerts?.status().catch(() => null);
    if (s && s.push === false) {
        alertsNeeded.value = false;
        if (fromClick) throw new Error('This app was built without Firebase (google-services.json), so notifications and the call screen are off.');
        return;
    }
    let perm = await P.checkPermissions();
    if (perm.receive === 'prompt' && !fromClick) { alertsNeeded.value = true; return; }
    if (perm.receive !== 'granted') perm = await P.requestPermissions();
    if (perm.receive !== 'granted') {
        alertsNeeded.value = true;
        if (fromClick) throw new Error('Notifications are turned off for this app in the phone settings.');
        return;
    }
    await P.createChannel?.({ id: 'calls', name: 'Calls', importance: 5, visibility: 1, vibration: true }).catch(() => {});
    await P.createChannel?.({ id: 'messages', name: 'Messages', importance: 4 }).catch(() => {});
    await P.removeAllListeners?.();
    P.addListener('registration', (t) => { store.set('fcmToken', t.value); api('POST', '/api/push/subscribe', { kind: 'fcm', endpoint: t.value }).catch(console.error); });
    P.addListener('registrationError', (e) => console.error('FCM registration failed', e));
    P.addListener('pushNotificationActionPerformed', (a) => { const url = a.notification?.data?.url; if (url?.startsWith('/')) location.href = url; });
    await P.register();
    alertsNeeded.value = false;
    if (fromClick) await checkCallScreen();
}

/** Android 14+ asks the user to allow full-screen notifications; without it a call only shows as a banner. */
async function checkCallScreen() {
    const C = window.Capacitor?.Plugins?.CallAlerts;
    if (!C) return;
    const s = await C.status().catch(() => null);
    if (s && !s.fullScreen && confirm('To ring full screen for incoming calls (even when the phone is locked), allow "full-screen notifications" for this app.\n\nOpen the setting now?')) {
        await C.openFullScreenSettings();
    } else if (s && !s.batteryUnrestricted && confirm('So calls arrive on time, let this app run without battery restrictions.\n\nOpen the battery setting now?')) {
        await C.openBatterySettings();
    }
}

/** On logout: this device should stop getting this user's notifications. */
export async function disablePush() {
    if (isNative()) {
        const token = store.get('fcmToken');
        if (token) await api('POST', '/api/push/unsubscribe', { endpoint: token }).catch(() => {});
        return;
    }
    const reg = await navigator.serviceWorker?.getRegistration();
    const sub = await reg?.pushManager?.getSubscription();
    if (sub) {
        await api('POST', '/api/push/unsubscribe', { endpoint: sub.endpoint }).catch(() => {});
        await sub.unsubscribe().catch(() => {});
    }
}
