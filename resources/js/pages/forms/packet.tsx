import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import {
    NegotiationPanel,
    type NegotiationStep,
    type PacketChange,
} from '@/components/forms/negotiation-panel';
import {
    ClauseReviewPanel,
    SummaryPanel,
    type ClauseReview,
    type PacketSummary,
} from '@/components/forms/summary-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Field = { key: string; type: string; label: string; required: boolean };
type FormRow = {
    id: number;
    name: string;
    values: Record<string, string>;
    fields: Field[];
};
type Signer = {
    ulid?: string;
    role: string;
    name: string;
    email: string;
    phone: string | null;
    sign_order: number;
    status: string;
    signed_at?: string | null;
    decline_reason?: string | null;
    met_in_person?: boolean | null;
    id_required?: boolean;
    id_status?: string | null;
};
type Props = {
    packet: {
        ulid: string;
        title: string;
        status: string;
        kind: string;
        round: number;
        deal: { ulid: string; street: string };
    };
    forms: FormRow[];
    signers: Signer[];
    problems: string[];
    clauses: { title: string; body: string }[];
    events: { action: string; detail: string | null; at: string }[];
    negotiation: NegotiationStep[];
    changes: PacketChange[];
    templates: { ulid: string; name: string }[];
    risk: {
        flags: string[];
        owner: { owners: string[]; source: string } | null;
        override_reason: string | null;
        can_override: boolean;
        policy: string;
    };
    summary: PacketSummary;
    clause_review: ClauseReview;
    outdated: { form_id: number; name: string; edition: string }[];
    broker_review: {
        status: string | null;
        note: string | null;
        needed: boolean;
        can_decide: boolean;
    };
};

function FormValues({
    packet,
    form,
    clauses,
    locked,
}: {
    packet: string;
    form: FormRow;
    clauses: Props['clauses'];
    locked: boolean;
}) {
    const [values, setValues] = useState<Record<string, string>>({
        ...form.values,
    });

    return (
        <section className="grid gap-2 rounded-lg border p-4 text-sm">
            <div className="flex items-center justify-between gap-2">
                <h2 className="font-semibold">{form.name}</h2>
                <a
                    className="underline"
                    href={`/forms/packets/${packet}/forms/${form.id}/preview`}
                    target="_blank"
                    rel="noreferrer"
                >
                    Preview PDF
                </a>
            </div>
            <div className="grid gap-2 sm:grid-cols-2">
                {form.fields.map((f) => (
                    <label key={f.key} className="grid gap-1">
                        <span className="text-xs text-muted-foreground">
                            {f.label}
                            {f.required ? ' *' : ''}
                        </span>
                        {f.type === 'checkbox' ? (
                            <input
                                type="checkbox"
                                className="size-4"
                                disabled={locked}
                                checked={values[f.key] === '1'}
                                onChange={(e) =>
                                    setValues({
                                        ...values,
                                        [f.key]: e.target.checked ? '1' : '',
                                    })
                                }
                            />
                        ) : (
                            <Input
                                aria-label={f.label}
                                disabled={locked}
                                type={f.type === 'date' ? 'text' : 'text'}
                                value={values[f.key] ?? ''}
                                onChange={(e) =>
                                    setValues({
                                        ...values,
                                        [f.key]: e.target.value,
                                    })
                                }
                            />
                        )}
                    </label>
                ))}
            </div>
            {!locked &&
                clauses.length > 0 &&
                form.fields.some((f) => f.type === 'text') && (
                    <select
                        aria-label="Insert a clause"
                        className="justify-self-start rounded border bg-background px-2 py-1.5"
                        defaultValue=""
                        onChange={(e) => {
                            const clause = clauses[Number(e.target.value)];
                            const target =
                                form.fields.find(
                                    (f) =>
                                        f.type === 'text' &&
                                        (values[f.key] ?? '') === '',
                                ) ?? form.fields.find((f) => f.type === 'text');
                            if (clause && target)
                                setValues({
                                    ...values,
                                    [target.key]: `${values[target.key] ?? ''}${values[target.key] ? ' ' : ''}${clause.body}`,
                                });
                            e.target.value = '';
                        }}
                    >
                        <option value="">Insert a clause…</option>
                        {clauses.map((c, i) => (
                            <option key={c.title} value={i}>
                                {c.title}
                            </option>
                        ))}
                    </select>
                )}
            {!locked && (
                <Button
                    size="sm"
                    className="justify-self-start"
                    onClick={() =>
                        router.post(
                            `/forms/packets/${packet}/forms/${form.id}/values`,
                            { values },
                            { preserveScroll: true },
                        )
                    }
                >
                    Save
                </Button>
            )}
        </section>
    );
}

