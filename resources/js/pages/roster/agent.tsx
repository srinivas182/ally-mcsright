import { MlsIdCard, type MlsIdData } from '@/components/roster/mls-id-card';
import { Head, router, useForm, usePage } from '@inertiajs/react';

import { CePanel, type CeProgress } from '@/components/roster/ce-panel';
import { FlowPanel, type Flow } from '@/components/roster/flow-panel';
import {
    SignAgreement,
    type Agreement,
} from '@/components/roster/sign-agreement';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { usd } from '@/lib/cents';
import { formatDay } from '@/lib/dates';
import { CustomFieldsPanel } from '@/components/custom-fields-panel';
import type { CustomFieldValue } from '@/components/custom-fields-panel';

type Credential = {
    ulid: string;
    kind: string;
    state_code: string | null;
    number: string | null;
    issuer: string | null;
    coverage_cents: number | null;
    expires_on: string | null;
    status: string;
    verified: boolean;
    verification_note: string | null;
    check_result?: string | null;
};
type Props = {
    customFields: CustomFieldValue[];
    agent: { ulid: string; name: string };
    records: {
        credentials: Credential[];
        history: Credential[];
        documents: {
            ulid: string;
            kind: string;
            filename: string;
            created_at: string;
        }[];
    };
    canManage: boolean;
    isSelf: boolean;
    /** ML1: the agent's own MLS ID, to see and change (their own record only). */
    mlsId?: MlsIdData | null;
    isOwner: boolean;
    onboarding: Flow | null;
    offboarding: Flow | null;
    /** Story 12: what a leaving agent still has in their name (open offboarding only). */
    handover?: Handover | null;
    toSign: Agreement[];
    requests: {
        ulid: string;
        kind: string;
        data: Record<string, string | null>;
        document: string | null;
        submitted_at: string;
    }[];
    ce: CeProgress[];
    canVerify: boolean;
    updates?: Update[];
};

type Update = {
    ulid: string;
    kind: string;
    detail: string;
    sent_on: string;
    expires_on: string | null;
    status: string;
    note: string | null;
    document: string | null;
};

