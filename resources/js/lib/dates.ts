/**
 * A calendar day ("2026-12-29") as the reader's local date. `new Date('2026-12-29')` is midnight UTC, which is
 * still the 28th everywhere in the Americas, so a bare day is read at noon local time instead. Full timestamps
 * are left as they are.
 */
export function asDay(value: string): Date {
    return /^\d{4}-\d{2}-\d{2}$/.test(value)
        ? new Date(`${value}T12:00:00`)
        : new Date(value);
}

/** A calendar day or timestamp, shown as a local date. */
export function formatDay(
    value: string,
    options?: Intl.DateTimeFormatOptions,
): string {
    return asDay(value).toLocaleDateString(undefined, options);
}

/**
 * A moment as the reader's local date and time. Database times sent as "2026-12-24 18:53:50" are UTC.
 */
export function formatMoment(value: string): string {
    const utc = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(value)
        ? `${value.replace(' ', 'T')}Z`
        : value;

    return new Date(utc).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}
