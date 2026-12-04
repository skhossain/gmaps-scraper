// WhatsApp calls in the browser/app. One shared store for the whole app (module state survives Inertia page
// changes), so a call keeps going while the agent moves between pages.
//
// Audio goes directly between this device and Meta (WebRTC); the server only relays the SDP offer/answer.
import { reactive, watch } from 'vue';
import { echo } from '@laravel/echo-vue';
import { api, upload } from '@/lib/http';

export const callState = reactive({
    notice: '',       // e.g. "Answered by rahim" when a colleague took the call
    ringing: [],      // [{ callId, waId, name }] incoming calls ringing now
    speaker: false,   // loudspeaker (Android app only; a call starts on the earpiece)
    current: null,    // { callId, direction, waId, name, state: 'outgoing'|'connecting'|'active', answeredAt, muted }
    error: '',
    dismissed: new Set(), // calls this device stopped ringing for (colleagues may still answer)
});

let me = null;
let iceServers = [{ urls: 'stun:stun.l.google.com:19302' }];
let recordingEnabled = true;
let pc = null;
let mic = null;
const pendingRemote = {}; // callId -> Meta's SDP answer that arrived before our POST /api/calls returned
const can = (p) => me && (me.role === 'admin' || me.permissions.includes(p));

/* ---------- ringtone (Web Audio, no file) ---------- */
let audioCtx = null;
const unlockAudio = () => { try { audioCtx ||= new (window.AudioContext || window.webkitAudioContext)(); audioCtx.resume(); } catch { /* no audio */ } };
let ringTimer = null;
function vibrate(p) { if (navigator.userActivation?.hasBeenActive !== false) try { navigator.vibrate?.(p); } catch { /* ignore */ } }
function beep(outgoing) {
    if (audioCtx?.state === 'running') {
        const t = audioCtx.currentTime;
        [0, 0.25].forEach((off) => {
            const o = audioCtx.createOscillator();
            const g = audioCtx.createGain();
            o.frequency.value = outgoing ? 440 : 880;
            o.connect(g);
            g.connect(audioCtx.destination);
            g.gain.setValueAtTime(0.0001, t + off);
            g.gain.exponentialRampToValueAtTime(0.25, t + off + 0.02);
            g.gain.exponentialRampToValueAtTime(0.0001, t + off + 0.2);
            o.start(t + off);
            o.stop(t + off + 0.22);
        });
    }
    if (!outgoing) vibrate([300, 200, 300]);
}
function updateRing() {
    clearInterval(ringTimer);
    ringTimer = null;
    const c = callState.current;
    const incoming = !c && callState.ringing.some((r) => !callState.dismissed.has(r.callId));
    if (incoming || c?.state === 'outgoing') {
        beep(!incoming);
        ringTimer = setInterval(() => beep(!incoming), incoming ? 2000 : 3000);
    } else {
        vibrate(0);
    }
}

/* ---------- WebRTC ---------- */
const remoteAudio = typeof document !== 'undefined' ? Object.assign(document.createElement('audio'), { autoplay: true }) : null;

