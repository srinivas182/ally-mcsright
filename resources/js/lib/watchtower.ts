/**
 * OB1 (specs/core/20): tells Watchtower when something crashes in the browser, so HQ hears about it with the other
 * problems. At most five reports a page, each different; the address is reported as a pattern (ids taken out), and the
 * server removes personal data before anything is kept. HQ can switch browser errors off.
 */
const sent = new Set<string>();
const LIMIT = 5;

/** "/contacts/123/deals/01J…" becomes "/contacts/{id}/deals/{id}". */
export function pagePattern(path: string): string {
    return path
        .split('/')
        .map((part) =>
            /\d/.test(part) || /^[0-9A-HJKMNP-TV-Z]{26}$/i.test(part)
                ? '{id}'
                : part,
        )
        .join('/')
        .slice(0, 120);
}

/** Inertia's "could not reach the server" and "request cancelled" errors: a lost connection, not a bug of ours. */
export function isConnectionDrop(stack: string | undefined): boolean {
    return /^\s*Http(Network|Cancelled)Error\b/.test(stack ?? '');
}

export function reportBrowserError(
    message: string,
    stack: string | undefined,
    kind: 'error' | 'rejection' | 'render',
): void {
    const key = `${kind}:${message}`;
    if (sent.size >= LIMIT || sent.has(key) || message.trim() === '') {
        return;
    }
    // Dec 2026: errors from someone's browser extension aren't ours to fix.
    if (
        /(chrome|moz|safari|safari-web|ms-browser)-extension:\/\//.test(
            stack ?? '',
        ) &&
        !/\/build\/assets\//.test(stack ?? '')
    ) {
        return;
    }
    // WT-A6FKQZ: the page could not reach RightAlly at all (the person's internet dropped, or they closed the page
    // mid-request). Nothing in our code broke, so it is not reported as a crash.
    if (isConnectionDrop(stack)) {
        return;
    }
    sent.add(key);
    try {
        void fetch('/watchtower/browser-error', {
            method: 'POST',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                message: message.slice(0, 1000),
                stack: (stack ?? '').slice(0, 8000),
                page: pagePattern(window.location.pathname),
                kind,
            }),
        }).catch(() => undefined);
    } catch {
        // reporting must never cause another error
    }
}

export function watchBrowserErrors(): void {
    window.addEventListener('error', (event) => {
        const error: unknown = event.error;
        reportBrowserError(
            event.message || String(error),
            error instanceof Error ? error.stack : undefined,
            'error',
        );
    });
    window.addEventListener('unhandledrejection', (event) => {
        const reason: unknown = event.reason;
        reportBrowserError(
            reason instanceof Error ? reason.message : String(reason),
            reason instanceof Error ? reason.stack : undefined,
            'rejection',
        );
    });
}
