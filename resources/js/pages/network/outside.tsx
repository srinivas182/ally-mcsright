import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { HelpTip } from '@/components/ui/help-tip';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Referral = {
    ulid: string;
    client: string;
    side: string;
    area: string;
    needs: string | null;
    to_name: string;
    to_brokerage: string;
    to_email: string | null;
    to_phone: string | null;
    fee: string;
    status: string;
    status_label: string;
    note: string | null;
    agent: string;
    fee_received: boolean;
    sent_on: string;
};

type Props = {
    referrals: { mine: Referral[]; team: Referral[] };
    isBroker: boolean;
    fee: string;
    contact: { ulid: string; name: string } | null;
    statuses: Record<string, string>;
};

/** Owner's request (Dec 2026): refer a client to any agent, approved by the broker first. */
export default function OutsideReferrals({
    referrals,
    isBroker,
    fee,
    contact,
}: Props) {
    const [open, setOpen] = useState(contact !== null);
    const waiting = referrals.team.filter((r) => r.status === 'waiting');

    return (
        <>
            <Head title="Send a referral" />
            <div className="flex max-w-4xl flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Send a referral"
                    description="Moving clients to another city? Refer them to a trusted agent there and earn a referral fee. Your broker approves it first, because the fee is paid brokerage to brokerage."
                    actions={
                        <Button variant="outline" asChild>
                            <Link href="/network">
                                Find an agent on RightAlly
                            </Link>
                        </Button>
                    }
                />

                {isBroker && waiting.length > 0 && (
                    <section className="grid gap-3 rounded-lg border border-amber-500 p-4">
                        <h2 className="text-lg font-semibold">
                            Waiting for your approval ({waiting.length})
                        </h2>
                        <ul className="grid gap-3">
                            {waiting.map((r) => (
                                <Item key={r.ulid} r={r} broker />
                            ))}
                        </ul>
                    </section>
                )}

                {!open ? (
                    <div>
                        <Button size="lg" onClick={() => setOpen(true)}>
                            Send a referral
                        </Button>
                    </div>
                ) : (
                    <SendForm
                        fee={fee}
                        contact={contact}
                        onCancel={() => setOpen(false)}
                    />
                )}

                <section className="grid gap-3">
                    <h2 className="text-lg font-semibold">My referrals</h2>
                    {referrals.mine.length === 0 && (
                        <p className="text-base text-muted-foreground">
                            You haven't sent any referrals yet.
                        </p>
                    )}
                    <ul className="grid gap-3">
                        {referrals.mine.map((r) => (
                            <Item key={r.ulid} r={r} broker={isBroker} own />
                        ))}
                    </ul>
                </section>

                {isBroker &&
                    referrals.team.some((r) => r.status !== 'waiting') && (
                        <section className="grid gap-3">
                            <h2 className="text-lg font-semibold">
                                Your agents' referrals
                            </h2>
                            <ul className="grid gap-3">
                                {referrals.team
                                    .filter((r) => r.status !== 'waiting')
                                    .map((r) => (
                                        <Item key={r.ulid} r={r} broker />
                                    ))}
                            </ul>
                        </section>
                    )}
            </div>
        </>
    );
}