async function getMic() {
    if (!navigator.mediaDevices?.getUserMedia) throw new Error('Microphone is not available here (the site must be opened over HTTPS).');
    try {
        return await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true }, video: false });
    } catch (e) {
        throw new Error(e.name === 'NotAllowedError' ? 'Microphone permission was denied. Allow it in the browser/app settings.' : 'Could not open the microphone: ' + e.message);
    }
}
function newPeer(stream) {
    const peer = new RTCPeerConnection({ iceServers });
    stream.getTracks().forEach((t) => peer.addTrack(t, stream));
    peer.ontrack = (e) => {
        if (!remoteAudio.isConnected) document.body.append(remoteAudio);
        remoteAudio.srcObject = e.streams[0] || new MediaStream([e.track]);
        remoteAudio.play().catch(() => {});
        rec.addRemote(remoteAudio.srcObject);
    };
    peer.onconnectionstatechange = () => {
        if (peer.connectionState === 'failed' && pc === peer) {
            hangup().then(() => (callState.error = 'Audio connection failed (network/firewall). Try again, or set a TURN server in ICE_SERVERS.'));
        }
    };
    return peer;
}
// Meta takes one complete SDP (no trickle ICE), so wait for our candidates. Do not wait for every STUN probe to
// finish (that alone could take the full timeout): once a public (srflx/relay) candidate exists, 0.4 s more is
// enough. Max 2.5 s.
const iceDone = (peer) => new Promise((resolve) => {
    if (peer.iceGatheringState === 'complete') return resolve();
    let grace;
    const done = () => { clearTimeout(t); clearTimeout(grace); resolve(); };
    const t = setTimeout(done, 2500);
    peer.addEventListener('icegatheringstatechange', () => { if (peer.iceGatheringState === 'complete') done(); });
    peer.addEventListener('icecandidate', (e) => {
        if (!grace && e.candidate && / typ (srflx|relay) /.test(e.candidate.candidate)) grace = setTimeout(done, 400);
    });
});
/* ---------- recording: both voices mixed on this device, sent to the server in 10 s pieces ---------- */
const rec = {
    recorder: null, ctx: null, dest: null, callId: null, seq: 0, queue: Promise.resolve(), remoteAdded: false,
    start(callId) {
        if (!recordingEnabled || this.recorder || !window.MediaRecorder || !mic) return;
        try {
            this.ctx = new (window.AudioContext || window.webkitAudioContext)();
            this.dest = this.ctx.createMediaStreamDestination();
            this.ctx.createMediaStreamSource(mic).connect(this.dest);
            this.remoteAdded = false;
            if (remoteAudio?.srcObject) this.addRemote(remoteAudio.srcObject);
            const mime = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'].find((t) => MediaRecorder.isTypeSupported(t));
            this.recorder = new MediaRecorder(this.dest.stream, { ...(mime ? { mimeType: mime } : {}), audioBitsPerSecond: 32000 });
            Object.assign(this, { callId, seq: 0, queue: Promise.resolve() });
            const url = `/api/calls/${encodeURIComponent(callId)}/recording`;
            this.recorder.ondataavailable = (e) => {
                if (!e.data.size) return;
                const seq = this.seq++;
                this.queue = this.queue.then(() => upload(`${url}?seq=${seq}`, e.data, { keepalive: e.data.size < 60000 }));
            };
            this.recorder.onstop = () => {
                this.queue = this.queue.then(() => api('POST', `${url}/finish`, undefined, { keepalive: true }).catch(() => {}));
                this.ctx?.close().catch(() => {});
                this.recorder = this.ctx = this.dest = null;
            };
            this.recorder.start(10000);
            if (callState.current) callState.current.recording = true;
        } catch (e) {
            console.warn('Call recording could not start:', e);
            this.recorder = null;
        }
    },
    addRemote(stream) {
        if (!this.ctx || this.remoteAdded || !stream?.getAudioTracks().length) return;
        this.ctx.createMediaStreamSource(stream).connect(this.dest);
        this.remoteAdded = true;
    },
    stop() {
        if (this.recorder?.state === 'recording') this.recorder.stop(); // sends the last piece, then "finished"
    },
};

function cleanup() {
    rec.stop();
    pc?.close();
    mic?.getTracks().forEach((t) => t.stop());
    pc = mic = null;
    if (remoteAudio) remoteAudio.srcObject = null;
    callState.current = null;
    callState.speaker = false;
    updateRing();
}

