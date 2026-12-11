import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';

/**
 * Broker feedback (Dec 2026): until a new owner's or agent's profile is complete, a slim bar on every page shows how far
 * along it is and one link to finish it (about five minutes). "Later" hides it for this visit.
 */
export function ProfileReminder() {
    const page = usePage();
    const percent = page.props.profileProgress ?? null;
    const [hidden, setHidden] = useState(() => {
        try {
            return sessionStorage.getItem('profile-reminder') === 'later';
        } catch {
            return false;
        }
    });
    if (percent === null || hidden || page.url.startsWith('/profile/finish')) {
        return null;
    }

    return (
        <div
            role="status"
            className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-emerald-50 px-4 py-2 text-center text-base text-emerald-950 dark:bg-emerald-950 dark:text-emerald-100"
        >
            <span>Your profile is {percent}% done.</span>
            <span
                aria-hidden="true"
                className="hidden h-2 w-32 overflow-hidden rounded-full bg-emerald-200 sm:inline-block dark:bg-emerald-900"
            >
                <span
                    className="block h-full bg-emerald-600"
                    style={{ width: `${percent}%` }}
                />
            </span>
            <Link href="/profile/finish" className="font-medium underline">
                Finish it (about 5 minutes)
            </Link>
            <button
                type="button"
                className="text-sm underline opacity-80"
                onClick={() => {
                    try {
                        sessionStorage.setItem('profile-reminder', 'later');
                    } catch {
                        // Private browsing: hide for now only.
                    }
                    setHidden(true);
                }}
            >
                Later
            </button>
        </div>
    );
}
