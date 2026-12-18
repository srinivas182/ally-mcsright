import { Head, Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import { type BriefItem, DailyBrief } from '@/components/brief/daily-brief';
import { DashboardTop } from '@/components/dashboard/dashboard-top';
import { type Need } from '@/components/dashboard/needs-today';
import {
    type NumberChoices,
    type NumberTile,
} from '@/components/dashboard/your-numbers';
import { SponsorLink } from '@/components/recruiting/sponsor-link';
import { MlsIdCard, type MlsIdData } from '@/components/roster/mls-id-card';
import { PushAlerts } from '@/components/push-alerts';
import { PageScore, type PageScoreData } from '@/components/page-score';
import { Button } from '@/components/ui/button';
import { YourWeek, type WeekData } from '@/components/your-week';

type Props = {
    firstName: string;
    assisting: string | null;
    brief: BriefItem[];
    briefEmail: boolean;
    morningText?: boolean | null;
    joinLink?: string | null;
    mlsId?: MlsIdData | null;
    bringContacts?: boolean;
    pageScore?: PageScoreData | null;
    week?: WeekData | null;
    needs?: Need[];
    numbers?: NumberTile[];
    numberChoices?: NumberChoices | null;
};

/** Dec 2026: a new agent's first step: their contacts, from the CRM they use now or a spreadsheet. */
const CRMS: [string, string][] = [
    ['follow_up_boss', 'Follow Up Boss'],
    ['boldtrail', 'BoldTrail (kvCORE)'],
    ['gohighlevel', 'GoHighLevel'],
    ['lofty', 'Lofty'],
];

function BringContacts() {
    return (
        <section
            aria-labelledby="bring-contacts"
            className="grid gap-3 rounded-xl border-2 border-primary/40 p-4"
        >
            <h2 id="bring-contacts" className="text-lg font-semibold">
                Step 1: bring your contacts in
            </h2>
            <p className="text-base text-muted-foreground">
                Link the CRM you use now and your people come over by
                themselves, or upload a spreadsheet. It takes about two minutes,
                and nobody is texted without their consent.
            </p>
            <div className="flex flex-wrap gap-2">
                {CRMS.map(([key, name]) => (
                    <Button key={key} size="lg" variant="outline" asChild>
                        <Link href={`/apps/${key}`}>{name}</Link>
                    </Button>
                ))}
                <Button size="lg" variant="outline" asChild>
                    <Link href="/apps">Another CRM</Link>
                </Button>
                <Button size="lg" asChild>
                    <Link href="/apps/csv_import">Upload a spreadsheet</Link>
                </Button>
            </div>
        </section>
    );
}

/** MN3: an agent's numbers, one click from the dashboard (they also have their own Reports menu). */
const NUMBERS: Record<string, string> = {
    '/insights/me': 'How you are doing this year: deals, volume and income.',
    '/insights/plan':
        'Your yearly goal turned into weekly calls and appointments.',
    '/insights/reports': 'Ready-made reports you can download or email.',
};

function NumberPages() {
    const { navigation } = usePage().props;
    const items = navigation
        .flatMap((g) => g.items)
        .filter((i) => i.href in NUMBERS);
    if (items.length === 0) {
        return null;
    }

    return (
        <section aria-labelledby="number-pages" className="grid gap-3">
            <h2 id="number-pages" className="text-lg font-semibold">
                Reports for you
            </h2>
            <div className="grid gap-3 md:grid-cols-3">
                {items.map((i) => (
                    <Link
                        key={i.href}
                        href={i.href}
                        className="flex items-center gap-3 rounded-xl border bg-card p-4 hover:border-primary"
                    >
                        <span className="flex-1">
                            <span className="block font-semibold">
                                {i.title}
                            </span>
                            <span className="block text-sm text-muted-foreground">
                                {NUMBERS[i.href]}
                            </span>
                        </span>
                        <ChevronRight
                            className="size-5 text-muted-foreground"
                            aria-hidden="true"
                        />
                    </Link>
                ))}
            </div>
        </section>
    );
}

/** Agents' (and their assistants') home: the daily brief (specs/core/09). */
export default function AgentHome({
    firstName,
    assisting,
    brief,
    briefEmail,
    morningText = null,
    joinLink = null,
    mlsId = null,
    bringContacts = false,
    pageScore = null,
    week = null,
    needs = [],
    numbers = [],
    numberChoices = null,
}: Props) {
    return (
        <>
            <Head title="Today" />
            <div className="flex flex-col gap-6 p-4 md:p-8">
                {/* UX2: the same top as the owner's dashboard, for the agent's own work. */}
                <DashboardTop
                    firstName={firstName}
                    note={
                        assisting
                            ? `You're working for ${assisting}. Here is what needs doing today.`
                            : null
                    }
                    needs={needs}
                    numbers={numbers}
                    numberChoices={numberChoices}
                />
                {bringContacts && <BringContacts />}
                <PushAlerts />
                {/* ML1: a one-time step, so it sits above the day's list until it is done. */}
                {mlsId && <MlsIdCard data={mlsId} />}
                <DailyBrief
                    items={brief}
                    email={briefEmail}
                    morningText={morningText}
                />
                {pageScore && <PageScore data={pageScore} />}
                {joinLink && <SponsorLink url={joinLink} />}
                {week && <YourWeek week={week} />}
                <NumberPages />
            </div>
        </>
    );
}

AgentHome.layout = {
    breadcrumbs: [{ title: 'Today', href: '/agent' }],
};
