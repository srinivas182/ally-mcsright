import { Head, Link, router, useForm } from '@inertiajs/react';
import { useMemo } from 'react';

import { useShortcuts } from '@/hooks/use-shortcuts';
import {
    SavedSearches,
    type SavedSearchRow,
} from '@/components/crm/saved-searches';
import {
    MailIcon,
    MessageSquareIcon,
    NotebookPenIcon,
    PhoneIcon,
} from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { AuditEventRow, type AuditRow } from '@/components/audit-row';
import { AiBrief, type Brief } from '@/components/crm/ai-brief';
import { InviteSearch } from '@/components/crm/invite-search';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { CallNotesPanel, type Calls } from '@/components/crm/call-notes';
import {
    ContactChecksPanel,
    type Checks,
} from '@/components/crm/contact-checks';
import { ContactPicker } from '@/components/crm/contact-picker';
import { QuickUpdate } from '@/components/crm/quick-update';
import { AddTask, TaskList, type TaskRow } from '@/components/crm/task-list';
import { Timeline, type TimelineItem } from '@/components/crm/timeline';
import { FormField } from '@/components/ui/form-field';
import { FormSection } from '@/components/ui/form-section';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatUsPhone } from '@/components/ui/number-inputs';
import { WhyCanISee } from '@/components/why-can-i-see';
import { CustomFieldsPanel } from '@/components/custom-fields-panel';
import type { CustomFieldValue } from '@/components/custom-fields-panel';
import { words } from '@/lib/words';
import { formatDay } from '@/lib/dates';

type Contact = {
    ulid: string;
    name: string;
    first_name: string;
    last_name: string;
    company_name: string | null;
    origin: 'personal' | 'company';
    source: string;
    source_detail?: string | null;
    lifecycle: string;
    owner: string | null;
    owner_user_id: number | null;
    emails: { address: string; label: string; primary: boolean }[];
    phones: {
        e164: string;
        label: string;
        primary: boolean;
        can_text: boolean;
    }[];
    address: {
        line1: string | null;
        line2: string | null;
        city: string | null;
        state: string | null;
        zip: string | null;
    };
    birthday: string | null;
    consent: {
        email: boolean;
        sms: boolean;
        do_not_call: boolean;
        sms_method: string | null;
        auto_text_allowed: boolean;
        status: 'yes' | 'verbal' | 'no' | 'unknown';
        report: string | null;
        default_wording: string;
        ask_blocker: string | null;
        asked_at: string | null;
        history: {
            channel: string;
            action: string;
            method: string;
            source: string | null;
            source_ref: string | null;
            occurred_at: string;
        }[];
    };
};

type Props = {
    contact: Contact;
    customFields: CustomFieldValue[];
    history: AuditRow[];
    canDownloadEvidence: boolean;
    memories: { id: number; category: string; detail: string }[];
    referral: {
        by: { ulid: string; name: string } | null;
        stats: { referred: number; closed: number };
    };
    score: {
        buyer: number;
        seller: number;
        timeframe: string;
        reasons: string[];
    } | null;
    intents: {
        id: number;
        kind: string;
        summary: string;
        due_on: string | null;
    }[];
    rhythm: string | null;
    closedOn: string | null;
    plans: { ulid: string; name: string }[];
    enrollments: { id: number; plan: string; next_due_at: string | null }[];
    brief: Brief;
    maySell?: string[];
    tags: { id: number; name: string }[];
    pipelines: {
        ulid: string;
        name: string;
        stages: { ulid: string; name: string }[];
    }[];
    stage: string | null;
    timeline: TimelineItem[];
    tasks: TaskRow[];
    households: {
        ulid: string;
        name: string;
        members: { ulid: string; name: string }[];
    }[];
    relationships: { relation: string; ulid: string; name: string }[];
    canManage: boolean;
    agents: { id: number; name: string }[];
    lifecycles: string[];
    savedSearches: SavedSearchRow[];
    website?: {
        stats: {
            homes_viewed: number;
            searches: number;
            favourites: number;
            visits: number;
        };
        events: {
            at: string;
            type: string;
            text: string;
            url: string | null;
        }[];
    } | null;
    relations: string[];
    calls: Calls;
    checks: Checks;
};

const label = (v: string) => words(v);

