import { Head, router, useForm } from '@inertiajs/react';

import { AgentWallet, type Wallet } from '@/components/payouts/agent-wallet';
import { W9Form } from '@/components/payouts/w9-form';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { usd } from '@/lib/cents';
import { formatDay } from '@/lib/dates';

type Props = {
    wallet: Wallet;
    balances: {
        commission_cents: number;
        revenue_share_cents: number;
        available_cents: number;
        deduction_cents: number;
        pending_cents: number;
        pending_deals: number;
        contract_cents: number;
        contract_deals: number;
    };
    bank: {
        last4: string;
        type: string;
        holder: string;
        usable_from: string;
        usable: boolean;
    } | null;
    holdHours: number;
    instant: {
        enabled: boolean;
        available_cents: number;
        fee_cents: number;
        net_cents: number;
        blocked: string | null;
        automatic: boolean;
    };
    invoices: {
        ulid: string;
        number: string;
        issued_on: string;
        due_on: string;
        status: string;
        total_cents: number;
        paid_cents: number;
        plan: boolean;
        lines: { description: string; amount_cents: number }[];
    }[];
    payOnline: boolean;
    w9: {
        legal_name: string;
        tin_last4: string;
        tin_type: string;
        match_status: string;
    } | null;
};

/** An agent's money (the Agent Wallet, specs/finance/03): the year so far, what's ready, what's on its way, and where it's paid. */
export default function MyMoney({
    wallet,
    balances,
    bank,
    holdHours,
    instant,
    invoices,
    payOnline,
    w9,
}: Props) {
    const form = useForm({
        holder: '',
        routing: '',
        account: '',
        type: 'checking',
    });

    return (
        <>
            <Head title="My money" />
            <div className="mx-auto flex w-full max-w-2xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="My money"
                    description="Your wallet: every figure comes from the brokerage's books and ties to your monthly statements."
                />
                <AgentWallet wallet={wallet} />
                <section className="grid gap-3 sm:grid-cols-3">
                    <div className="rounded-lg border p-4 text-sm">
                        <p className="text-muted-foreground">Ready to pay</p>
                        <p className="text-2xl font-semibold">
                            {usd(balances.available_cents)}
                        </p>
                    </div>
                    <div className="rounded-lg border p-4 text-sm">
                        <p className="text-muted-foreground">Commission</p>
                        <p className="text-xl font-semibold">
                            {usd(balances.commission_cents)}
                        </p>
                        <p className="text-muted-foreground">
                            Revenue share {usd(balances.revenue_share_cents)}
                        </p>
                    </div>
                    <div className="rounded-lg border p-4 text-sm">
                        <p className="text-muted-foreground">On its way</p>
                        <p className="text-xl font-semibold">
                            {usd(balances.pending_cents)}
                        </p>
                        <p className="text-muted-foreground">
                            {balances.pending_deals} closed deal(s) waiting for
                            title's payment
                        </p>
                        {balances.contract_deals > 0 && (
                            <p className="text-muted-foreground">
                                Plus {usd(balances.contract_cents)} from{' '}
                                {balances.contract_deals} deal(s) under
                                contract, once they close
                            </p>
                        )}
                    </div>
                </section>
                {instant.enabled && (
                    <section className="grid gap-2 rounded-lg border border-primary/40 bg-primary/5 p-4 text-sm">
                        <h2 className="font-semibold">Get paid now</h2>
                        {instant.blocked ? (
                            <p className="text-muted-foreground">
                                {instant.blocked}
                            </p>
                        ) : (
                            <>
                                <p>
                                    Ready: {usd(instant.available_cents)} · fee{' '}
                                    {usd(instant.fee_cents)} ·{' '}
                                    <strong>
                                        you receive {usd(instant.net_cents)}
                                    </strong>
                                </p>
                                <p className="text-muted-foreground">
                                    {instant.automatic
                                        ? 'Sent today by same-day direct deposit.'
                                        : 'Your brokerage sends it in its next same-day bank file.'}
                                </p>
                                <Button
                                    className="justify-self-start"
                                    onClick={() =>
                                        router.post(
                                            '/my-money/get-paid-now',
                                            { net_cents: instant.net_cents },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Get {usd(instant.net_cents)} now
                                </Button>
                            </>
                        )}
                    </section>
                )}
                <section className="grid gap-2 rounded-lg border p-4 text-sm">
                    <h2 className="font-semibold">Where we pay you</h2>
                    {bank ? (
                        <p>
                            {bank.holder} · {bank.type} account ending{' '}
                            <strong>{bank.last4}</strong>
                            {bank.usable
                                ? ''
                                : ` · usable from ${new Date(bank.usable_from).toLocaleString()} (security hold)`}
                        </p>
                    ) : (
                        <p className="text-muted-foreground">
                            No bank account yet.
                        </p>
                    )}
                    <form
                        className="grid gap-2 sm:grid-cols-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/my-money/bank', {
                                preserveScroll: true,
                                onSuccess: () => form.reset(),
                            });
                        }}
                    >
                        <Input
                            aria-label="Account holder"
                            placeholder="Account holder name"
                            value={form.data.holder}
                            onChange={(e) =>
                                form.setData('holder', e.target.value)
                            }
                        />
                        <select
                            aria-label="Account type"
                            className="rounded border bg-background px-2 py-1.5"
                            value={form.data.type}
                            onChange={(e) =>
                                form.setData('type', e.target.value)
                            }
                        >
                            <option value="checking">Checking</option>
                            <option value="savings">Savings</option>
                        </select>
                        <Input
                            aria-label="Routing number"
                            inputMode="numeric"
                            autoComplete="off"
                            placeholder="Routing number (9 digits)"
                            value={form.data.routing}
                            onChange={(e) =>
                                form.setData('routing', e.target.value)
                            }
                        />
                        <Input
                            aria-label="Account number"
                            inputMode="numeric"
                            autoComplete="off"
                            placeholder="Account number"
                            value={form.data.account}
                            onChange={(e) =>
                                form.setData('account', e.target.value)
                            }
                        />
                        {Object.values(form.errors)[0] && (
                            <p
                                role="alert"
                                className="text-destructive sm:col-span-2"
                            >
                                {Object.values(form.errors)[0]}
                            </p>
                        )}
                        <Button
                            type="submit"
                            className="justify-self-start"
                            disabled={form.processing}
                        >
                            {bank ? 'Change bank account' : 'Add bank account'}
                        </Button>
                    </form>
                    <p className="text-xs text-muted-foreground">
                        We'll email you about any change, and for your
                        protection payouts go to a new account only after{' '}
                        {holdHours} hours.
                    </p>
                </section>
                {invoices.length > 0 && (
                    <section className="grid gap-2 rounded-lg border p-4 text-sm">
                        <h2 className="font-semibold">What I owe</h2>
                        <ul className="divide-y">
                            {invoices.map((i) => (
                                <li
                                    key={i.ulid}
                                    className="flex flex-wrap items-center justify-between gap-2 py-2"
                                >
                                    <span>
                                        {i.number} ·{' '}
                                        {i.lines
                                            .map((l) => l.description)
                                            .join(', ')}
                                    </span>
                                    <span className="flex items-center gap-2">
                                        {usd(i.total_cents - i.paid_cents)}{' '}
                                        {i.status === 'open'
                                            ? `due ${formatDay(i.due_on)}`
                                            : 'paid'}
                                        {i.status === 'open' && payOnline && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    router.post(
                                                        `/my-money/invoices/${i.ulid}/pay`,
                                                    )
                                                }
                                            >
                                                Pay online
                                            </Button>
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <p className="text-xs text-muted-foreground">
                            Unpaid invoices may be taken from your next
                            commission. Payments go to your brokerage.
                        </p>
                    </section>
                )}
                <section className="grid gap-2 rounded-lg border p-4 text-sm">
                    <div className="flex items-center justify-between">
                        <h2 className="font-semibold">Tax form (W-9)</h2>
                        <a className="underline" href="/my-money/statement">
                            Monthly statements
                        </a>
                    </div>
                    {w9 ? (
                        <p>
                            On file: {w9.legal_name},{' '}
                            {w9.tin_type.toUpperCase()} ending {w9.tin_last4}.
                            You can replace it below.
                        </p>
                    ) : (
                        <p className="text-muted-foreground">
                            Your brokerage needs a W-9 to send your 1099 in
                            January.
                        </p>
                    )}
                    <details>
                        <summary className="cursor-pointer">
                            {w9 ? 'Replace my W-9' : 'Fill in my W-9'}
                        </summary>
                        <div className="mt-2">
                            <W9Form />
                        </div>
                    </details>
                </section>
            </div>
        </>
    );
}

MyMoney.layout = { breadcrumbs: [{ title: 'My money', href: '/my-money' }] };
