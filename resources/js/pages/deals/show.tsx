import { roleLabel } from '@/lib/deal-roles';
import {
    ClosingPanel,
    type ClosingProps,
} from '@/components/deals/closing-panel';
import { WinCardPanel, type WinCard } from '@/components/deals/win-card';
import {
    MoneyDesk,
    type Cda,
    type Deposit,
    type Referral,
} from '@/components/deals/money-desk';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { CameraIcon, UploadIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import {
    DocIqPanel,
    DocRow,
    type DealDocument,
    type Fact,
} from '@/components/deals/doc-iq';
import {
    DealIqPanel,
    type DealIqProps,
} from '@/components/deals/deal-iq-panel';
import { DealPay, type PayOverrides } from '@/components/deals/deal-pay';
import {
    PlaybookPanel,
    type PlaybookProps,
} from '@/components/deals/playbook-panel';
import { PortalPanel, type PortalProps } from '@/components/deals/portal-panel';
import { KeyDates, type KeyDate } from '@/components/deals/key-dates';
import {
    CompliancePanel,
    type Compliance,
} from '@/components/deals/compliance-panel';
import { DealAgents, type DealAgent } from '@/components/deals/deal-agents';
import {
    WhoGetsPaid,
    type WhoGetsPaidData,
} from '@/components/deals/who-gets-paid';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat-card';
import { usd } from '@/lib/cents';
import { WhyCanISee } from '@/components/why-can-i-see';
import { CustomFieldsPanel } from '@/components/custom-fields-panel';
import type { CustomFieldValue } from '@/components/custom-fields-panel';

type Item = {
    ulid: string;
    label: string;
    required: boolean;
    stage: string;
    status: string;
    fix_reason: string | null;
    added_reason: string | null;
    overdue: boolean;
    documents: DealDocument[];
};
type Props = {
    deal: {
        ulid: string;
        street: string;
        city: string | null;
        state_code: string;
        postal_code: string | null;
        type: string;
        status: string;
        price_cents: number;
        gci_cents: number | null;
        commission_hidden: boolean;
        mls_number: string | null;
        contract_date: string | null;
        closing_date: string | null;
        closed_on: string | null;
        locked: boolean;
        imported_from: string | null;
        money_status: string | null;
        money_note: string | null;
        pay_overrides: PayOverrides;
        agent_paid_outside: boolean;
        cancel_reason: string | null;
        agent: string | null;
    };
    parties: {
        role: string;
        name: string;
        company: string | null;
        email: string | null;
        phone: string | null;
    }[];
    items: Item[];
    missing: { label: string; status: string }[];
    dates: KeyDate[];
    unsorted: DealDocument[];
    emailIn: string;
    facts: Fact[];
    compliance: Compliance;
    reviewer: boolean;
    reasons: string[];
    risk: { score: number; level: string; reasons: string[] };
    whoGetsPaid?: WhoGetsPaidData | null;
    /** DA1: the other side of a dual deal. */
    dual?: {
        side: 'seller' | 'buyer';
        other: {
            ulid: string;
            agent: string | null;
            status: string;
            gci_cents: number | null;
        } | null;
        warning: string | null;
        consent: boolean;
    } | null;
    dealAgents?: DealAgent[];
    agentChoices?: { ulid: string; name: string }[] | null;
    customFields: CustomFieldValue[];
    dealIq: DealIqProps;
    portal: PortalProps;
    playbook: PlaybookProps;
    closing: ClosingProps;
};

const statusLabel: Record<string, string> = {
    missing: 'Needed',
    field_missing: 'Fill in under More details',
    submitted: 'Waiting for review',
    needs_fix: 'Needs a fix',
    approved: 'Approved',
    waived: 'Not needed',
};

function ChecklistItem({
    item,
    deal,
    reviewer,
    reasons,
}: {
    item: Item;
    deal: Props['deal'];
    reviewer: boolean;
    reasons: string[];
}) {
    const file = useRef<HTMLInputElement>(null);
    const photo = useRef<HTMLInputElement>(null);
    const [reason, setReason] = useState('');
    const send = (f: File | undefined, via: string) =>
        f &&
        router.post(
            `/deals/${deal.ulid}/documents`,
            { file: f, item: item.ulid, via },
            { forceFormData: true, preserveScroll: true },
        );

    return (
        <li id={`item-${item.ulid}`} className="grid gap-2 p-3 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-medium">
                    {item.label}
                    {!item.required && (
                        <span className="font-normal text-muted-foreground">
                            {' '}
                            (if applicable)
                        </span>
                    )}
                </span>
                <span className="flex gap-1">
                    {item.overdue && (
                        <Badge variant="destructive">Overdue for review</Badge>
                    )}
                    <Badge
                        variant={
                            item.status === 'approved'
                                ? 'secondary'
                                : item.status === 'needs_fix'
                                  ? 'destructive'
                                  : 'outline'
                        }
                    >
                        {statusLabel[item.status]}
                    </Badge>
                </span>
            </div>
            {item.fix_reason && item.status === 'needs_fix' && (
                <p className="text-destructive">Fix: {item.fix_reason}</p>
            )}
            {item.added_reason && (
                <p className="text-xs text-muted-foreground">
                    {item.added_reason}
                </p>
            )}
            {item.documents.map((d) => (
                <DocRow key={d.ulid} doc={d} dealUlid={deal.ulid} />
            ))}
            {!deal.locked && (
                <span className="flex flex-wrap gap-2">
                    <input
                        ref={file}
                        type="file"
                        className="hidden"
                        aria-label={`Upload ${item.label}`}
                        onChange={(e) => send(e.target.files?.[0], 'upload')}
                    />
                    <input
                        ref={photo}
                        type="file"
                        accept="image/*"
                        capture="environment"
                        className="hidden"
                        aria-label={`Photo of ${item.label}`}
                        onChange={(e) => send(e.target.files?.[0], 'photo')}
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => file.current?.click()}
                    >
                        <UploadIcon aria-hidden="true" />
                        Upload
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => photo.current?.click()}
                    >
                        <CameraIcon aria-hidden="true" />
                        Photo
                    </Button>
                    {reviewer &&
                        ['submitted', 'needs_fix'].includes(item.status) && (
                            <Button
                                size="sm"
                                onClick={() =>
                                    router.post(
                                        `/deals/items/${item.ulid}/review`,
                                        { action: 'approve' },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Approve
                            </Button>
                        )}
                </span>
            )}
            {reviewer &&
                !deal.locked &&
                item.status !== 'approved' &&
                item.status !== 'waived' && (
                    <span className="flex flex-wrap gap-2">
                        <Input
                            aria-label="What to fix, or why not needed"
                            list={`reasons-${item.ulid}`}
                            placeholder="What to fix, or why it's not needed"
                            className="max-w-md"
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                        />
                        <datalist id={`reasons-${item.ulid}`}>
                            {reasons.map((r) => (
                                <option key={r} value={r} />
                            ))}
                        </datalist>
                        {item.status === 'submitted' && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={reason.length < 5}
                                onClick={() =>
                                    router.post(
                                        `/deals/items/${item.ulid}/review`,
                                        { action: 'fix', reason },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Request fix
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={reason.length < 5}
                            onClick={() =>
                                router.post(
                                    `/deals/items/${item.ulid}/review`,
                                    { action: 'waive', reason },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Not needed
                        </Button>
                    </span>
                )}
        </li>
    );
}

/** PG2: which part of the deal page the address points at (#documents, #money…). */
function dealTab(): string {
    const h =
        typeof window === 'undefined'
            ? ''
            : window.location.hash.replace('#', '');

    return h === 'money-desk'
        ? 'money'
        : ['overview', 'documents', 'people', 'closing', 'money'].includes(h)
          ? h
          : 'overview';
}

/** One deal: overview, status, checklist with uploads and review, parties. */
export default function ShowDeal({
    deal,
    parties,
    items,
    missing,
    customFields,
    dealIq,
    portal,
    playbook,
    closing,
    dates,
    unsorted,
    emailIn,
    facts,
    compliance,
    reviewer,
    reasons,
    risk,
    whoGetsPaid = null,
    dealAgents = [],
    dual = null,
    agentChoices = null,
    deposits,
    referrals,
    winCard,
    cdas,
    titles,
    dealTitle = null,
    can,
}: Props & {
    deposits: Deposit[];
    referrals: Referral[];
    winCard: WinCard | null;
    cdas: Cda[];
    titles: { ulid: string; name: string }[];
    dealTitle?: { name: string; ulid: string | null; verified: boolean } | null;
    can: {
        trust: boolean;
        approveCda: boolean;
        export: boolean;
        managePay?: boolean;
    };
}) {
    const contract = useForm({
        status: 'under_contract',
        price: deal.price_cents ? String(deal.price_cents / 100) : '',
        // Start from what the deal already knows (an accepted offer, the listing appointment): nothing typed twice.
        gci: deal.gci_cents ? String(deal.gci_cents / 100) : '',
        buyer_gci: '',
        contract_date: deal.contract_date?.slice(0, 10) ?? '',
        closing_date: deal.closing_date?.slice(0, 10) ?? '',
    });
    const money = useForm({
        price: deal.price_cents ? String(deal.price_cents / 100) : '',
        gci: deal.gci_cents ? String(deal.gci_cents / 100) : '',
    });
    const [reason, setReason] = useState('');
    // QA2: closing asks first, with the day it closed (the expected closing date, or today; never later than today).
    const today = new Date().toISOString().slice(0, 10);
    const [confirmClose, setConfirmClose] = useState(false);
    const [closeError, setCloseError] = useState<string | null>(null);
    const [closedOn, setClosedOn] = useState(
        deal.closing_date && deal.closing_date <= today
            ? deal.closing_date
            : today,
    );

    // PG2: the deal in parts (Overview, Documents, People and portal, Closing, Money); the part is kept in the
    // address (#documents) so links and the back button land on it.
    const [tab, setTab] = useState(dealTab);
    useEffect(() => {
        const onHash = () => setTab(dealTab());
        window.addEventListener('hashchange', onHash);

        return () => window.removeEventListener('hashchange', onHash);
    }, []);
    const choose = (key: string) => {
        setTab(key);
        try {
            window.history.replaceState(window.history.state, '', `#${key}`);
        } catch {
            // Some browsers refuse; the tab still changes.
        }
    };
    const todo = items.filter(
        (i) => i.required && !['approved', 'waived'].includes(i.status),
    ).length;
    const tabs: [string, string][] = [
        ['overview', 'Overview'],
        ['documents', todo > 0 ? `Documents (${todo} to do)` : 'Documents'],
        ['people', 'People and portal'],
        ['closing', 'Closing'],
        ['money', 'Money'],
    ];

    return (
        <>
            <Head title={deal.street} />
            <div className="flex max-w-5xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title={deal.street}
                    description={`${[deal.city, deal.state_code, deal.postal_code].filter(Boolean).join(', ')} · ${deal.agent ?? ''}${deal.locked ? ' · Closed and locked' : ''}${deal.imported_from ? ` · Brought over from ${deal.imported_from}` : ''}`}
                    actions={
                        // QA 18 Dec (Dinakar BUG-027): the contract and forms are one tap from the top of the deal.
                        <>
                            {!deal.locked && (
                                <Button asChild size="sm">
                                    <Link
                                        href={`/forms/deals/${deal.ulid}/contract`}
                                    >
                                        Write the contract
                                    </Link>
                                </Button>
                            )}
                            <Button asChild size="sm" variant="outline">
                                <Link href={`/forms/deals/${deal.ulid}`}>
                                    Forms and signatures
                                </Link>
                            </Button>
                        </>
                    }
                />
                <section
                    aria-label="This deal at a glance"
                    className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <StatCard
                        label="Status"
                        value={
                            <span className="capitalize">
                                {deal.status.replace('_', ' ')}
                            </span>
                        }
                    />
                    <StatCard label="Price" value={usd(deal.price_cents)} />
                    <StatCard
                        label="Commission (GCI)"
                        value={
                            deal.commission_hidden
                                ? 'Hidden'
                                : deal.gci_cents
                                  ? usd(deal.gci_cents)
                                  : '—'
                        }
                    />
                    <StatCard
                        label={deal.closed_on ? 'Closed on' : 'Closing'}
                        value={
                            (deal.closed_on ?? deal.closing_date)
                                ? new Date(
                                      `${deal.closed_on ?? deal.closing_date}T00:00:00`,
                                  ).toLocaleDateString('en-US')
                                : '—'
                        }
                    />
                    {deal.cancel_reason && (
                        <p className="rounded-lg border p-3 text-sm sm:col-span-2 lg:col-span-4">
                            Fell through: {deal.cancel_reason}
                        </p>
                    )}
                </section>
                {/* QA 30 Dec (B199): no risk warning on a closed, cancelled or locked deal. */}
                {risk.level !== 'low' &&
                    !deal.locked &&
                    !['closed', 'cancelled', 'withdrawn', 'expired'].includes(
                        deal.status,
                    ) && (
                        <p
                            role="status"
                            className={`rounded-lg border p-3 ${risk.level === 'high' ? 'border-destructive text-destructive' : ''}`}
                        >
                            <strong>Risk {risk.score} of 100</strong> (
                            {risk.level}
                            ): {risk.reasons.join(', ')}. Fix these and it
                            drops.
                        </p>
                    )}
                {dual && (
                    <section
                        aria-label="Dual deal"
                        className="grid gap-2 rounded-lg border border-indigo-300 bg-indigo-50 p-4 text-indigo-950 dark:border-indigo-800 dark:bg-indigo-950 dark:text-indigo-100"
                    >
                        <p>
                            <strong>
                                Dual deal: your brokerage is on both sides.
                            </strong>{' '}
                            {dual.side === 'seller'
                                ? 'This is the seller (listing) side. The buyer side has its own commission and agents and is paid on its own.'
                                : 'This is the buyer side. Its status changes with the seller side.'}
                            {dual.other && (
                                <>
                                    {' '}
                                    <Link
                                        href={`/deals/${dual.other.ulid}`}
                                        className="font-medium underline underline-offset-2"
                                    >
                                        Open the{' '}
                                        {dual.side === 'seller'
                                            ? 'buyer'
                                            : 'seller'}{' '}
                                        side
                                        {dual.other.agent
                                            ? ` (${dual.other.agent})`
                                            : ''}
                                    </Link>
                                </>
                            )}
                        </p>
                        {!dual.consent && (
                            <p>
                                Before it goes under contract, upload the signed
                                dual agency consent (both the buyer and the
                                seller sign it).
                            </p>
                        )}
                        {dual.warning && (
                            <p className="font-medium text-amber-800 dark:text-amber-200">
                                {dual.warning}
                            </p>
                        )}
                    </section>
                )}
                {deal.status === 'pre_contract' && dual?.side !== 'buyer' && (
                    <form
                        className="flex flex-wrap items-end gap-2 rounded-lg border p-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            contract.post(`/deals/${deal.ulid}/status`, {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <span className="w-full font-medium">
                            Under contract
                        </span>
                        <label className="grid gap-1">
                            Price ($)
                            <Input
                                aria-label="Contract price ($)"
                                placeholder="Price $"
                                type="number"
                                className="w-36"
                                value={contract.data.price}
                                onChange={(e) =>
                                    contract.setData('price', e.target.value)
                                }
                            />
                        </label>
                        <label className="grid gap-1">
                            {dual
                                ? 'Seller side commission ($)'
                                : 'Commission (GCI $)'}
                            <Input
                                aria-label={
                                    dual
                                        ? 'Seller side commission ($)'
                                        : 'Commission (GCI $)'
                                }
                                placeholder={dual ? 'Seller side $' : 'GCI $'}
                                type="number"
                                className="w-32"
                                value={contract.data.gci}
                                onChange={(e) =>
                                    contract.setData('gci', e.target.value)
                                }
                            />
                        </label>
                        {dual && (
                            <Input
                                aria-label="Buyer side commission ($)"
                                placeholder="Buyer side $"
                                type="number"
                                className="w-32"
                                value={contract.data.buyer_gci}
                                onChange={(e) =>
                                    contract.setData(
                                        'buyer_gci',
                                        e.target.value,
                                    )
                                }
                            />
                        )}
                        <label className="grid gap-1">
                            Contract date
                            <Input
                                type="date"
                                value={contract.data.contract_date}
                                onChange={(e) =>
                                    contract.setData(
                                        'contract_date',
                                        e.target.value,
                                    )
                                }
                            />
                        </label>
                        <label className="grid gap-1">
                            Expected closing
                            <Input
                                type="date"
                                value={contract.data.closing_date}
                                onChange={(e) =>
                                    contract.setData(
                                        'closing_date',
                                        e.target.value,
                                    )
                                }
                            />
                        </label>
                        <Button type="submit">Mark under contract</Button>
                        {Object.values(contract.errors).length > 0 && (
                            <p role="alert" className="w-full text-destructive">
                                {Object.values(contract.errors)[0]}
                            </p>
                        )}
                    </form>
                )}
                {/* QA 30 Dec (B161): a wrong price or commission can be corrected while the deal is open. */}
                {deal.status === 'under_contract' &&
                    !deal.commission_hidden && (
                        <details className="rounded-lg border p-4 text-sm">
                            <summary className="cursor-pointer font-medium">
                                Correct the price or commission
                            </summary>
                            <form
                                className="mt-3 flex flex-wrap items-end gap-2"
                                noValidate
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    money.post(`/deals/${deal.ulid}/money`, {
                                        preserveScroll: true,
                                    });
                                }}
                            >
                                <label className="grid gap-1">
                                    Price ($)
                                    <Input
                                        type="number"
                                        className="w-36"
                                        value={money.data.price}
                                        onChange={(e) =>
                                            money.setData(
                                                'price',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </label>
                                <label className="grid gap-1">
                                    Commission (GCI $)
                                    <Input
                                        type="number"
                                        className="w-32"
                                        value={money.data.gci}
                                        onChange={(e) =>
                                            money.setData('gci', e.target.value)
                                        }
                                    />
                                </label>
                                <Button
                                    type="submit"
                                    variant="outline"
                                    disabled={money.processing}
                                >
                                    Save the amounts
                                </Button>
                                {Object.values(money.errors).length > 0 && (
                                    <p
                                        role="alert"
                                        className="w-full text-destructive"
                                    >
                                        {Object.values(money.errors)[0]}
                                    </p>
                                )}
                            </form>
                        </details>
                    )}
                {/* QA 16 Dec (Lakshmi F12): where to record the title company's payment, from the deal itself. */}
                {['under_contract', 'closed'].includes(deal.status) &&
                    reviewer && (
                        <p className="text-sm">
                            <Link
                                href="/finance/receipts"
                                className="underline underline-offset-4"
                            >
                                Record the title company&apos;s payment
                            </Link>{' '}
                            <span className="text-muted-foreground">
                                (Money › More › Money received)
                            </span>
                        </p>
                    )}
                {['pre_contract', 'under_contract'].includes(deal.status) && (
                    <section className="flex flex-wrap items-center gap-2 rounded-lg border p-4 text-sm">
                        {deal.status === 'under_contract' &&
                            reviewer &&
                            !confirmClose && (
                                <Button
                                    disabled={missing.length > 0}
                                    onClick={() => setConfirmClose(true)}
                                >
                                    Close the deal
                                </Button>
                            )}
                        {/* QA 16 Dec (Lakshmi B026): the agent tells the brokerage it closed; the brokerage checks and closes it. */}
                        {deal.status === 'under_contract' && !reviewer && (
                            <form
                                className="flex w-full flex-wrap items-end gap-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    router.post(
                                        `/deals/${deal.ulid}/ask-to-close`,
                                        { closed_on: closedOn },
                                        { preserveScroll: true },
                                    );
                                }}
                            >
                                <label className="grid gap-1">
                                    <span className="text-xs">
                                        It closed on
                                    </span>
                                    <Input
                                        type="date"
                                        max={today}
                                        value={closedOn}
                                        onChange={(e) =>
                                            setClosedOn(e.target.value)
                                        }
                                    />
                                </label>
                                <Button type="submit" disabled={!closedOn}>
                                    Ask my broker to close it
                                </Button>
                            </form>
                        )}
                        {deal.status === 'under_contract' &&
                            reviewer &&
                            confirmClose && (
                                <div
                                    role="group"
                                    aria-label="Confirm closing"
                                    className="flex w-full flex-wrap items-end gap-2 rounded border border-amber-300 bg-amber-50 p-3 text-amber-950"
                                >
                                    <p className="w-full">
                                        Closing works out the final commission
                                        and revenue share and locks the deal. It
                                        can't be undone here.
                                    </p>
                                    <label className="grid gap-1">
                                        <span className="text-xs">
                                            Closing date
                                        </span>
                                        <Input
                                            type="date"
                                            max={today}
                                            className="bg-background"
                                            value={closedOn}
                                            onChange={(e) =>
                                                setClosedOn(e.target.value)
                                            }
                                        />
                                    </label>
                                    <Button
                                        disabled={!closedOn}
                                        onClick={() =>
                                            router.post(
                                                `/deals/${deal.ulid}/status`,
                                                {
                                                    status: 'closed',
                                                    closed_on: closedOn,
                                                },
                                                {
                                                    preserveScroll: true,
                                                    // QA 19 Dec (Usha 13): say why it can't close (a blocker, approvals).
                                                    onError: (e) =>
                                                        setCloseError(
                                                            Object.values(
                                                                e,
                                                            )[0] ??
                                                                'The deal could not be closed.',
                                                        ),
                                                    onSuccess: () => {
                                                        setCloseError(null);
                                                        setConfirmClose(false);
                                                    },
                                                },
                                            )
                                        }
                                    >
                                        Yes, close it
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        onClick={() => setConfirmClose(false)}
                                    >
                                        Not yet
                                    </Button>
                                    {closeError && (
                                        <p
                                            role="alert"
                                            className="w-full text-destructive"
                                        >
                                            {closeError}
                                        </p>
                                    )}
                                </div>
                            )}
                        {missing.length > 0 && (
                            <span className="text-muted-foreground">
                                {/* QA 16 Dec (Lakshmi B042): documents and details apart, so the count matches the Documents tab. */}
                                Still needed before closing:{' '}
                                {[
                                    missing.some(
                                        (m) => m.status !== 'field_missing',
                                    ) &&
                                        `documents (${missing.filter((m) => m.status !== 'field_missing').length}): ${missing
                                            .filter(
                                                (m) =>
                                                    m.status !==
                                                    'field_missing',
                                            )
                                            .map((m) => m.label)
                                            .join(', ')}`,
                                    missing.some(
                                        (m) => m.status === 'field_missing',
                                    ) &&
                                        `details under More details: ${missing
                                            .filter(
                                                (m) =>
                                                    m.status ===
                                                    'field_missing',
                                            )
                                            .map((m) => m.label)
                                            .join(', ')}`,
                                ]
                                    .filter(Boolean)
                                    .join('; ')}
                            </span>
                        )}
                        <Input
                            aria-label="Why it fell through"
                            placeholder="Why it fell through"
                            className="max-w-xs"
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                        />
                        <Button
                            variant="outline"
                            disabled={reason.length < 5}
                            onClick={() =>
                                router.post(
                                    `/deals/${deal.ulid}/status`,
                                    { status: 'fell_through', reason },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Fell through
                        </Button>
                    </section>
                )}
                <div
                    role="tablist"
                    aria-label="Parts of this deal"
                    className="sticky top-16 z-10 -mx-1 flex [scrollbar-width:thin] gap-1 overflow-x-auto overflow-y-hidden border-b bg-background px-1"
                >
                    {tabs.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            id={`deal-tab-${key}`}
                            aria-selected={tab === key}
                            aria-controls={`deal-panel-${key}`}
                            onClick={() => choose(key)}
                            className={`-mb-px shrink-0 border-b-[3px] px-3 py-2.5 text-[15px] font-medium whitespace-nowrap ${
                                tab === key
                                    ? 'border-primary text-foreground'
                                    : 'border-transparent text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <div
                    role="tabpanel"
                    id={`deal-panel-${tab}`}
                    aria-labelledby={`deal-tab-${tab}`}
                    className="flex flex-col gap-4"
                >
                    {tab === 'overview' && (
                        <>
                            <DealIqPanel
                                dealUlid={deal.ulid}
                                locked={deal.locked}
                                iq={dealIq}
                                parties={parties}
                            />
                            <KeyDates deal={deal.ulid} dates={dates} />
                            <CustomFieldsPanel
                                fields={customFields}
                                action={`/deals/${deal.ulid}/fields`}
                                canEdit={!deal.locked}
                            />
                            {winCard && (
                                <WinCardPanel ulid={deal.ulid} win={winCard} />
                            )}
                            <WhyCanISee url={`/deals/${deal.ulid}/why`} />
                        </>
                    )}
                    {tab === 'documents' && (
                        <>
                            <section className="grid gap-2">
                                <h2
                                    className="font-semibold"
                                    data-tour="checklist"
                                >
                                    Checklist
                                </h2>
                                <ul className="divide-y rounded-lg border">
                                    {items.map((i) => (
                                        <ChecklistItem
                                            key={i.ulid}
                                            item={i}
                                            deal={deal}
                                            reviewer={reviewer}
                                            reasons={reasons}
                                        />
                                    ))}
                                </ul>
                            </section>
                            <CompliancePanel
                                deal={deal.ulid}
                                compliance={compliance}
                                reviewer={reviewer}
                                locked={deal.locked}
                            />
                            <DocIqPanel
                                deal={deal.ulid}
                                locked={deal.locked}
                                unsorted={unsorted}
                                facts={facts}
                            />
                            <EmailIn address={emailIn} />
                        </>
                    )}
                    {tab === 'people' && (
                        <>
                            <section className="grid gap-2">
                                <h2 className="font-semibold">
                                    People on this deal
                                </h2>
                                <ul className="divide-y rounded-lg border text-sm">
                                    {parties.length === 0 && (
                                        <li className="p-3 text-muted-foreground">
                                            No one added yet.
                                        </li>
                                    )}
                                    {parties.map((p, i) => (
                                        <li key={i} className="p-3">
                                            <span>{roleLabel(p.role)}</span>:{' '}
                                            {p.name}
                                            {p.company
                                                ? ` (${p.company})`
                                                : ''}{' '}
                                            {p.email ?? ''} {p.phone ?? ''}
                                        </li>
                                    ))}
                                </ul>
                            </section>
                            <PortalPanel
                                dealUlid={deal.ulid}
                                portal={portal}
                                parties={parties}
                                roles={dealIq.roles}
                            />
                        </>
                    )}
                    {tab === 'closing' && (
                        <>
                            <ClosingPanel
                                dealUlid={deal.ulid}
                                locked={deal.locked}
                                closing={closing}
                            />
                            <PlaybookPanel
                                dealUlid={deal.ulid}
                                locked={deal.locked}
                                playbook={playbook}
                            />
                        </>
                    )}
                    {tab === 'money' && (
                        <>
                            <DealAgents
                                deal={deal.ulid}
                                agents={dealAgents}
                                choices={agentChoices}
                                locked={deal.locked}
                            />
                            {whoGetsPaid && <WhoGetsPaid data={whoGetsPaid} />}
                            {deal.status === 'closed' && can.managePay && (
                                <DealPay
                                    ulid={deal.ulid}
                                    status={deal.money_status}
                                    note={deal.money_note}
                                    overrides={deal.pay_overrides}
                                    importedFrom={deal.imported_from}
                                    paidOutside={deal.agent_paid_outside}
                                />
                            )}
                            <div id="money-desk" />
                            <MoneyDesk
                                deal={deal}
                                deposits={deposits}
                                referrals={referrals}
                                cdas={cdas}
                                titles={
                                    dealTitle
                                        ? titles.filter(
                                              (t) => t.ulid === dealTitle.ulid,
                                          )
                                        : titles
                                }
                                dealTitle={dealTitle}
                                reviewer={reviewer}
                                can={can}
                            />
                        </>
                    )}
                </div>
            </div>
        </>
    );
}

ShowDeal.layout = { breadcrumbs: [{ title: 'Deals', href: '/deals' }] };

/** LM1: the deal's own email address; attachments land in the unsorted documents. */
function EmailIn({ address }: { address: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <section className="flex flex-wrap items-center gap-2 rounded-lg border p-3 text-sm">
            <span className="font-medium">Email documents to this deal:</span>
            <code className="rounded bg-muted px-2 py-1 break-all">
                {address}
            </code>
            <Button
                size="sm"
                variant="outline"
                onClick={() => {
                    void navigator.clipboard
                        ?.writeText(address)
                        .then(() => setCopied(true));
                }}
            >
                {copied ? 'Copied' : 'Copy'}
            </Button>
            <span className="w-full text-muted-foreground">
                Give it to the lender, title company or the other agent. PDFs
                and photos arrive under &ldquo;Unsorted&rdquo; for you to file.
            </span>
        </section>
    );
}