function FollowUpPanel({
    base,
    plans,
    enrollments,
    rhythm,
    closedOn,
}: {
    base: string;
    plans: { ulid: string; name: string }[];
    enrollments: { id: number; plan: string; next_due_at: string | null }[];
    rhythm: string | null;
    closedOn: string | null;
}) {
    return (
        <div className="grid gap-2 rounded-lg border p-4 text-sm">
            <p className="font-medium">Keep in touch</p>
            <label className="flex items-center justify-between gap-2">
                <span>Relationship</span>
                <select
                    aria-label="Relationship ranking"
                    className="rounded border bg-background px-2 py-1"
                    value={rhythm ?? ''}
                    onChange={(e) =>
                        router.patch(
                            base,
                            { rhythm: e.target.value || null },
                            { preserveScroll: true },
                        )
                    }
                >
                    <option value="">Not ranked</option>
                    <option value="A">A · every month</option>
                    <option value="B">B · every 2 months</option>
                    <option value="C">C · every quarter</option>
                    <option value="D">D · twice a year</option>
                </select>
            </label>
            <label className="flex items-center justify-between gap-2">
                <span>Closing date</span>
                <input
                    type="date"
                    className="rounded border bg-background px-2 py-1"
                    defaultValue={closedOn ?? ''}
                    onBlur={(e) =>
                        e.target.value !== (closedOn ?? '') &&
                        router.patch(
                            base,
                            { closed_on: e.target.value || null },
                            { preserveScroll: true },
                        )
                    }
                />
            </label>
            <p className="mt-2 font-medium">Follow-up plan</p>
            {enrollments.map((e) => (
                <p
                    key={e.id}
                    className="flex items-center justify-between gap-2"
                >
                    <span>
                        {e.plan}
                        {e.next_due_at && (
                            <span className="block text-xs text-muted-foreground">
                                Next step{' '}
                                {new Date(e.next_due_at).toLocaleDateString(
                                    'en-US',
                                )}
                            </span>
                        )}
                    </span>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            router.post(
                                `/plan-enrollments/${e.id}/stop`,
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        Stop
                    </Button>
                </p>
            ))}
            <select
                aria-label="Start a follow-up plan"
                className="rounded border bg-background px-2 py-1"
                value=""
                onChange={(e) =>
                    e.target.value &&
                    router.post(
                        `${base}/plans`,
                        { plan: e.target.value },
                        { preserveScroll: true },
                    )
                }
            >
                <option value="">Start a plan…</option>
                {plans.map((p) => (
                    <option key={p.ulid} value={p.ulid}>
                        {p.name}
                    </option>
                ))}
            </select>
        </div>
    );
}

const timeframes: Record<string, string> = {
    now: 'now',
    '3m': 'within 3 months',
    '6m': 'within 6 months',
    '12m': 'within a year',
    later: 'later',
    unknown: 'not known',
};

function OpportunityPanel({
    base,
    score,
    intents,
}: {
    base: string;
    score: Props['score'];
    intents: Props['intents'];
}) {
    return (
        <div className="grid gap-2 rounded-lg border p-4 text-sm">
            <div className="flex items-center justify-between gap-2">
                <p className="font-medium">Opportunity</p>
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={() =>
                        router.post(
                            `${base}/analyse`,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    Read notes
                </Button>
            </div>
            {score ? (
                <>
                    <p>
                        Buyer {score.buyer} · Seller {score.seller} · Timing:{' '}
                        {timeframes[score.timeframe] ?? score.timeframe}
                    </p>
                    {score.reasons.length > 0 && (
                        <ul className="list-disc pl-4 text-muted-foreground">
                            {score.reasons.map((r) => (
                                <li key={r}>{r}</li>
                            ))}
                        </ul>
                    )}
                    <p className="text-xs text-muted-foreground">
                        A signal, not a certainty — you know this person best.
                    </p>
                </>
            ) : (
                <p className="text-muted-foreground">Not scored yet.</p>
            )}
            {intents.length > 0 && (
                <p className="mt-1 font-medium">Plans they mentioned</p>
            )}
            {intents.map((i) => (
                <div
                    key={i.id}
                    className="flex items-start justify-between gap-2"
                >
                    <span>
                        {i.summary}
                        {i.due_on && (
                            <span className="block text-xs text-muted-foreground">
                                {formatDay(i.due_on, {
                                    month: 'short',
                                    year: 'numeric',
                                })}
                            </span>
                        )}
                    </span>
                    <span className="flex shrink-0 gap-1">
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                router.post(
                                    `/intents/${i.id}`,
                                    { status: 'done' },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Done
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                router.post(
                                    `/intents/${i.id}`,
                                    { status: 'dismissed' },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Not right
                        </Button>
                    </span>
                </div>
            ))}
        </div>
    );
}

function PeoplePanel({
    base,
    memories,
    referral,
}: {
    base: string;
    memories: Props['memories'];
    referral: Props['referral'];
}) {
    return (
        <div className="grid gap-2 rounded-lg border p-4 text-sm">
            <p className="font-medium">Personal notes</p>
            <p className="text-xs text-muted-foreground">
                Small details for a personal touch. Never sensitive topics. Only
                you see them.
            </p>
            {memories.map((m) => (
                <p
                    key={m.id}
                    className="flex items-center justify-between gap-2"
                >
                    <span>
                        <span className="text-muted-foreground capitalize">
                            {m.category}:{' '}
                        </span>
                        {m.detail}
                    </span>
                    <Button
                        size="sm"
                        variant="ghost"
                        aria-label={`Remove ${m.detail}`}
                        onClick={() =>
                            router.delete(`/memories/${m.id}`, {
                                preserveScroll: true,
                            })
                        }
                    >
                        ×
                    </Button>
                </p>
            ))}
            <form
                className="flex gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    const els = e.currentTarget.elements;
                    const detail = els.namedItem('detail') as HTMLInputElement;
                    const category = els.namedItem(
                        'category',
                    ) as HTMLSelectElement;
                    router.post(
                        `${base}/memories`,
                        { category: category.value, detail: detail.value },
                        {
                            preserveScroll: true,
                            onSuccess: () => (detail.value = ''),
                        },
                    );
                }}
            >
                <select
                    name="category"
                    aria-label="Kind of note"
                    className="rounded border bg-background px-1 py-1"
                >
                    <option value="family">Family</option>
                    <option value="pet">Pet</option>
                    <option value="hobby">Hobby</option>
                    <option value="preference">Likes</option>
                    <option value="milestone">Milestone</option>
                    <option value="other">Other</option>
                </select>
                <Input
                    name="detail"
                    aria-label="Personal note"
                    placeholder="e.g. Dog called Luna"
                />
            </form>
            <p className="mt-2 font-medium">Referrals</p>
            {referral.by ? (
                <p>
                    Referred by{' '}
                    <a
                        className="text-primary hover:underline"
                        href={`/contacts/${referral.by.ulid}`}
                    >
                        {referral.by.name}
                    </a>
                </p>
            ) : (
                <ContactPicker
                    label="Referred by…"
                    onPick={(c) =>
                        router.post(
                            `${base}/referred-by`,
                            { referrer: c.ulid },
                            { preserveScroll: true },
                        )
                    }
                />
            )}
            {referral.stats.referred > 0 && (
                <p className="text-muted-foreground">
                    Has referred {referral.stats.referred}{' '}
                    {referral.stats.referred === 1 ? 'person' : 'people'} (
                    {referral.stats.closed} closed)
                </p>
            )}
        </div>
    );
}

function ConsentPanel({
    base,
    consent,
}: {
    base: string;
    consent: Contact['consent'];
}) {
    const act = (action: string, extra: Record<string, string> = {}) =>
        router.post(
            `${base}/consent`,
            { action, ...extra },
            { preserveScroll: true },
        );

    return (
        <div className="grid gap-2 rounded-lg border p-4 text-sm">
            <p className="font-medium">Consent</p>
            <p>
                Texting:{' '}
                {consent.status === 'yes'
                    ? `yes, written with proof${consent.auto_text_allowed ? ', automated texts allowed' : ''}`
                    : consent.status === 'verbal'
                      ? 'verbal only (manual texts only)'
                      : consent.status === 'no'
                        ? 'opted out'
                        : 'unknown (never given here)'}
            </p>
            {!consent.sms &&
                consent.ask_blocker !== null &&
                consent.status !== 'yes' && (
                    <p className="text-muted-foreground">
                        One-tap consent request: {consent.ask_blocker}
                    </p>
                )}
            {consent.report && (
                <a
                    href={consent.report}
                    target="_blank"
                    rel="noreferrer"
                    className="text-sm underline"
                >
                    Consent report (print or CSV)
                </a>
            )}
            <div className="flex flex-wrap gap-2">
                {consent.sms ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => act('sms_opt_out')}
                    >
                        Opted out of texts
                    </Button>
                ) : (
                    <>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                act('sms_opt_in', {
                                    method: 'signed',
                                    wording: consent.default_wording,
                                })
                            }
                        >
                            Signed consent received
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                act('sms_opt_in', {
                                    method: 'verbal',
                                    wording: consent.default_wording,
                                })
                            }
                        >
                            Agreed verbally
                        </Button>
                    </>
                )}
                {!consent.sms && consent.ask_blocker === null && (
                    <Button
                        size="sm"
                        onClick={() =>
                            router.post(
                                `${base}/texting-consent`,
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        Email a one-tap consent request
                    </Button>
                )}
                <Button
                    size="sm"
                    variant={consent.do_not_call ? 'destructive' : 'outline'}
                    onClick={() =>
                        act(consent.do_not_call ? 'dnc_off' : 'dnc_on')
                    }
                >
                    {consent.do_not_call ? 'Remove Do Not Call' : 'Do Not Call'}
                </Button>
            </div>
            {consent.history.length > 0 && (
                <details>
                    <summary className="cursor-pointer text-muted-foreground">
                        History
                    </summary>
                    <ul className="mt-1 grid gap-1 text-xs text-muted-foreground">
                        {consent.history.map((h) => (
                            <li key={h.occurred_at + h.channel + h.action}>
                                {new Date(h.occurred_at).toLocaleString()} ·{' '}
                                {h.channel} {h.action.replace('_', ' ')} (
                                {words(h.source ?? h.method)}
                                {h.source_ref ? `: ${h.source_ref}` : ''})
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </div>
    );
}

export default function ContactShow({
    canDownloadEvidence,
    history,
    memories,
    referral,
    score,
    intents,
    rhythm,
    closedOn,
    plans,
    enrollments,
    brief,
    maySell = [],
    tags,
    pipelines,
    stage,
    timeline,
    tasks,
    contact,
    households,
    relationships,
    canManage,
    customFields,
    agents,
    lifecycles,
    savedSearches,
    website,
    calls,
    checks,
}: Props) {
    // Dec 2026: C call, T text, E email, N note (not while typing).
    const shortcuts = useMemo(
        () => ({
            c: () => {
                const p = contact.phones[0];
                if (p && !contact.consent.do_not_call) {
                    window.location.href = `tel:${p.e164}`;
                }
            },
            t: () => {
                if (
                    contact.consent.sms &&
                    contact.phones.some((p) => p.can_text)
                ) {
                    router.visit(`/inbox/start/${contact.ulid}`);
                }
            },
            e: () => {
                if (contact.emails.length > 0) {
                    router.visit(`/inbox/start/${contact.ulid}`);
                }
            },
            n: () => {
                const box = document.getElementById('log-update');
                box?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                box?.querySelector<HTMLTextAreaElement>('textarea')?.focus();
            },
        }),
        [contact],
    );
    useShortcuts(shortcuts);
    const base = `/contacts/${contact.ulid}`;
    const form = useForm({
        first_name: contact.first_name,
        last_name: contact.last_name,
        address_line1: contact.address.line1 ?? '',
        city: contact.address.city ?? '',
        state: contact.address.state ?? '',
        zip: contact.address.zip ?? '',
        birthday: contact.birthday ?? '',
    });

    return (
        <>
            <Head title={contact.name} />
            <div className="flex flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title={contact.name}
                    description={
                        <span className="flex flex-wrap items-center gap-2">
                            <Badge
                                variant={
                                    contact.origin === 'personal'
                                        ? 'secondary'
                                        : 'outline'
                                }
                            >
                                {contact.origin === 'personal'
                                    ? 'Personal sphere'
                                    : 'Company contact'}
                            </Badge>
                            <span>
                                Source:{' '}
                                <span className="capitalize">
                                    {label(contact.source)}
                                </span>
                                {contact.source_detail &&
                                    contact.source_detail !== 'Website' &&
                                    ` · ${contact.source_detail}`}
                            </span>
                            {contact.owner && (
                                <span>· Owner: {contact.owner}</span>
                            )}
                            <WhyCanISee url={`/contacts/${contact.ulid}/why`} />
                        </span>
                    }
                    actions={
                        canManage && (
                            <span className="flex flex-wrap gap-2">
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={`/inbox/start/${contact.ulid}`}>
                                        Message
                                    </Link>
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/deals?contact=${contact.ulid}${score && score.seller > score.buyer ? '&type=listing' : '&type=buyer'}`}
                                    >
                                        Start a deal
                                    </Link>
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/network/outside?contact=${contact.ulid}`}
                                    >
                                        Send a referral
                                    </Link>
                                </Button>
                                <Select
                                    value={contact.lifecycle}
                                    onValueChange={(lifecycle) =>
                                        router.patch(
                                            base,
                                            { lifecycle },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        aria-label="Stage"
                                        className="w-44 capitalize"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {lifecycles.map((l) => (
                                            <SelectItem
                                                key={l}
                                                value={l}
                                                className="capitalize"
                                            >
                                                {label(l)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </span>
                        )
                    }
                />
                <CustomFieldsPanel
                    fields={customFields}
                    action={`/contacts/${contact.ulid}/fields`}
                    canEdit={canManage}
                    suggestUrl={`/contacts/${contact.ulid}/fields/suggest`}
                />

                {maySell.length > 0 && (
                    /* Dec 2026: signs they may sell soon, so the agent checks in first. */
                    <section
                        aria-label="May sell soon"
                        className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-50"
                    >
                        <p className="font-semibold">May sell soon</p>
                        <ul className="mt-1 list-disc pl-5">
                            {maySell.map((r) => (
                                <li key={r}>{r}</li>
                            ))}
                        </ul>
                        <p className="mt-1 text-amber-900 dark:text-amber-100">
                            A good time to check in: a call, or a note about
                            what homes near them are selling for.
                        </p>
                    </section>
                )}
                {/* Dec 2026: the ways to reach them, always in reach while scrolling. Texts and emails open
                    RightAlly's inbox, so consent is checked and every message is kept on their timeline.
                    QA 16 Dec (Lakshmi B028): it sticks just below the top bar (4rem), which used to cover it. */}
                <div className="sticky top-16 z-10 -mx-4 flex flex-wrap items-center gap-2 border-b bg-background/95 px-4 py-2 backdrop-blur md:-mx-6 md:px-6">
                    {contact.phones[0] &&
                        (contact.consent.do_not_call ? (
                            <span className="inline-flex items-center gap-1 rounded-md border px-3 py-2 text-sm text-muted-foreground">
                                <PhoneIcon aria-hidden="true" />{' '}
                                {formatUsPhone(contact.phones[0].e164)} · do not
                                call
                            </span>
                        ) : (
                            <Button size="lg" asChild>
                                <a href={`tel:${contact.phones[0].e164}`}>
                                    <PhoneIcon aria-hidden="true" /> Call{' '}
                                    {formatUsPhone(contact.phones[0].e164)}
                                </a>
                            </Button>
                        ))}
                    {contact.phones.some((p) => p.can_text) &&
                        contact.consent.sms && (
                            <Button size="lg" variant="outline" asChild>
                                <Link href={`/inbox/start/${contact.ulid}`}>
                                    <MessageSquareIcon aria-hidden="true" />{' '}
                                    Text
                                </Link>
                            </Button>
                        )}
                    {contact.emails.length > 0 && (
                        <Button size="lg" variant="outline" asChild>
                            <Link href={`/inbox/start/${contact.ulid}`}>
                                <MailIcon aria-hidden="true" /> Email
                            </Link>
                        </Button>
                    )}
                    <Button
                        size="lg"
                        variant="outline"
                        type="button"
                        onClick={() => {
                            const box = document.getElementById('log-update');
                            box?.scrollIntoView({
                                behavior: 'smooth',
                                block: 'center',
                            });
                            box?.querySelector<HTMLTextAreaElement>(
                                'textarea',
                            )?.focus();
                        }}
                    >
                        <NotebookPenIcon aria-hidden="true" /> Note or voice
                    </Button>
                    {contact.consent.do_not_call && (
                        <Badge variant="destructive">Do not call</Badge>
                    )}
                    {!contact.consent.sms && contact.phones.length > 0 && (
                        <Badge variant="secondary">
                            No texting consent yet
                        </Badge>
                    )}
                </div>
                {(contact.phones.length > 1 || contact.emails.length > 0) && (
                    <p className="text-sm text-muted-foreground">
                        {[
                            ...contact.phones
                                .slice(1)
                                .map((p) => formatUsPhone(p.e164)),
                            ...contact.emails.map((e) => e.address),
                        ].join(' · ')}
                    </p>
                )}

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="grid min-w-0 grid-cols-1 gap-6 lg:col-span-2">
                        <QuickUpdate
                            contactUlid={contact.ulid}
                            name={contact.name}
                        />
                        {/* Dec 2026: the timeline first; the AI brief, home searches and details one tap away. */}
                        <Tabs defaultValue="timeline" className="grid gap-3">
                            <TabsList className="flex h-auto flex-wrap justify-start">
                                <TabsTrigger value="timeline">
                                    Timeline
                                </TabsTrigger>
                                <TabsTrigger value="brief">
                                    AI brief
                                </TabsTrigger>
                                <TabsTrigger value="searches">
                                    Home searches
                                </TabsTrigger>
                                {canManage && (
                                    <TabsTrigger value="details">
                                        Details
                                    </TabsTrigger>
                                )}
                            </TabsList>
                            <TabsContent value="timeline">
                                <Timeline
                                    contactUlid={contact.ulid}
                                    items={timeline}
                                />
                            </TabsContent>
                            <TabsContent value="brief">
                                <AiBrief
                                    contactUlid={contact.ulid}
                                    brief={brief}
                                    phone={contact.phones[0]?.e164 ?? null}
                                    email={contact.emails[0]?.address ?? null}
                                />
                            </TabsContent>
                            <TabsContent
                                value="searches"
                                className="grid gap-4"
                            >
                                {canManage && (
                                    <InviteSearch
                                        contactUlid={contact.ulid}
                                        canEmail={contact.emails.length > 0}
                                    />
                                )}
                                <SavedSearches
                                    contactUlid={contact.ulid}
                                    searches={savedSearches}
                                    canEmail={contact.emails.length > 0}
                                />
                                {/* QA 16 Dec (Lakshmi B021): the homes they looked at and saved, from the invite or any sign-in. */}
                                <section className="grid gap-2 rounded-lg border p-4 text-sm">
                                    <h3 className="font-medium">
                                        On your website
                                    </h3>
                                    {website && website.events.length > 0 ? (
                                        <>
                                            <p className="text-muted-foreground">
                                                {website.stats.homes_viewed}{' '}
                                                home(s) viewed ·{' '}
                                                {website.stats.favourites} saved
                                                · {website.stats.searches}{' '}
                                                search(es) ·{' '}
                                                {website.stats.visits} visit(s)
                                            </p>
                                            <ul className="grid gap-1">
                                                {website.events.map((e, i) => (
                                                    <li key={i}>
                                                        <span className="text-muted-foreground">
                                                            {new Date(
                                                                e.at,
                                                            ).toLocaleString()}
                                                            :{' '}
                                                        </span>
                                                        {e.url ? (
                                                            <a
                                                                className="underline"
                                                                href={e.url}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                            >
                                                                {e.text}
                                                            </a>
                                                        ) : (
                                                            e.text
                                                        )}
                                                    </li>
                                                ))}
                                            </ul>
                                        </>
                                    ) : (
                                        <p className="text-muted-foreground">
                                            Nothing yet. Once they open your
                                            invite (or sign in on your website),
                                            the homes they look at and save show
                                            here.
                                        </p>
                                    )}
                                </section>
                            </TabsContent>
                            {canManage && (
                                <TabsContent value="details">
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            form.patch(base, {
                                                preserveScroll: true,
                                            });
                                        }}
                                        className="grid gap-6"
                                    >
                                        <FormSection title="Details">
                                            <div className="grid gap-4 sm:grid-cols-2">
                                                <FormField
                                                    label="First name"
                                                    error={
                                                        form.errors.first_name
                                                    }
                                                >
                                                    {(c) => (
                                                        <Input
                                                            {...c}
                                                            value={
                                                                form.data
                                                                    .first_name
                                                            }
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    'first_name',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </FormField>
                                                <FormField
                                                    label="Last name"
                                                    error={
                                                        form.errors.last_name
                                                    }
                                                >
                                                    {(c) => (
                                                        <Input
                                                            {...c}
                                                            value={
                                                                form.data
                                                                    .last_name
                                                            }
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    'last_name',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </FormField>
                                            </div>
                                            <FormField
                                                label="Street address"
                                                error={
                                                    form.errors.address_line1
                                                }
                                            >
                                                {(c) => (
                                                    <Input
                                                        {...c}
                                                        autoComplete="off"
                                                        value={
                                                            form.data
                                                                .address_line1
                                                        }
                                                        onChange={(e) =>
                                                            form.setData(
                                                                'address_line1',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                )}
                                            </FormField>
                                            <div className="grid gap-4 sm:grid-cols-[2fr_1fr_1fr]">
                                                <FormField
                                                    label="City"
                                                    error={form.errors.city}
                                                >
                                                    {(c) => (
                                                        <Input
                                                            {...c}
                                                            value={
                                                                form.data.city
                                                            }
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    'city',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </FormField>
                                                <FormField
                                                    label="State"
                                                    error={form.errors.state}
                                                >
                                                    {(c) => (
                                                        <Input
                                                            {...c}
                                                            maxLength={2}
                                                            value={
                                                                form.data.state
                                                            }
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    'state',
                                                                    e.target.value.toUpperCase(),
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </FormField>
                                                <FormField
                                                    label="ZIP"
                                                    error={form.errors.zip}
                                                >
                                                    {(c) => (
                                                        <Input
                                                            {...c}
                                                            value={
                                                                form.data.zip
                                                            }
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    'zip',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </FormField>
                                            </div>
                                            <FormField
                                                label="Birthday"
                                                error={form.errors.birthday}
                                            >
                                                {(c) => (
                                                    <Input
                                                        {...c}
                                                        type="date"
                                                        value={
                                                            form.data.birthday
                                                        }
                                                        onChange={(e) =>
                                                            form.setData(
                                                                'birthday',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                )}
                                            </FormField>
                                            <Button
                                                type="submit"
                                                className="justify-self-start"
                                                disabled={form.processing}
                                            >
                                                Save
                                            </Button>
                                        </FormSection>
                                    </form>
                                </TabsContent>
                            )}
                        </Tabs>
                    </div>

                    <aside className="grid min-w-0 grid-cols-1 content-start gap-4 [&_input]:max-w-full [&_input]:min-w-0 [&_select]:max-w-full [&_select]:min-w-0 [&>*]:min-w-0">
                        <div className="grid gap-2 rounded-lg border p-4">
                            <label
                                htmlFor="stage"
                                className="text-sm font-medium"
                            >
                                Pipeline stage
                            </label>
                            <select
                                id="stage"
                                className="rounded-md border bg-background px-2 py-1.5 text-sm"
                                value={stage ?? ''}
                                onChange={(e) =>
                                    router.post(
                                        `${base}/stage`,
                                        { stage: e.target.value },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <option value="" disabled>
                                    Not in a pipeline
                                </option>
                                {pipelines.map((p) => (
                                    <optgroup key={p.ulid} label={p.name}>
                                        {p.stages.map((s) => (
                                            <option key={s.ulid} value={s.ulid}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </optgroup>
                                ))}
                            </select>
                            <p className="mt-2 text-sm font-medium">Tags</p>
                            <div className="flex flex-wrap gap-1">
                                {tags.map((t) => (
                                    <Badge
                                        key={t.id}
                                        variant="secondary"
                                        className="gap-1"
                                    >
                                        {t.name}
                                        <button
                                            type="button"
                                            aria-label={`Remove tag ${t.name}`}
                                            onClick={() =>
                                                router.delete(
                                                    `${base}/tags/${t.id}`,
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            ×
                                        </button>
                                    </Badge>
                                ))}
                            </div>
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    const input =
                                        e.currentTarget.elements.namedItem(
                                            'tag',
                                        ) as HTMLInputElement;
                                    router.post(
                                        `${base}/tags`,
                                        { tag: input.value },
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => (input.value = ''),
                                        },
                                    );
                                }}
                            >
                                <Input
                                    name="tag"
                                    aria-label="Add a tag"
                                    placeholder="Add a tag and press Enter"
                                />
                            </form>
                        </div>
                        <div className="grid gap-3 rounded-lg border p-4">
                            <p className="text-sm font-medium">Tasks</p>
                            {tasks.length > 0 && (
                                <TaskList tasks={tasks} showContact={false} />
                            )}
                            <AddTask contactUlid={contact.ulid} />
                        </div>
                        {agents.length > 0 && (
                            <div className="grid gap-2 rounded-lg border p-4">
                                <p className="text-sm font-medium">Owner</p>
                                <Select
                                    value={
                                        contact.owner_user_id
                                            ? String(contact.owner_user_id)
                                            : ''
                                    }
                                    onValueChange={(id) =>
                                        router.post(
                                            `${base}/assign`,
                                            { owner_user_id: Number(id) },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <SelectTrigger aria-label="Owner">
                                        <SelectValue placeholder="Unassigned" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {agents.map((a) => (
                                            <SelectItem
                                                key={a.id}
                                                value={String(a.id)}
                                            >
                                                {a.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        <OpportunityPanel
                            base={base}
                            score={score}
                            intents={intents}
                        />
                        <PeoplePanel
                            base={base}
                            memories={memories}
                            referral={referral}
                        />
                        <div id="follow-up" className="scroll-mt-24" />
                        <FollowUpPanel
                            base={base}
                            plans={plans}
                            enrollments={enrollments}
                            rhythm={rhythm}
                            closedOn={closedOn}
                        />
                        {/* Dec 2026: the panels used now and then fold away, so the everyday ones stay in view. */}
                        <details className="group rounded-lg border">
                            <summary className="cursor-pointer p-4 font-medium">
                                More: consent, data checks, call notes,
                                household and history
                            </summary>
                            <div className="grid gap-4 p-4 pt-0">
                                {history.length > 0 && (
                                    <details className="rounded-lg border p-4 text-sm">
                                        <summary className="cursor-pointer font-medium">
                                            Who viewed or changed this contact
                                        </summary>
                                        {canDownloadEvidence && (
                                            <a
                                                className="mt-2 inline-block text-primary underline"
                                                href={`/contacts/${contact.ulid}/evidence-pack`}
                                            >
                                                Download evidence pack (PDF)
                                            </a>
                                        )}
                                        <ul className="mt-2 divide-y">
                                            {history.map((e) => (
                                                <AuditEventRow
                                                    key={e.ulid}
                                                    e={e}
                                                    plain
                                                />
                                            ))}
                                        </ul>
                                    </details>
                                )}
                                <ConsentPanel
                                    base={base}
                                    consent={contact.consent}
                                />
                                <ContactChecksPanel
                                    base={base}
                                    checks={checks}
                                />
                                <CallNotesPanel base={base} calls={calls} />
                                <div className="grid gap-2 rounded-lg border p-4">
                                    <p className="text-sm font-medium">
                                        Household and relationships
                                    </p>
                                    {households.length === 0 &&
                                        relationships.length === 0 && (
                                            <p className="text-sm text-muted-foreground">
                                                None yet.
                                            </p>
                                        )}
                                    {households.map((h) => (
                                        <p key={h.ulid} className="text-sm">
                                            {h.name}:{' '}
                                            {h.members
                                                .map((m) => m.name)
                                                .join(', ')}
                                        </p>
                                    ))}
                                    {relationships.map((r) => (
                                        <p
                                            key={r.ulid + r.relation}
                                            className="text-sm"
                                        >
                                            <span className="capitalize">
                                                {r.relation}
                                            </span>
                                            :{' '}
                                            <Link
                                                href={`/contacts/${r.ulid}`}
                                                className="text-primary hover:underline"
                                            >
                                                {r.name}
                                            </Link>
                                        </p>
                                    ))}
                                </div>
                            </div>
                        </details>
                    </aside>
                </div>
            </div>
        </>
    );
}

ContactShow.layout = {
    breadcrumbs: [{ title: 'Contacts', href: '/contacts' }],
};
