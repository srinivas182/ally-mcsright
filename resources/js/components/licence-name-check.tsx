import { useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';

type Found = { found: true; first: string; last: string; display: string };

const norm = (s: string) =>
    s
        .normalize('NFD')
        .toLowerCase()
        .replace(/[^a-z]/g, '');

/**
 * Name check (Dec 2026): once a license number is typed, shows the name the state's list gives for it next to the
 * name typed: green when they match; when not, the typed name in red, the license's name in green, and a button to
 * use the license's name. Shows nothing when the list has no name for it (HQ or the broker checks those).
 */
export function LicenceNameCheck({
    state,
    number,
    first,
    last,
    onUse,
    goesBy = false,
}: {
    state: string;
    number: string;
    first: string;
    last: string;
    onUse: (first: string, last: string) => void;
    /** Dec 2026: the person ticked "I go by a different name". */
    goesBy?: boolean;
}) {
    const [found, setFound] = useState<Found | null>(null);

    useEffect(() => {
        const n = number.trim();
        if (state.length !== 2 || n.length < 4) {
            setFound(null);

            return;
        }
        const ctrl = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(
                `/licence-name?state=${encodeURIComponent(state)}&number=${encodeURIComponent(n)}`,
                {
                    headers: { Accept: 'application/json' },
                    signal: ctrl.signal,
                },
            )
                .then((r) => (r.ok ? r.json() : null))
                .then((j) => setFound(j?.found ? (j as Found) : null))
                .catch(() => undefined);
        }, 400);

        return () => {
            window.clearTimeout(timer);
            ctrl.abort();
        };
    }, [state, number]);

    if (!found) {
        return null;
    }
    const firstOk = norm(first) !== '' && norm(first) === norm(found.first);
    const lastOk = norm(last) === norm(found.last);
    if (firstOk && lastOk) {
        return (
            <p
                role="status"
                className="text-sm font-medium text-emerald-700 sm:col-span-2"
            >
                ✓ Your name matches license {number.trim()}: {found.display}
            </p>
        );
    }

    if (goesBy) {
        return (
            <p role="status" className="text-sm text-slate-700 sm:col-span-2">
                Your license is issued to <strong>{found.display}</strong>. We
                keep that as your legal name, and show the name you typed on
                your website and in your emails.
            </p>
        );
    }

    return (
        <div
            role="alert"
            className="grid gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-slate-900 sm:col-span-2"
        >
            <p>
                License {number.trim()} is issued to{' '}
                <strong className="text-emerald-700">{found.display}</strong>.
                {(first || last) && (
                    <>
                        {' '}
                        You typed{' '}
                        <span
                            className={
                                firstOk
                                    ? 'text-emerald-700'
                                    : 'text-red-700 line-through'
                            }
                        >
                            {first || '(no first name)'}
                        </span>{' '}
                        <span
                            className={
                                lastOk
                                    ? 'text-emerald-700'
                                    : 'text-red-700 line-through'
                            }
                        >
                            {last || '(no last name)'}
                        </span>
                        .
                    </>
                )}{' '}
                Your name must match your license.
            </p>
            <Button
                type="button"
                size="sm"
                className="justify-self-start"
                onClick={() => onUse(found.first, found.last)}
            >
                Use the name on my license: {found.display}
            </Button>
        </div>
    );
}
