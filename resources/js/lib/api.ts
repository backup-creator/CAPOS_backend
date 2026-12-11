function cookieValue(name: string): string | null {
    const cookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith(`${name}=`));

    return cookie ? decodeURIComponent(cookie.slice(name.length + 1)) : null;
}

export async function apiFetch(input: RequestInfo | URL, init: RequestInit = {}): Promise<Response> {
    let xsrfToken = cookieValue('XSRF-TOKEN');
    if (!xsrfToken) {
        const csrfResponse = await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
        if (!csrfResponse.ok) {
            throw new Error(`Unable to initialize API session (HTTP ${csrfResponse.status}).`);
        }
        xsrfToken = cookieValue('XSRF-TOKEN');
    }

    const headers = new Headers(init.headers);
    if (!headers.has('Accept')) {
        headers.set('Accept', 'application/json');
    }
    headers.set('X-Requested-With', 'XMLHttpRequest');
    if (xsrfToken) {
        headers.set('X-XSRF-TOKEN', xsrfToken);
    }

    return fetch(input, {
        ...init,
        credentials: 'same-origin',
        headers,
    });
}
