// Service worker: makes the site installable as an app and shows push notifications
// (incoming WhatsApp calls, new messages) while the app is in the background or closed.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
// Pass-through fetch handler (no offline cache: the app needs the server for everything).
self.addEventListener('fetch', () => {});

self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch { d = { title: 'Notification', body: e.data && e.data.text() }; }
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const kind = d.data && d.data.kind;
    // "Call ended" only replaces an incoming-call notification that is still showing.
    if (kind === 'call-ended' && d.tag) {
      const old = await self.registration.getNotifications({ tag: d.tag });
      old.forEach((n) => n.close());
      if (d.title !== 'Missed WhatsApp call') return;
    }
    // A colleague answered: the ringing notification becomes "Answered by <name>" (quietly).
    if (kind === 'call-claimed' && d.tag) {
      const old = await self.registration.getNotifications({ tag: d.tag });
      old.forEach((n) => n.close());
      if (!old.length) return; // nothing was showing on this device
      return self.registration.showNotification(d.title, { body: d.body || '', tag: d.tag, silent: true, icon: '/icons/icon-192.png', data: { url: d.url || '/' } });
    }
    // An open, focused tab already rings/shows it.
    if (wins.some((w) => w.focused && w.visibilityState === 'visible') && kind !== 'call-ended') return;
    await self.registration.showNotification(d.title || 'Business CRM', {
      body: d.body || '',
      tag: d.tag,
      renotify: !!d.tag,
      requireInteraction: !!d.urgent,
      vibrate: d.urgent ? [400, 200, 400, 200, 400] : [200],
      icon: '/icons/icon-192.png',
      badge: '/icons/icon-192.png',
      data: { url: d.url || '/' },
    });
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = new URL((e.notification.data && e.notification.data.url) || '/', self.location.origin).href;
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const w = wins.find((c) => c.url.startsWith(self.location.origin));
    if (w) { await w.focus(); return w.navigate(url).catch(() => {}); }
    return self.clients.openWindow(url);
  })());
});