/** QA 28 Dec (N024, N025): every license, E&O or membership update sent, and what happened to it. */
function UpdatesTable({ updates, who }: { updates: Update[]; who: string }) {
    return (
        <section className="grid gap-2 rounded-lg border p-4 text-sm">
            <h2 className="font-semibold">
                Updates {who === 'you' ? 'you' : who} sent
            </h2>
            <div className="overflow-x-auto">
                <table className="w-full text-left">
                    <thead className="text-muted-foreground">
                        <tr>
                            <th className="py-1 pr-3 font-medium">Document</th>
                            <th className="py-1 pr-3 font-medium">
                                Number or detail
                            </th>
                            <th className="py-1 pr-3 font-medium">Sent on</th>
                            <th className="py-1 pr-3 font-medium">Expires</th>
                            <th className="py-1 pr-3 font-medium">Status</th>
                            <th className="py-1 font-medium">File</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {updates.map((u) => (
                            <tr key={u.ulid} className="align-top">
                                <td className="py-1.5 pr-3">
                                    {kinds[u.kind] ?? u.kind}
                                </td>
                                <td className="py-1.5 pr-3">
                                    {u.detail || '—'}
                                </td>
                                <td className="py-1.5 pr-3">
                                    {formatDay(u.sent_on)}
                                </td>
                                <td className="py-1.5 pr-3">
                                    {u.expires_on
                                        ? formatDay(u.expires_on)
                                        : '—'}
                                </td>
                                <td className="py-1.5 pr-3">
                                    <Badge
                                        variant={
                                            u.status === 'Rejected'
                                                ? 'destructive'
                                                : u.status === 'Approved'
                                                  ? 'secondary'
                                                  : 'outline'
                                        }
                                    >
                                        {u.status}
                                    </Badge>
                                    {u.note && (
                                        <span className="block text-xs text-muted-foreground">
                                            {u.note}
                                        </span>
                                    )}
                                </td>
                                <td className="py-1.5">
                                    {u.document ? (
                                        <a
                                            className="underline"
                                            href={`/roster/documents/${u.document}`}
                                        >
                                            Open
                                        </a>
                                    ) : (
                                        '—'
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

const kinds: Record<string, string> = {
    licence: 'License',
    eo: 'E&O insurance',
    association: 'Association',
    mls: 'MLS membership',
};
const docKinds: Record<string, string> = {
    agreement: 'Contractor agreement',
    w9: 'W-9',
    licence_copy: 'License copy',
    eo_certificate: 'E&O certificate',
    verification: 'Verification screenshot',
    other: 'Other',
};
const select = 'rounded border bg-background px-2 py-1.5';

function title(c: Credential) {
    return c.kind === 'licence'
        ? `${c.state_code} license ${c.number ?? ''}`
        : c.kind === 'eo'
          ? `E&O — ${c.issuer ?? 'insurer not named'}${c.coverage_cents ? ` (${usd(c.coverage_cents)})` : ''}`
          : `${c.issuer ?? 'Name not given'}${c.number ? ` · ${c.number}` : ''}`;
}

function Row({
    c,
    canManage,
    canVerify,
}: {
    c: Credential;
    canManage: boolean;
    canVerify: boolean;
}) {
    const [note, setNote] = useState('');

    return (
        <li className="grid gap-1 p-3">
            <span className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{title(c)}</span>
                {c.expires_on && (
                    <span className="text-muted-foreground">
                        {/* Story 1: a date-only value read at midday, so it never shows a day early west of UTC. */}
                        expires {formatDay(c.expires_on.slice(0, 10))}
                    </span>
                )}
                <Badge
                    variant={
                        c.status === 'expired'
                            ? 'destructive'
                            : c.status === 'expiring'
                              ? 'outline'
                              : 'secondary'
                    }
                    className="capitalize"
                >
                    {c.status === 'ok' ? 'Current' : c.status}
                </Badge>
                {c.kind === 'licence' &&
                    (c.verified ? (
                        <Badge variant="secondary">Verified</Badge>
                    ) : (
                        <Badge variant="outline">Not verified</Badge>
                    ))}
            </span>
            {canVerify && c.kind === 'licence' && (
                <Button
                    size="sm"
                    variant="ghost"
                    className="justify-self-start"
                    onClick={() =>
                        router.post(
                            `/roster/credentials/${c.ulid}/check`,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    Check with state records
                </Button>
            )}
            {c.verification_note && (
                <span className="text-xs text-muted-foreground">
                    Checked: {c.verification_note}
                </span>
            )}
            {canManage && c.kind === 'licence' && !c.verified && (
                <span className="flex flex-wrap gap-2">
                    <Input
                        aria-label="How it was checked"
                        placeholder="Looked up on the state licensing site: active until …"
                        className="max-w-md"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={note.length < 10}
                        onClick={() =>
                            router.post(
                                `/roster/credentials/${c.ulid}/verify`,
                                { note },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Mark verified
                    </Button>
                </span>
            )}
        </li>
    );
}

/** One agent's licences, E&O, memberships and documents. */
type Handover = {
    deals: { ulid: string; street: string; status: string }[];
    contacts: { ulid: string; name: string }[];
    contacts_total: number;
    choices: { ulid: string; name: string }[];
};

/** Story 12: open deals and the brokerage's clients still with a leaving agent, each a link to hand it over. */
function HandoverList({
    agent,
    agentUlid,
    data,
}: {
    agent: string;
    agentUlid: string;
    data: Handover;
}) {
    const first = agent.split(' ')[0];
    const give = useForm({ to: '' });
    if (data.deals.length === 0 && data.contacts_total === 0) {
        return (
            <p className="rounded-lg border p-4 text-sm">
                Nothing to hand over: {first} has no open deals and none of the
                brokerage&apos;s clients.
            </p>
        );
    }

    return (
        <section
            aria-labelledby="handover-heading"
            className="grid gap-3 rounded-lg border p-4 text-sm"
        >
            <h2 id="handover-heading" className="font-medium">
                Still in {first}&apos;s name
            </h2>
            <p className="text-muted-foreground">
                Give them to another agent before you finish: all at once below,
                or a client at a time from their page.
            </p>
            {data.deals.length > 0 && (
                <div className="grid gap-1">
                    <h3 className="font-medium">
                        Open deals ({data.deals.length})
                    </h3>
                    <ul className="grid gap-1">
                        {data.deals.map((d) => (
                            <li key={d.ulid}>
                                <a
                                    className="underline"
                                    href={`/deals/${d.ulid}`}
                                >
                                    {d.street}
                                </a>{' '}
                                <span className="text-muted-foreground">
                                    {d.status}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {data.contacts_total > 0 && (
                <div className="grid gap-1">
                    <h3 className="font-medium">
                        The brokerage&apos;s clients ({data.contacts_total})
                    </h3>
                    <ul className="flex flex-wrap gap-x-4 gap-y-1">
                        {data.contacts.map((c) => (
                            <li key={c.ulid}>
                                <a
                                    className="underline"
                                    href={`/contacts/${c.ulid}`}
                                >
                                    {c.name}
                                </a>
                            </li>
                        ))}
                    </ul>
                    {data.contacts_total > data.contacts.length && (
                        <p className="text-muted-foreground">
                            And {data.contacts_total - data.contacts.length}{' '}
                            more.
                        </p>
                    )}
                </div>
            )}
            <form
                className="flex flex-wrap items-end gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    give.post(`/roster/${agentUlid}/handover`, {
                        preserveScroll: true,
                    });
                }}
            >
                <label className="grid gap-1">
                    <span className="font-medium">Or give all of it to</span>
                    <select
                        className="h-10 min-w-48 rounded-md border bg-background px-3"
                        value={give.data.to}
                        onChange={(e) => give.setData('to', e.target.value)}
                    >
                        <option value="">Choose an agent…</option>
                        {data.choices.map((c) => (
                            <option key={c.ulid} value={c.ulid}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                </label>
                <Button
                    type="submit"
                    size="lg"
                    disabled={give.data.to === '' || give.processing}
                >
                    Hand over
                </Button>
                {give.errors.to && (
                    <p className="w-full text-destructive" role="alert">
                        {give.errors.to}
                    </p>
                )}
            </form>
            <p className="text-muted-foreground">
                Each client&apos;s open leads and messages go with them, and the
                new agent is told.
            </p>
            <p className="text-muted-foreground">
                {first}&apos;s own contacts leave with them: if they have any,
                they are emailed a private link to download them.
            </p>
        </section>
    );
}

export default function RosterAgent({
    agent,
    records,
    canManage,
    isSelf,
    isOwner,
    onboarding,
    offboarding,
    handover = null,
    toSign,
    requests,
    ce,
    canVerify,
    customFields,
    mlsId = null,
    updates = [],
}: Props) {
    const add = useForm({
        kind: 'licence',
        state_code: '',
        number: '',
        issuer: '',
        coverage: '',
        expires_on: '',
    });
    const doc = useForm<{ kind: string; file: File | null }>({
        kind: 'agreement',
        file: null,
    });
    const opts = { preserveScroll: true };
    // Cory decision 1: offboarding stops while deals are still in the agent's name, unless the owner says why.
    const [leaveTick, setLeaveTick] = useState(false);
    const [leaveWhy, setLeaveWhy] = useState('');
    const pageErrors = (usePage().props as { errors?: Record<string, string> })
        .errors;

    return (
        <>
            <Head title={agent.name} />
            <div className="flex max-w-4xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title={agent.name}
                    description="Licenses, E&O, memberships and documents."
                />
                {isSelf && mlsId && <MlsIdCard data={mlsId} manage />}
                <CustomFieldsPanel
                    fields={customFields}
                    action={`/roster/${agent.ulid}/fields`}
                    canEdit={canManage}
                />
                {toSign.map((a) => (
                    <SignAgreement key={a.id} agreement={a} name={agent.name} />
                ))}
                {onboarding && (
                    <FlowPanel
                        title="Onboarding"
                        flow={onboarding}
                        canManage={canManage}
                        onComplete={
                            canManage
                                ? () =>
                                      router.post(
                                          `/roster/${agent.ulid}/flows/onboarding/complete`,
                                          {},
                                          { preserveScroll: true },
                                      )
                                : undefined
                        }
                    />
                )}
                {offboarding && offboarding.status !== 'cancelled' && (
                    <FlowPanel
                        title="Offboarding"
                        flow={offboarding}
                        canManage={canManage}
                        cancelUrl={
                            canManage
                                ? `/roster/${agent.ulid}/flows/offboarding/cancel`
                                : undefined
                        }
                        onComplete={
                            isOwner
                                ? () =>
                                      router.post(
                                          `/roster/${agent.ulid}/flows/offboarding/complete`,
                                          {
                                              leave_open: leaveTick
                                                  ? leaveWhy
                                                  : null,
                                          },
                                          { preserveScroll: true },
                                      )
                                : undefined
                        }
                    />
                )}
                {handover && (
                    <HandoverList
                        agent={agent.name}
                        agentUlid={agent.ulid}
                        data={handover}
                    />
                )}
                {handover && handover.deals.length > 0 && isOwner && (
                    <section
                        aria-labelledby="leave-open-heading"
                        className="grid gap-2 rounded-lg border border-amber-500/50 p-4 text-sm"
                    >
                        <h2 id="leave-open-heading" className="font-medium">
                            Keeping a deal with {agent.name.split(' ')[0]}?
                        </h2>
                        <p className="text-muted-foreground">
                            Offboarding cannot finish while deals are still in
                            their name, unless you say why. They will show on
                            Risk until another agent has them.
                        </p>
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                className="size-5"
                                checked={leaveTick}
                                onChange={(e) => setLeaveTick(e.target.checked)}
                            />
                            Leave these with {agent.name.split(' ')[0]}
                        </label>
                        {leaveTick && (
                            <Input
                                aria-label="Why these deals stay"
                                placeholder="For example: closing on Friday, they finish it as agreed"
                                value={leaveWhy}
                                onChange={(e) => setLeaveWhy(e.target.value)}
                            />
                        )}
                        {pageErrors?.leave_open && (
                            <p role="alert" className="text-destructive">
                                {pageErrors.leave_open}
                            </p>
                        )}
                    </section>
                )}
                {canManage && !isSelf && (
                    <FlowStarter
                        agent={agent.ulid}
                        onboarding={onboarding}
                        offboarding={offboarding}
                    />
                )}
                {requests.length > 0 && (
                    <Requests requests={requests} canManage={canManage} />
                )}
                <ul className="divide-y rounded-lg border text-sm">
                    {records.credentials.length === 0 && (
                        <li className="p-3 text-muted-foreground">
                            Nothing on file yet.
                        </li>
                    )}
                    {records.credentials.map((c) => (
                        <Row
                            key={c.ulid}
                            c={c}
                            canManage={canManage}
                            canVerify={canVerify}
                        />
                    ))}
                </ul>
                {canManage && (
                    <form
                        className="flex flex-wrap gap-2 rounded-lg border p-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            add.post(`/roster/${agent.ulid}/credentials`, {
                                ...opts,
                                onSuccess: () => add.reset(),
                            });
                        }}
                    >
                        <select
                            aria-label="Record type"
                            className={select}
                            value={add.data.kind}
                            onChange={(e) =>
                                add.setData('kind', e.target.value)
                            }
                        >
                            {Object.entries(kinds).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                        {add.data.kind === 'licence' && (
                            <Input
                                aria-label="State"
                                placeholder="State (TX)"
                                maxLength={2}
                                className="w-24"
                                value={add.data.state_code}
                                onChange={(e) =>
                                    add.setData('state_code', e.target.value)
                                }
                            />
                        )}
                        {add.data.kind !== 'eo' && (
                            <Input
                                aria-label="Number"
                                placeholder={
                                    add.data.kind === 'licence'
                                        ? 'License number'
                                        : 'Member ID'
                                }
                                className="w-40"
                                value={add.data.number}
                                onChange={(e) =>
                                    add.setData('number', e.target.value)
                                }
                            />
                        )}
                        {add.data.kind !== 'licence' && (
                            <Input
                                aria-label="Issuer"
                                placeholder={
                                    add.data.kind === 'eo'
                                        ? 'Insurer'
                                        : add.data.kind === 'mls'
                                          ? 'MLS name'
                                          : 'Association name'
                                }
                                className="w-48"
                                value={add.data.issuer}
                                onChange={(e) =>
                                    add.setData('issuer', e.target.value)
                                }
                            />
                        )}
                        {add.data.kind === 'eo' && (
                            <Input
                                aria-label="Coverage per claim ($)"
                                type="number"
                                placeholder="Coverage $"
                                className="w-32"
                                value={add.data.coverage}
                                onChange={(e) =>
                                    add.setData('coverage', e.target.value)
                                }
                            />
                        )}
                        <Input
                            aria-label="Expires on"
                            type="date"
                            className="w-40"
                            value={add.data.expires_on}
                            onChange={(e) =>
                                add.setData('expires_on', e.target.value)
                            }
                        />
                        <Button type="submit" size="sm">
                            Add
                        </Button>
                        {Object.values(add.errors)[0] && (
                            <p role="alert" className="w-full text-destructive">
                                {Object.values(add.errors)[0]}
                            </p>
                        )}
                    </form>
                )}
                {updates.length > 0 && (
                    <UpdatesTable
                        updates={updates}
                        who={isSelf ? 'you' : agent.name.split(' ')[0]}
                    />
                )}
                <section className="grid gap-2 rounded-lg border p-4 text-sm">
                    <h2 className="font-semibold">Documents</h2>
                    {records.documents.length === 0 ? (
                        <p className="text-muted-foreground">None yet.</p>
                    ) : (
                        records.documents.map((d) => (
                            <a
                                key={d.ulid}
                                className="underline"
                                href={`/roster/documents/${d.ulid}`}
                            >
                                {docKinds[d.kind] ?? d.kind}: {d.filename}
                            </a>
                        ))
                    )}
                    {canManage && (
                        <form
                            className="flex flex-wrap items-center gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                doc.post(`/roster/${agent.ulid}/documents`, {
                                    ...opts,
                                    forceFormData: true,
                                });
                            }}
                        >
                            <select
                                aria-label="Document type"
                                className={select}
                                value={doc.data.kind}
                                onChange={(e) =>
                                    doc.setData('kind', e.target.value)
                                }
                            >
                                {Object.entries(docKinds).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v}
                                    </option>
                                ))}
                            </select>
                            <input
                                aria-label="File"
                                type="file"
                                accept="application/pdf,image/*"
                                onChange={(e) =>
                                    doc.setData(
                                        'file',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                            />
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={!doc.data.file}
                            >
                                Upload
                            </Button>
                            {Object.values(doc.errors)[0] && (
                                <p
                                    role="alert"
                                    className="w-full text-destructive"
                                >
                                    {Object.values(doc.errors)[0]}
                                </p>
                            )}
                        </form>
                    )}
                </section>
                {records.history.length > 0 && (
                    <details className="text-sm">
                        <summary className="cursor-pointer text-muted-foreground">
                            Earlier records ({records.history.length})
                        </summary>
                        <ul className="mt-2 grid gap-1">
                            {records.history.map((c) => (
                                <li
                                    key={c.ulid}
                                    className="text-muted-foreground"
                                >
                                    {title(c)} · expired/replaced{' '}
                                    {c.expires_on ?? ''}
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
                {isSelf && <UpdateForm />}
                <CePanel
                    agent={isSelf ? 'me' : agent.ulid}
                    ce={ce}
                    canManage={canManage}
                    canLog={isSelf || canManage}
                />
            </div>
        </>
    );
}

RosterAgent.layout = {
    breadcrumbs: [{ title: 'Roster and compliance', href: '/roster' }],
};

function FlowStarter({
    agent,
    onboarding,
    offboarding,
}: {
    agent: string;
    onboarding: Flow | null;
    offboarding: Flow | null;
}) {
    const off = useForm({
        kind: 'offboarding',
        leaving_on: new Date().toISOString().slice(0, 10),
        reason: '',
    });
    // QA 28 Dec (N022): a second press to confirm, so offboarding never starts by accident.
    const [confirming, setConfirming] = useState(false);

    return (
        <section className="flex flex-wrap items-center gap-2 text-sm">
            {!onboarding && (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() =>
                        router.post(
                            `/roster/${agent}/flows`,
                            { kind: 'onboarding' },
                            { preserveScroll: true },
                        )
                    }
                >
                    Start onboarding
                </Button>
            )}
            {(!offboarding || offboarding.status !== 'open') && (
                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!confirming) {
                            setConfirming(true);
                            return;
                        }
                        off.post(`/roster/${agent}/flows`, {
                            preserveScroll: true,
                            onSuccess: () => setConfirming(false),
                        });
                    }}
                >
                    Leaving on{' '}
                    <Input
                        aria-label="Leaving on"
                        type="date"
                        className="w-40"
                        value={off.data.leaving_on}
                        onChange={(e) =>
                            off.setData('leaving_on', e.target.value)
                        }
                    />
                    <Input
                        aria-label="Reason for leaving"
                        placeholder="Reason"
                        className="w-48"
                        value={off.data.reason}
                        onChange={(e) => off.setData('reason', e.target.value)}
                    />
                    {confirming ? (
                        <span
                            role="alert"
                            className="flex flex-wrap items-center gap-2 rounded border border-amber-500/60 px-2 py-1"
                        >
                            Start offboarding, leaving on{' '}
                            {formatDay(off.data.leaving_on)}? You can cancel it
                            until it is completed.
                            <Button type="submit" size="sm">
                                Yes, start
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => setConfirming(false)}
                            >
                                No
                            </Button>
                        </span>
                    ) : (
                        <Button
                            type="submit"
                            size="sm"
                            variant="ghost"
                            disabled={off.data.reason.length < 3}
                        >
                            Start offboarding
                        </Button>
                    )}
                </form>
            )}
        </section>
    );
}

function Requests({
    requests,
    canManage,
}: {
    requests: Props['requests'];
    canManage: boolean;
}) {
    // Story 1: one reason per update, so typing a reason for one row never fills in the others.
    const [notes, setNotes] = useState<Record<string, string>>({});
    // QA 28 Dec (N026): why an approval did not go through, next to the updates.
    const errors = (usePage().props as { errors?: Record<string, string> })
        .errors;

    return (
        <section className="grid gap-2 rounded-lg border border-amber-300 p-4 text-sm">
            <h2 className="font-semibold">Updates waiting for approval</h2>
            {(errors?.request || errors?.note || errors?.roster) && (
                <p role="alert" className="text-destructive">
                    {errors.request || errors.note || errors.roster}
                </p>
            )}
            {requests.map((r) => (
                <div key={r.ulid} className="flex flex-wrap items-center gap-2">
                    <span>
                        {kinds[r.kind]}
                        {r.data.state_code ? ` ${r.data.state_code}` : ''}
                        {r.data.number ? ` ${r.data.number}` : ''}
                        {r.data.issuer ? ` — ${r.data.issuer}` : ''}
                        {r.data.expires_on
                            ? `, expires ${formatDay(r.data.expires_on)}`
                            : ''}
                    </span>
                    {r.document && (
                        <a
                            className="underline"
                            href={`/roster/documents/${r.document}`}
                        >
                            Document
                        </a>
                    )}
                    {canManage && (
                        <>
                            <Button
                                size="sm"
                                onClick={() =>
                                    router.post(
                                        `/roster/requests/${r.ulid}/decide`,
                                        { approve: true },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Approve
                            </Button>
                            <Input
                                aria-label="Reason if rejecting"
                                placeholder="Reason if rejecting"
                                className="w-48"
                                value={notes[r.ulid] ?? ''}
                                onChange={(e) =>
                                    setNotes({
                                        ...notes,
                                        [r.ulid]: e.target.value,
                                    })
                                }
                            />
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={(notes[r.ulid] ?? '').length < 5}
                                onClick={() =>
                                    router.post(
                                        `/roster/requests/${r.ulid}/decide`,
                                        {
                                            approve: false,
                                            note: notes[r.ulid] ?? '',
                                        },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Reject
                            </Button>
                        </>
                    )}
                </div>
            ))}
        </section>
    );
}

function UpdateForm() {
    const [fileKey, setFileKey] = useState(0);
    const form = useForm<{
        kind: string;
        state_code: string;
        number: string;
        issuer: string;
        expires_on: string;
        file: File | null;
    }>({
        kind: 'licence',
        state_code: '',
        number: '',
        issuer: '',
        expires_on: '',
        file: null,
    });

    return (
        <form
            className="grid gap-2 rounded-lg border p-4 text-sm"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/roster/me/requests', {
                    forceFormData: true,
                    preserveScroll: true,
                    // QA 28 Dec (#18): the file box empties too, ready for the next document.
                    onSuccess: () => {
                        form.reset();
                        setFileKey((k) => k + 1);
                    },
                });
            }}
        >
            <h2 className="font-semibold">Send an update</h2>
            <p className="text-muted-foreground">
                Renewed your license or E&O? Send it here with the document; it
                takes effect when your brokerage approves.
            </p>
            <span className="flex flex-wrap gap-2">
                <select
                    aria-label="What you are updating"
                    className={select}
                    value={form.data.kind}
                    onChange={(e) => form.setData('kind', e.target.value)}
                >
                    {Object.entries(kinds).map(([k, v]) => (
                        <option key={k} value={k}>
                            {v}
                        </option>
                    ))}
                </select>
                {form.data.kind === 'licence' && (
                    <Input
                        aria-label="State"
                        placeholder="State"
                        maxLength={2}
                        className="w-20"
                        value={form.data.state_code}
                        onChange={(e) =>
                            form.setData('state_code', e.target.value)
                        }
                    />
                )}
                {form.data.kind !== 'eo' && (
                    <Input
                        aria-label="Number"
                        placeholder="Number"
                        className="w-36"
                        value={form.data.number}
                        onChange={(e) => form.setData('number', e.target.value)}
                    />
                )}
                {form.data.kind !== 'licence' && (
                    <Input
                        aria-label="Issuer"
                        placeholder={
                            form.data.kind === 'eo' ? 'Insurer' : 'Name'
                        }
                        className="w-40"
                        value={form.data.issuer}
                        onChange={(e) => form.setData('issuer', e.target.value)}
                    />
                )}
                <Input
                    aria-label="Expires on"
                    type="date"
                    className="w-40"
                    value={form.data.expires_on}
                    onChange={(e) => form.setData('expires_on', e.target.value)}
                />
                <input
                    aria-label="Document"
                    key={fileKey}
                    type="file"
                    accept="application/pdf,image/*"
                    onChange={(e) =>
                        form.setData('file', e.target.files?.[0] ?? null)
                    }
                />
                <Button type="submit" size="sm" disabled={!form.data.file}>
                    Send for approval
                </Button>
            </span>
            {Object.values(form.errors)[0] && (
                <p role="alert" className="text-destructive">
                    {Object.values(form.errors)[0]}
                </p>
            )}
        </form>
    );
}
