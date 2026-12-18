import { Head, Link } from '@inertiajs/react';

import { type BriefItem, DailyBrief } from '@/components/brief/daily-brief';
import { DashboardTop } from '@/components/dashboard/dashboard-top';
import { type Need } from '@/components/dashboard/needs-today';
import {
    type NumberChoices,
    type NumberTile,
} from '@/components/dashboard/your-numbers';
import { PushAlerts } from '@/components/push-alerts';
import { TeamWeek, type WeekData } from '@/components/your-week';
import { dashboard } from '@/routes';

/**
 * Owners' and staff's home (specs/core/09). UX2 (owner's design, Dec 2026): what needs you today in one deep panel,
 * then the numbers you chose, then the daily brief and your team's week.
 */
export default function Dashboard({
    firstName,
    brief,
    briefEmail,
    setup = null,
    team = [],
    needs = [],
    numbers = [],
    numberChoices = null,
}: {
    firstName: string;
    brief: BriefItem[];
    briefEmail: boolean;
    setup?: { done: number; total: number } | null;
    team?: (WeekData & { name: string })[];
    needs?: Need[];
    numbers?: NumberTile[];
    numberChoices?: NumberChoices | null;
}) {
    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-col gap-6 p-4 md:p-8">
                <DashboardTop
                    firstName={firstName}
                    needs={needs}
                    numbers={numbers}
                    numberChoices={numberChoices}
                >
                    {setup && (
                        <Link
                            href="/setup"
                            className="flex flex-wrap items-center justify-between gap-4 rounded-xl border bg-card px-5 py-4 shadow-xs hover:border-primary/40"
                        >
                            <span className="grid gap-2">
                                <span className="font-semibold">
                                    {/* QA 17 Dec (Lakshmi B064): named like the page it opens, so it isn't mixed up with Guided setup. */}
                                    Finish setting up: {setup.done} of{' '}
                                    {setup.total} steps done
                                </span>
                                <span
                                    className="h-2 w-64 max-w-full overflow-hidden rounded-full bg-muted"
                                    aria-hidden="true"
                                >
                                    <span
                                        className="block h-full rounded-full bg-primary"
                                        style={{
                                            width: `${Math.round((setup.done / Math.max(1, setup.total)) * 100)}%`,
                                        }}
                                    />
                                </span>
                            </span>
                            <span className="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground">
                                Continue
                            </span>
                        </Link>
                    )}
                </DashboardTop>
                <PushAlerts />
                <DailyBrief items={brief} email={briefEmail} />
                <TeamWeek team={team} />
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};
