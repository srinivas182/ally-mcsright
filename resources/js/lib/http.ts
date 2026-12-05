/** JSON and form posts to our own endpoints, with Laravel's CSRF cookie. */
function xsrf(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

async function handle<T>(response: Response): Promise<T> {
    const body = (await response.json().catch(() => ({}))) as T & {
        message?: string;
    };
    if (!response.ok) {
        throw new Error(
            body.message ?? 'Something went wrong. Please try again.',
        );
    }
    return body;
}

export async function postJson<T>(url: string, data: unknown): Promise<T> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: JSON.stringify(data),
    });
    return handle<T>(response);
}

export async function postForm<T>(url: string, form: FormData): Promise<T> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
        body: form,
    });
    return handle<T>(response);
}

/** PUT, PATCH or DELETE with a JSON body (same CSRF handling as postJson). */
export async function sendJson<T>(
    method: 'PUT' | 'PATCH' | 'DELETE',
    url: string,
    data?: unknown,
): Promise<T> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: data === undefined ? undefined : JSON.stringify(data),
    });
    return handle<T>(response);
}

export async function getJson<T>(url: string): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
    });
    return handle<T>(response);
}

/** POST JSON and get HTML back (the blog editor's live preview). */
export async function postHtml(url: string, data: unknown): Promise<string> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'text/html',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: JSON.stringify(data),
    });
    if (!response.ok) {
        throw new Error('The preview could not be made just now.');
    }
    return response.text();
}
