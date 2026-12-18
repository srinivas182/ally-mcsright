import { Link } from '@inertiajs/react';

export type Need = { href: string; count: number };

/** What each waiting count means, and the one button that deals with it. */
const NEEDS: Record<
    string,
    { what: string; one: string; action: string; tone: string }
> = {
    '/leads': {
        what: 'New leads waiting',
        one: 'New lead waiting',
        action: 'Answer them',
        tone: '#FF8A80',
    },
    '/deals/review': {
        what: 'Files to review',
        one: 'File to review',
        action: 'Review files',
        tone: '#FFC46B',
    },
    '/inbox': {
        what: 'Messages to answer',
        one: 'Message to answer',
        action: 'Open messages',
        tone: '#FFC46B',
    },
    '/tasks': {
        what: 'Tasks due',
        one: 'Task due',
        action: 'Open tasks',
        tone: '#FFC46B',
    },
    '/appointments': {
        what: 'Bookings to confirm',
        one: 'Booking to confirm',
        action: 'Confirm them',
        tone: '#FFC46B',
    },
    '/recruiting': {
        what: 'Licenses to confirm',
        one: 'License to confirm',
        action: 'Confirm them',
        tone: '#FFC46B',
    },
    '/settings/website/blog': {
        what: 'Blog posts to check',
        one: 'Blog post to check',
        action: 'Check them',
        tone: '#6EE7A8',
    },
};

/**
 * UX2 (owner's design, Dec 2026): the deep panel at the top of the dashboard: what is waiting for you, each with the
 * one button that deals with it. At most four; the rest are counted underneath.
 */
export function NeedsToday({ needs }: { needs: Need[] }) {
    const known = needs.filter((n) => NEEDS[n.href]);
    const shown = known.slice(0, 4);
    const rest = known.length - shown.length;

    return (
        <section aria-labelledby="needs-title" className="grid gap-2.5">
            <h2 id="needs-title" className="text-[15px] font-semibold">
                Needs you today
            </h2>
            <div
                className="overflow-hidden rounded-2xl text-white shadow-sm"
                style={{
                    background:
                        'linear-gradient(135deg, var(--brand-950, #13315a), var(--brand-700, #1f4e8c))',
                }}
            >
                {shown.length === 0 ? (
                    <p className="px-6 py-6 text-[17px] font-medium">
                        All clear. Nothing is waiting for you right now.
                    </p>
                ) : (
                    <div className="grid sm:grid-cols-2 xl:grid-cols-4">
                        {shown.map((n, i) => {
                            const d = NEEDS[n.href];

                            return (
                                <div
                                    key={n.href}
                                    className={`flex flex-col gap-1 px-5 py-4 ${i > 0 ? 'border-t border-white/15 sm:border-t-0 sm:border-l' : ''}`}
                                >
                                    <span className="flex items-center gap-2 text-sm text-white/85">
                                        <span
                                            aria-hidden="true"
                                            className="size-2 rounded-full"
                                            style={{ background: d.tone }}
                                        />
                                        {n.count === 1 ? d.one : d.what}
                                    </span>
                                    <span className="text-3xl font-semibold tabular-nums">
                                        {n.count}
                                    </span>
                                    <Link
                                        href={n.href}
                                        className={`mt-2 inline-flex h-10 items-center self-start rounded-lg px-4 text-sm font-semibold ${
                                            i === 0
                                                ? 'bg-white text-[var(--brand-950,#13315a)] hover:bg-white/90'
                                                : 'border border-white/30 bg-white/10 hover:bg-white/20'
                                        }`}
                                    >
                                        {d.action}
                                    </Link>
                                </div>
                            );
                        })}
                    </div>
                )}
                {rest > 0 && (
                    <p className="border-t border-white/15 px-5 py-2.5 text-sm text-white/80">
                        {rest} more {rest === 1 ? 'thing needs' : 'things need'}{' '}
                        you. See the list below.
                    </p>
                )}
            </div>
        </section>
    );
}
