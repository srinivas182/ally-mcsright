/**
 * The key a keydown was for, in lower case, or '' when the event has none.
 *
 * WT-3PV26W / WT-WZ3EFM (Dec 2026): Chrome's autofill and some password managers send a plain "keydown" Event with
 * no `key`, so `event.key.toLowerCase()` crashed the page when someone picked a saved entry in a form.
 */
export function pressedKey(event: Pick<KeyboardEvent, 'key'>): string {
    const key: unknown = event.key;

    return typeof key === 'string' ? key.toLowerCase() : '';
}
