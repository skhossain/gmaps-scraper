// Lets the back button close an overlay (e.g. the photo viewer) instead of rebuilding the page.
// app.js imports this before Inertia starts: window listeners run in the order they were added, and Inertia must
// not see the "back" that only closes the overlay.
let onBack = null;

window.addEventListener('popstate', (e) => {
    if (!onBack) return;
    e.stopImmediatePropagation();
    const close = onBack;
    onBack = null;
    close();
});

/** Gives the overlay its own history entry. Returns a function to call when the overlay is removed. */
export function backCloses(close) {
    history.pushState(history.state, '');
    onBack = close;
    return () => { if (onBack === close) onBack = null; };
}