/** One packet: fill the forms, choose signers, check before sending. */
export default function Packet({
    packet,
    forms,
    signers,
    problems,
    clauses,
    events,
    negotiation,
    changes,
    templates,
    risk,
    summary,
    clause_review,
    outdated,
    broker_review,
}: Props) {
    const locked = packet.status !== 'draft';
    const signerForm = useForm<{ signers: Omit<Signer, 'status'>[] }>({
        signers: signers.map(
            ({ role, name, email, phone, sign_order, met_in_person }) => ({
                role,
                name,
                email,
                phone,
                sign_order,
                met_in_person: met_in_person ?? null,
            }),
        ),
    });
    const setSigner = (i: number, patch: Partial<Signer>) =>
        signerForm.setData(
            'signers',
            signerForm.data.signers.map((s, j) =>
                j === i ? { ...s, ...patch } : s,
            ),
        );

    return (
        <>
            <Head title={packet.title} />
            <div className="flex max-w-4xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title={packet.title}
                    description={packet.deal.street}
                    actions={
                        <Link
                            className="text-sm underline"
                            href={`/forms/deals/${packet.deal.ulid}`}
                        >
                            All forms for this deal
                        </Link>
                    }
                />
                <section
                    className={`grid gap-1 rounded-lg border p-4 text-sm ${problems.length ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-emerald-300 bg-emerald-50 text-emerald-900'}`}
                    role="status"
                >
                    <p className="font-medium">
                        {problems.length
                            ? `Before sending: ${problems.length} thing(s) to fix`
                            : 'Ready to send: nothing missing.'}
                    </p>
                    {problems.map((p) => (
                        <p key={p}>• {p}</p>
                    ))}
                    {outdated.length > 0 && (
                        <Button
                            size="sm"
                            variant="outline"
                            className="justify-self-start bg-background"
                            onClick={() =>
                                router.post(
                                    `/forms/packets/${packet.ulid}/newest-editions`,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Switch to the newest edition
                            {outdated.length > 1 ? 's' : ''} (keeps what you
                            filled in)
                        </Button>
                    )}
                </section>
                {negotiation.find((n) => n.ulid === packet.ulid)?.changes
                    .length ? (
                    <section className="grid gap-1 rounded-lg border border-sky-300 bg-sky-50/50 p-4 text-sm">
                        <p className="font-medium capitalize">
                            {packet.kind} — changed terms
                        </p>
                        {negotiation
                            .find((n) => n.ulid === packet.ulid)
                            ?.changes.map((c) => (
                                <p key={c}>• {c}</p>
                            ))}
                    </section>
                ) : null}
                <ClauseReviewPanel
                    packet={packet.ulid}
                    status={packet.status}
                    review={clause_review}
                />
                <RiskPanel packet={packet.ulid} risk={risk} signers={signers} />
                {forms.map((f) => (
                    <FormValues
                        key={f.id}
                        packet={packet.ulid}
                        form={f}
                        clauses={clauses}
                        locked={locked}
                    />
                ))}
                <section className="grid gap-2 rounded-lg border p-4 text-sm">
                    <h2 className="flex items-center gap-2 font-semibold">
                        Signers{' '}
                        <Badge variant="outline" className="capitalize">
                            {packet.status}
                        </Badge>
                    </h2>
                    {signerForm.data.signers.map((s, i) => (
                        <div key={i} className="flex flex-wrap gap-2">
                            <Input
                                aria-label="Order"
                                type="number"
                                min={1}
                                className="w-16"
                                disabled={locked}
                                value={s.sign_order}
                                onChange={(e) =>
                                    setSigner(i, {
                                        sign_order: Number(e.target.value),
                                    })
                                }
                            />
                            {/* QA 30 Dec (B258): a list of roles, not a code to type. */}
                            <select
                                aria-label="Role"
                                className="w-40 rounded-md border bg-background p-2 text-sm"
                                disabled={locked}
                                value={s.role}
                                onChange={(e) =>
                                    setSigner(i, { role: e.target.value })
                                }
                            >
                                <option value="">Choose who signs</option>
                                {[
                                    ['buyer1', 'Buyer 1'],
                                    ['buyer2', 'Buyer 2'],
                                    ['seller1', 'Seller 1'],
                                    ['seller2', 'Seller 2'],
                                    ['buyer_agent', "Buyer's agent"],
                                    ['listing_agent', "Seller's agent"],
                                    ...(s.role &&
                                    ![
                                        'buyer1',
                                        'buyer2',
                                        'seller1',
                                        'seller2',
                                        'buyer_agent',
                                        'listing_agent',
                                    ].includes(s.role)
                                        ? [
                                              [
                                                  s.role,
                                                  s.role.replaceAll('_', ' '),
                                              ],
                                          ]
                                        : []),
                                ].map(([value, label]) => (
                                    <option key={value} value={value}>
                                        {label}
                                    </option>
                                ))}
                            </select>
                            <Input
                                aria-label="Name"
                                placeholder="Name"
                                className="w-44"
                                disabled={locked}
                                value={s.name}
                                onChange={(e) =>
                                    setSigner(i, { name: e.target.value })
                                }
                            />
                            <Input
                                aria-label="Email"
                                placeholder="Email"
                                className="w-56"
                                disabled={locked}
                                value={s.email}
                                onChange={(e) =>
                                    setSigner(i, { email: e.target.value })
                                }
                            />
                            {!s.role.endsWith('_agent') && (
                                <select
                                    aria-label="Met in person"
                                    className="rounded border bg-background px-2 py-1.5"
                                    disabled={locked}
                                    value={
                                        s.met_in_person == null
                                            ? ''
                                            : s.met_in_person
                                              ? 'yes'
                                              : 'no'
                                    }
                                    onChange={(e) =>
                                        setSigner(i, {
                                            met_in_person:
                                                e.target.value === ''
                                                    ? null
                                                    : e.target.value === 'yes',
                                        })
                                    }
                                >
                                    <option value="">Met in person?</option>
                                    <option value="yes">Met in person</option>
                                    <option value="no">
                                        Not met in person
                                    </option>
                                </select>
                            )}
                            {!locked && (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() =>
                                        signerForm.setData(
                                            'signers',
                                            signerForm.data.signers.filter(
                                                (_, j) => j !== i,
                                            ),
                                        )
                                    }
                                >
                                    Remove
                                </Button>
                            )}
                        </div>
                    ))}
                    {!locked && (
                        <span className="flex gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    signerForm.setData('signers', [
                                        ...signerForm.data.signers,
                                        {
                                            role: '',
                                            name: '',
                                            email: '',
                                            phone: null,
                                            met_in_person: null,
                                            sign_order:
                                                signerForm.data.signers.length +
                                                1,
                                        },
                                    ])
                                }
                            >
                                Add signer
                            </Button>
                            <Button
                                size="sm"
                                onClick={() =>
                                    signerForm.post(
                                        `/forms/packets/${packet.ulid}/signers`,
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Save signers
                            </Button>
                        </span>
                    )}
                    {Object.values(signerForm.errors)[0] && (
                        <p role="alert" className="text-destructive">
                            {Object.values(signerForm.errors)[0]}
                        </p>
                    )}
                    {broker_review.needed && packet.status === 'draft' && (
                        <BrokerPanel
                            packet={packet.ulid}
                            review={broker_review}
                        />
                    )}
                    <SendPanel
                        packet={packet}
                        signers={signers}
                        events={events}
                        ready={problems.length === 0}
                    />
                </section>
                <SummaryPanel
                    packet={packet.ulid}
                    status={packet.status}
                    summary={summary}
                />
                <NegotiationPanel
                    packet={packet}
                    forms={forms}
                    negotiation={negotiation}
                    changes={changes}
                    templates={templates}
                />
            </div>
        </>
    );
}

