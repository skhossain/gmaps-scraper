// JSON requests to the app's own /api routes (same session login). Laravel checks the CSRF token from the
// XSRF-TOKEN cookie on every POST/PUT/DELETE.
function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** Sends raw bytes (a recording piece). Retries a few times: a lost piece would leave a hole in the recording. */
export async function upload(url, blob, { keepalive = false, tries = 4 } = {}) {
    for (let i = 1; ; i++) {
        try {
            const res = await fetch(url, {
                method: 'POST', keepalive, body: blob,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf(), 'Content-Type': blob.type || 'application/octet-stream' },
            });
            if (res.ok || res.status === 409 || res.status === 403) return res.ok; // 409/403: retrying will not help
        } catch { /* network: retry */ }
        if (i >= tries) return false;
        await new Promise((r) => setTimeout(r, 1000 * i));
    }
}

/** api('POST', '/api/x', body). Throws an Error whose message is the server's (first validation) message. */
export async function api(method, url, body, { keepalive = false } = {}) {
    const res = await fetch(url, {
        method,
        keepalive,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrf(),
            // A FormData body (file upload) sets its own multipart Content-Type.
            ...(body === undefined || body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : body instanceof FormData ? body : JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401 || res.status === 419) {
        location.href = '/login'; // session expired
        throw new Error('Please sign in again.');
    }
    if (!res.ok) {
        const first = data.errors && Object.values(data.errors)[0]?.[0];
        throw Object.assign(new Error(first || data.message || `Request failed (${res.status})`), { status: res.status, data });
    }
    return data;
}