/* ---------- actions ---------- */
export async function answer(callId) {
    if (callState.current) return;
    const r = callState.ringing.find((x) => x.callId === callId) || {};
    callState.current = { callId, direction: 'in', waId: r.waId, name: r.name || 'Customer', state: 'connecting' };
    const c = callState.current; // the reactive proxy: comparing with the plain object would always look "gone"
    callState.ringing = callState.ringing.filter((x) => x.callId !== callId);
    callState.error = '';
    updateRing();
    const gone = () => callState.current !== c; // ended (or hung up) while still setting up
    const id = encodeURIComponent(callId);
    // Open the microphone while the claim is on its way (only local work: if we lose the claim it is closed again).
    const micP = getMic();
    micP.catch(() => {});
    const dropMic = () => micP.then((st) => st.getTracks().forEach((t) => t.stop())).catch(() => {});
    try {
        // 1. Take the call first. Only one device can: the others stop ringing at once and a late tap just gets
        //    "Answered by <name>" back, instead of both devices setting up audio and one of them cutting the call.
        let offer;
        try {
            offer = await api('POST', `/api/calls/${id}/claim`);
        } catch (e) {
            if (!gone()) cleanup();
            dropMic();
            showNotice(e.message); // "Answered by rahim." / "This call is no longer ringing."
            return;
        }
        if (gone()) { dropMic(); api('POST', `/api/calls/${id}/release`).catch(() => {}); return; } // cancelled meanwhile: ring for others again
        c.claimed = true; // from here this device owns the call, so ending it here ends it on the server
        Object.assign(c, { waId: offer.waId || c.waId, name: offer.name || c.name });
        mic = await micP;
        if (gone()) return cleanupStream();
        pc = newPeer(mic);
        await pc.setRemoteDescription({ type: 'offer', sdp: offer.sdp });
        await pc.setLocalDescription(await pc.createAnswer());
        await iceDone(pc);
        if (gone()) return;
        await api('POST', `/api/calls/${id}/answer`, { sdp: pc.localDescription.sdp });
        if (gone()) return;
        Object.assign(c, { state: 'active', answeredAt: Date.now() });
        rec.start(callId);
    } catch (e) {
        // The server's "call ended" event can arrive before this error: still say why, unless another call took over.
        if (callState.current && gone()) return;
        if (!gone()) {
            // We took the call but could not complete it (e.g. no microphone): let colleagues' phones ring again.
            if (c.claimed && c.state !== 'active') {
                callState.dismissed.add(callId);
                api('POST', `/api/calls/${id}/release`).catch(() => {});
            }
            cleanup();
        }
        callState.error = e.message;
    }
}
function cleanupStream() { mic?.getTracks().forEach((t) => t.stop()); mic = null; }

export async function reject(callId) {
    callState.ringing = callState.ringing.filter((x) => x.callId !== callId);
    updateRing();
    await api('POST', `/api/calls/${encodeURIComponent(callId)}/reject`).catch((e) => (callState.error = e.message));
}

export function dismiss(callId) {
    callState.dismissed.add(callId);
    updateRing();
}

/** Only a call this device placed or took may be ended on the server; otherwise it keeps ringing for colleagues. */
const ownsCall = (c) => !!c?.callId && (c.direction === 'out' || c.claimed);

export async function hangup() {
    const c = callState.current;
    cleanup();
    if (ownsCall(c)) await api('POST', `/api/calls/${encodeURIComponent(c.callId)}/hangup`).catch(() => {});
}

export function toggleSpeaker() {
    callState.speaker = !callState.speaker;
    window.Capacitor?.Plugins?.CallAlerts?.setSpeaker?.({ on: callState.speaker }).catch(() => {});
}
/** Only the Android app can switch between earpiece and loudspeaker. */
export const canSwitchSpeaker = () => !!window.Capacitor?.Plugins?.CallAlerts?.setSpeaker;

export function toggleMute() {
    const c = callState.current;
    if (!c) return;
    c.muted = !c.muted;
    mic?.getAudioTracks().forEach((t) => (t.enabled = !c.muted));
}