function SendPanel({
    packet,
    signers,
    events,
    ready,
}: {
    packet: Props['packet'];
    signers: Signer[];
    events: Props['events'];
    ready: boolean;
}) {
    const [verify, setVerify] = useState('email');
    const [reason, setReason] = useState('');
    const opts = { preserveScroll: true };

    return (
        <div className="grid gap-2 border-t pt-2">
            {packet.status === 'draft' && (
                <span className="flex flex-wrap items-center gap-2">
                    <select
                        aria-label="How signers prove who they are"
                        className="rounded border bg-background px-2 py-1.5"
                        value={verify}
                        onChange={(e) => setVerify(e.target.value)}
                    >
                        <option value="email">Email link</option>
                        <option value="sms">Email link and text code</option>
                    </select>
                    <Button
                        size="sm"
                        disabled={!ready}
                        onClick={() =>
                            router.post(
                                `/forms/packets/${packet.ulid}/send`,
                                { verify },
                                opts,
                            )
                        }
                    >
                        Send for signature
                    </Button>
                </span>
            )}
            {packet.status !== 'draft' && (
                <ul className="grid gap-1">
                    {signers.map((s) => (
                        <li
                            key={s.ulid ?? s.email}
                            className="flex flex-wrap items-center gap-2"
                        >
                            {s.sign_order}. {s.name}{' '}
                            <Badge
                                variant={
                                    s.status === 'signed'
                                        ? 'secondary'
                                        : 'outline'
                                }
                                className="capitalize"
                            >
                                {s.status}
                            </Badge>
                            {s.id_required && (
                                <Badge
                                    variant={
                                        s.id_status === 'verified'
                                            ? 'secondary'
                                            : s.id_status
                                              ? 'destructive'
                                              : 'outline'
                                    }
                                >
                                    {s.id_status === 'verified'
                                        ? 'ID verified'
                                        : s.id_status === 'name_mismatch'
                                          ? 'ID name does not match'
                                          : s.id_status === 'owner_mismatch'
                                            ? 'Not owner of record'
                                            : s.id_status === 'failed'
                                              ? 'ID check failed'
                                              : 'ID check needed'}
                                </Badge>
                            )}
                            {s.decline_reason && (
                                <span className="text-destructive">
                                    “{s.decline_reason}”
                                </span>
                            )}
                            {packet.status === 'sent' &&
                                s.status !== 'signed' &&
                                s.ulid && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            router.post(
                                                `/forms/packets/${packet.ulid}/in-person/${s.ulid}`,
                                            )
                                        }
                                    >
                                        Sign in person now
                                    </Button>
                                )}
                        </li>
                    ))}
                </ul>
            )}
            {packet.status === 'completed' && (
                <a
                    className="underline"
                    href={`/forms/packets/${packet.ulid}/signed.pdf`}
                >
                    Download the signed, sealed copy
                </a>
            )}
            {(packet.status === 'sent' || packet.status === 'declined') && (
                <span className="flex flex-wrap gap-2">
                    <Input
                        aria-label="Reason to void"
                        placeholder="Reason to void"
                        className="w-56"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={reason.length < 3}
                        onClick={() =>
                            router.post(
                                `/forms/packets/${packet.ulid}/void`,
                                { reason },
                                opts,
                            )
                        }
                    >
                        Void
                    </Button>
                </span>
            )}
            {events.length > 0 && (
                <details>
                    <summary className="cursor-pointer text-muted-foreground">
                        Activity ({events.length})
                    </summary>
                    <ul className="mt-1 grid gap-0.5 text-xs text-muted-foreground">
                        {events.map((e, i) => (
                            <li key={i}>
                                {e.at} · {e.action}
                                {e.detail ? ` · ${e.detail}` : ''}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </div>
    );
}

/** Seller-impersonation signals and the owner of record; a manager can accept a mismatch with a reason. */
function RiskPanel({
    packet,
    risk,
    signers,
}: {
    packet: string;
    risk: Props['risk'];
    signers: Signer[];
}) {
    const [reason, setReason] = useState('');
    const mismatch = signers.some((s) => s.id_status === 'owner_mismatch');
    if (risk.flags.length === 0 && !risk.owner && !mismatch) return null;

    return (
        <section
            className={`grid gap-1 rounded-lg border p-4 text-sm ${risk.flags.length ? 'border-red-300 bg-red-50 text-red-900' : ''}`}
            role="status"
        >
            <p className="font-medium">
                {risk.flags.length
                    ? `Fraud check: ${risk.flags.length} warning sign(s)`
                    : 'Fraud check: no warning signs'}
            </p>
            {risk.flags.map((f) => (
                <p key={f}>• {f}</p>
            ))}
            {risk.owner && (
                <p className="text-xs">
                    Owner of record ({risk.owner.source}):{' '}
                    {risk.owner.owners.join(', ')}
                </p>
            )}
            {risk.flags.length > 0 && risk.policy !== 'off' && (
                <p className="text-xs">
                    Sellers will verify their identity (government ID and a live
                    selfie) before signing.
                </p>
            )}
            {risk.override_reason && (
                <p className="text-xs">
                    Accepted by the brokerage: {risk.override_reason}
                </p>
            )}
            {mismatch && risk.can_override && (
                <span className="flex flex-wrap gap-2 pt-1">
                    <Input
                        aria-label="Why this seller can sign"
                        placeholder="Why this seller can sign (trust, estate…)"
                        className="w-80 bg-background"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={reason.length < 10}
                        onClick={() =>
                            router.post(
                                `/forms/packets/${packet}/owner-override`,
                                { reason },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Accept and let them sign
                    </Button>
                </span>
            )}
        </section>
    );
}

/** CA3 (Dec 2026): a contract from the assistant goes to the broker before the client. */
function BrokerPanel({
    packet,
    review,
}: {
    packet: string;
    review: Props['broker_review'];
}) {
    const [note, setNote] = useState('');
    const opts = { preserveScroll: true };
    const decide = (approve: boolean) =>
        router.post(
            `/forms/packets/${packet}/broker/decide`,
            { approve, note },
            opts,
        );
    // QA 21 Dec (Lakshmi B117): the broker reads words meant for the broker.
    const text: Record<string, string> = review.can_decide
        ? {
              waiting:
                  'The agent sent this contract for you to check. Approve it, or send it back with a note.',
              approved: 'You approved this contract. The agent can send it.',
              returned: 'You sent this back to the agent with a note.',
              changed:
                  'The contract changed after you approved it. The agent sends it to you again.',
          }
        : {
              waiting: 'Waiting for your broker to check it.',
              approved: 'Your broker approved this contract. You can send it.',
              returned: 'Your broker asked for a change.',
              changed:
                  'The contract changed after your broker approved it. Send it to your broker again.',
          };

    return (
        <div className="grid gap-2 rounded-lg border-2 border-primary/30 p-3">
            <p className="font-medium">
                {review.status
                    ? text[review.status]
                    : 'Your broker approves contracts before they go to the client.'}
            </p>
            {review.note && (
                <p className="rounded bg-muted p-2 whitespace-pre-line">
                    {review.note}
                </p>
            )}
            {review.status !== 'waiting' && review.status !== 'approved' && (
                <div>
                    <Button
                        onClick={() =>
                            router.post(
                                `/forms/packets/${packet}/broker`,
                                {},
                                opts,
                            )
                        }
                    >
                        Send to my broker
                    </Button>
                </div>
            )}
            {review.status === 'waiting' && review.can_decide && (
                <div className="grid gap-2">
                    <textarea
                        aria-label="Note to the agent"
                        className="rounded border bg-background p-2"
                        rows={2}
                        placeholder="Note to the agent (needed to send it back)"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={() => decide(true)}>Approve</Button>
                        <Button
                            variant="outline"
                            disabled={note.trim() === ''}
                            onClick={() => decide(false)}
                        >
                            Send back with this note
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