function SendForm({
    fee,
    contact,
    onCancel,
}: {
    fee: string;
    contact: { ulid: string; name: string } | null;
    onCancel: () => void;
}) {
    const form = useForm({
        contact: contact?.ulid ?? '',
        client_name: contact?.name ?? '',
        side: 'buyer',
        area: '',
        needs: '',
        to_name: '',
        to_brokerage: '',
        to_state: '',
        to_licence: '',
        to_email: '',
        to_phone: '',
        fee_percent: fee,
        client_agreed: false,
    });
    const field = (
        key: keyof typeof form.data,
        label: string,
        props: React.ComponentProps<typeof Input> = {},
    ) => (
        <label className="grid gap-1">
            {label}
            <Input
                value={String(form.data[key])}
                onChange={(e) => form.setData(key, e.target.value)}
                {...props}
            />
            <InputError message={form.errors[key]} />
        </label>
    );

    return (
        <form
            className="grid gap-4 rounded-lg border p-4 text-base"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/network/outside', { onSuccess: onCancel });
            }}
        >
            <fieldset className="grid gap-3 sm:grid-cols-2">
                <legend className="mb-2 text-lg font-semibold">
                    Your client
                </legend>
                {field('client_name', 'Name', { required: true })}
                <label className="grid gap-1">
                    They are
                    <select
                        className="min-h-11 rounded-md border bg-transparent px-2"
                        value={form.data.side}
                        onChange={(e) => form.setData('side', e.target.value)}
                    >
                        <option value="buyer">Buying</option>
                        <option value="seller">Selling</option>
                    </select>
                </label>
                {field('area', 'Where (city or ZIP)', {
                    required: true,
                    placeholder: 'Denver, CO',
                })}
                {field('needs', 'What they need (optional)', {
                    placeholder: '3 bedrooms, around $450,000, by June',
                })}
            </fieldset>
            <fieldset className="grid gap-3 sm:grid-cols-2">
                <legend className="mb-2 text-lg font-semibold">
                    The agent you're referring them to
                </legend>
                {field('to_name', 'Agent name', { required: true })}
                {field('to_brokerage', 'Their brokerage', { required: true })}
                {field('to_email', 'Email', { type: 'email' })}
                {field('to_phone', 'Phone', { type: 'tel' })}
                {field('to_state', 'License state (optional)', {
                    maxLength: 2,
                    placeholder: 'CO',
                })}
                {field('to_licence', 'License number (optional)')}
            </fieldset>
            <label className="grid max-w-xs gap-1">
                <span className="flex items-center gap-1">
                    Referral fee (%)
                    <HelpTip label="Referral fee">
                        The share of the other agent's commission their
                        brokerage pays yours when the client closes. 25% is
                        usual.
                    </HelpTip>
                </span>
                <Input
                    type="number"
                    min={1}
                    max={50}
                    step="0.5"
                    value={form.data.fee_percent}
                    onChange={(e) =>
                        form.setData('fee_percent', e.target.value)
                    }
                />
                <InputError message={form.errors.fee_percent} />
            </label>
            <label className="flex items-start gap-2">
                <input
                    type="checkbox"
                    className="mt-1 size-5"
                    checked={form.data.client_agreed}
                    onChange={(e) =>
                        form.setData('client_agreed', e.target.checked)
                    }
                />
                <span>My client agreed to me passing on their details.</span>
            </label>
            <InputError message={form.errors.client_agreed} />
            <div className="flex flex-wrap gap-2">
                <Button type="submit" size="lg" disabled={form.processing}>
                    Send to my broker for approval
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="lg"
                    onClick={onCancel}
                >
                    Cancel
                </Button>
            </div>
        </form>
    );
}

function Item({
    r,
    broker,
    own = false,
}: {
    r: Referral;
    broker: boolean;
    own?: boolean;
}) {
    const [note, setNote] = useState('');
    const post = (path: string, data: Record<string, string | boolean> = {}) =>
        router.post(`/network/outside/${r.ulid}/${path}`, data, {
            preserveScroll: true,
        });
    const approved = !['waiting', 'declined'].includes(r.status);

    return (
        <li className="grid gap-2 rounded-lg border p-4 text-base">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <strong>
                    {r.client} → {r.to_name}, {r.to_brokerage}
                </strong>
                <Badge
                    variant={
                        r.status === 'declined' ? 'destructive' : 'secondary'
                    }
                >
                    {r.status_label}
                    {r.fee_received ? ' · fee paid' : ''}
                </Badge>
            </div>
            <p className="text-muted-foreground">
                {r.side === 'buyer' ? 'Buying' : 'Selling'} in {r.area} ·{' '}
                {r.fee} referral fee · sent {r.sent_on}
                {!own && ` by ${r.agent}`}
            </p>
            {r.needs && <p>{r.needs}</p>}
            {r.note && <p className="text-sm">Broker's note: {r.note}</p>}

            {broker && r.status === 'waiting' && (
                <div className="flex flex-wrap items-end gap-2">
                    <label className="grid flex-1 gap-1 text-sm">
                        Note to the agent (optional)
                        <Input
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                        />
                    </label>
                    <Button
                        size="lg"
                        onClick={() => post('decide', { approve: true, note })}
                    >
                        Approve
                    </Button>
                    <Button
                        size="lg"
                        variant="outline"
                        onClick={() => post('decide', { approve: false, note })}
                    >
                        Decline
                    </Button>
                </div>
            )}

            {approved && (
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" asChild>
                        <a
                            href={`/network/outside/${r.ulid}/agreement`}
                            target="_blank"
                            rel="noreferrer"
                        >
                            Referral agreement
                        </a>
                    </Button>
                    {(own || broker) &&
                        r.status !== 'closed' &&
                        r.status !== 'fell_through' && (
                            <>
                                {r.status !== 'under_contract' && (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            post('update', {
                                                status: 'under_contract',
                                            })
                                        }
                                    >
                                        Under contract
                                    </Button>
                                )}
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        post('update', { status: 'closed' })
                                    }
                                >
                                    Closed
                                </Button>
                                <Button
                                    variant="ghost"
                                    onClick={() =>
                                        post('update', {
                                            status: 'fell_through',
                                        })
                                    }
                                >
                                    Didn't work out
                                </Button>
                            </>
                        )}
                    {broker && r.status === 'closed' && !r.fee_received && (
                        <Button onClick={() => post('fee')}>
                            Fee received
                        </Button>
                    )}
                </div>
            )}
        </li>
    );
}