/**
 * Calls a customer. If they have not allowed calls yet, offers to send the "May we call you?" request.
 * Resolves to 'calling' | 'needs-permission' | 'error'.
 */
export async function startCall(waId, name) {
    if (callState.current) { callState.error = 'You are already on a call.'; return 'error'; }
    unlockAudio();
    callState.current = { callId: null, direction: 'out', waId, name: name || '+' + waId, state: 'outgoing' };
    const c = callState.current; // the reactive proxy (see answer())
    callState.error = '';
    updateRing();
    const gone = () => callState.current !== c; // cancelled while setting up
    try {
        mic = await getMic();
        if (gone()) { cleanupStream(); return 'error'; }
        pc = newPeer(mic);
        await pc.setLocalDescription(await pc.createOffer({ offerToReceiveAudio: true }));
        await iceDone(pc);
        if (gone()) return 'error';
        const { callId } = await api('POST', '/api/calls', { waId, sdp: pc.localDescription.sdp });
        if (gone()) { api('POST', `/api/calls/${encodeURIComponent(callId)}/hangup`).catch(() => {}); return 'error'; }
        c.callId = callId;
        if (pendingRemote[callId]) applyRemoteAnswer(callId, pendingRemote[callId]);
        return 'calling';
    } catch (e) {
        if (gone()) return 'error';
        cleanup();
        if (e.data?.needPermission) {
            const p = e.data.permission || {};
            if (!p.canRequest) {
                callState.error = 'This customer has not allowed calls, and WhatsApp allows no more permission requests right now (1 per day, 2 per week).';
            } else if (confirm('This customer has not allowed WhatsApp calls yet.\n\nSend them a "May we call you?" request now? (They must have messaged you in the last 24 hours.)')) {
                try {
                    await api('POST', `/api/inbox/${waId}/call-permission`, {});
                    alert('Request sent. You can call once they tap "Allow".');
                } catch (err) {
                    callState.error = err.message;
                }
            }
            return 'needs-permission';
        }
        callState.error = e.message;
        return 'error';
    }
}

async function applyRemoteAnswer(callId, sdp) {
    delete pendingRemote[callId];
    if (!pc || callState.current?.callId !== callId || pc.signalingState !== 'have-local-offer') return;
    try { await pc.setRemoteDescription({ type: 'answer', sdp }); } catch (e) { callState.error = 'Could not connect audio: ' + e.message; }
}

