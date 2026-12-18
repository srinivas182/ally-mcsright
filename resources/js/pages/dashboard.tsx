import { Head, Link, usePage } from '@inertiajs/react';
import { Plus, SlidersHorizontal } from 'lucide-react';
import { useState } from 'react';

import { type BriefItem, DailyBrief } from '@/components/brief/daily-brief';
import { type Need, NeedsToday } from '@/components/dashboard/needs-today';
import {
    type NumberChoices,
    type NumberTile,
    YourNumbers,
} from '@/components/dashboard/your-numbers';
import { PushAlerts } from '@/components/push-alerts';
import { Button } from '@/components/ui/button';
import { greeting, localHour } from '@/components/welcome-hero';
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
    const timeZone = (
        usePage().props as { auth?: { user?: { timezone?: string | null } } }
    ).auth?.user?.timezone;
    const now = new Date();
    const today = now.toLocaleDateString('en-US', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: timeZone ?? undefined,
    });
    const waiting = needs.length;
    const [editing, setEditing] = useState(false);
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-col gap-6 p-4 md:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-[28px] leading-tight font-semibold">
                            {greeting(localHour(now, timeZone))}, {firstName}
                        </h1>
                        <p className="mt-1 text-[15.5px] text-muted-foreground">
                            {today}.{' '}
                            {waiting === 0
                                ? 'Nothing is waiting for you.'
                                : `${waiting} ${waiting === 1 ? 'thing needs' : 'things need'} you today.`}
                        </p>
                    </div>
                    {numberChoices && (
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant={editing ? 'default' : 'outline'}
                                onClick={() => setEditing((e) => !e)}
                                aria-pressed={editing}
                            >
                                <SlidersHorizontal
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {editing ? 'Done' : 'Edit dashboard'}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setAdding(true)}
                            >
                                <Plus className="size-4" aria-hidden="true" />
                                Add a number
                            </Button>
                        </div>
                    )}
                </div>
                {setup && (
                    <Link
                        href="/setup"
                        className="flex flex-wrap items-center justify-between gap-4 rounded-xl border bg-card px-5 py-4 shadow-xs hover:border-primary/40"
                    >
                        <span className="grid gap-2">
                            <span className="font-semibold">
                                {/* QA 17 Dec (Lakshmi B064): named like the page it opens, so it isn't mixed up with Guided setup. */}
                                Finish setting up: {setup.done} of {setup.total}{' '}
                                steps done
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
                <NeedsToday needs={needs} />
                {numberChoices && (
                    <YourNumbers
                        numbers={numbers}
                        choices={numberChoices}
                        editing={editing}
                        adding={adding}
                        onAddingChange={setAdding}
                    />
                )}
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