/* ---------- realtime ---------- */
let started = false;
/** Called once by the layout with the signed-in user. */
export async function initCalls(user) {
    if (started || !user) return;
    me = user;
    if (!can('calls.receive') && !can('calls.make')) return;
    started = true;
    // "Answer" on the phone's call screen opens /inbox?...&answer=<callId>. Read it NOW: the Inbox page rewrites the
    // address (drops unknown parameters) while we wait for the network below, which used to lose the request.
    const params = new URLSearchParams(location.search);
    const toAnswer = params.get('answer');
    if (toAnswer) {
        params.delete('answer');
        history.replaceState(history.state, '', location.pathname + (params.toString() ? '?' + params : ''));
    }
    ['pointerdown', 'keydown', 'touchstart'].forEach((ev) => addEventListener(ev, unlockAudio, { passive: true }));
    api('GET', '/api/calls/config').then((c) => {
        if (c.iceServers?.length) iceServers = c.iceServers;
        recordingEnabled = c.recording !== false;
    }).catch(() => {});

    if (can('calls.receive')) {
        echo().private('calls')
            .listen('.call.incoming', (d) => {
                if (!callState.ringing.some((r) => r.callId === d.callId)) callState.ringing.push({ callId: d.callId, waId: d.waId, name: d.name });
                updateRing();
            })
            .listen('.call.claimed', (d) => {
                // By call id, not user id: the same account may be signed in on another phone too.
                if (callState.current?.callId !== d.callId && callState.ringing.some((r) => r.callId === d.callId)) {
                    callState.ringing = callState.ringing.filter((r) => r.callId !== d.callId);
                    showNotice(`${d.name || 'Call'}: answered by ${d.by}`);
                }
                updateRing();
            })
            .listen('.call.ended', onEnded);
        // A call that was already ringing when this page opened (e.g. opened from the notification).
        const { calls } = await api('GET', '/api/calls/ringing').catch(() => ({ calls: [] }));
        calls.forEach((c) => { if (!callState.ringing.some((r) => r.callId === c.callId)) callState.ringing.push(c); });
        updateRing();

        // Opened by "Answer" on the phone's full-screen call screen: answer straight away.
        if (toAnswer) {
            if (callState.ringing.some((r) => r.callId === toAnswer)) answer(toAnswer);
            else callState.error = 'This call is no longer ringing (someone else answered it, or the caller hung up).';
        }
    }
    echo().private(`App.Models.User.${me.id}`)
        .listen('.call.remote-sdp', (d) => {
            if (callState.current?.callId === d.callId) applyRemoteAnswer(d.callId, d.sdp);
            else pendingRemote[d.callId] = d.sdp;
        })
        .listen('.call.status', (d) => {
            const c = callState.current;
            if (c?.callId !== d.callId) return;
            if (d.status === 'accepted') { Object.assign(c, { state: 'active', answeredAt: Date.now() }); rec.start(c.callId); }
            if (d.status === 'rejected') { cleanup(); callState.error = 'The customer declined the call.'; }
            updateRing();
        })
        .listen('.call.ended', onEnded);

    // Leaving the site drops the audio: warn first, and tell the server if it happens anyway.
    addEventListener('beforeunload', (e) => { if (callState.current) { e.preventDefault(); e.returnValue = ''; } });
    addEventListener('pagehide', () => {
        const c = callState.current;
        if (ownsCall(c)) api('POST', `/api/calls/${encodeURIComponent(c.callId)}/hangup`, undefined, { keepalive: true }).catch(() => {});
    });
}

let noticeTimer;
function showNotice(text) {
    callState.notice = text;
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => (callState.notice = ''), 6000);
}

function onEnded(d) {
    callState.ringing = callState.ringing.filter((r) => r.callId !== d.callId);
    navigator.serviceWorker?.getRegistration().then((reg) => reg?.getNotifications({ tag: 'call-' + d.callId })).then((ns) => ns?.forEach((n) => n.close())).catch(() => {});
    if (callState.current?.callId === d.callId) cleanup();
    updateRing();
}

/* ---------- Android app hooks ---------- */
// The native call screen / notification talk to the page through these (the page is already open, so no reload).
if (typeof window !== 'undefined') {
    /** Answer button of the full-screen call screen while the app is already loaded. false = page not ready: reload it. */
    window.__crmAnswer = (callId) => {
        if (!started || !callId) return false;
        const go = () => answer(callId);
        if (callState.ringing.some((r) => r.callId === callId)) go();
        else api('GET', '/api/calls/ringing').then(({ calls }) => {
            calls.forEach((x) => { if (!callState.ringing.some((r) => r.callId === x.callId)) callState.ringing.push(x); });
            if (callState.ringing.some((r) => r.callId === callId)) go();
            else callState.error = 'This call is no longer ringing (someone else answered it, or the caller hung up).';
        }).catch(() => go());
        return true;
    };
    /** "Hang up" on the ongoing-call notification. */
    window.__crmHangup = () => { hangup(); return true; };

    // Keeps the app alive with a visible "call in progress" notification while the app is minimised (Android needs a
    // foreground service for the microphone to keep working in the background).
    watch(() => [callState.current?.state, callState.current?.name], ([st, name]) => {
        const N = window.Capacitor?.Plugins?.CallAlerts;
        if (!N?.callState) return;
        N.callState({ active: !!st, name: name || '', state: st || '' }).catch(() => {});
    });
}
