import { router, usePage } from '@inertiajs/react';
import { Trophy } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

const usd = (cents: number) =>
    '$' + Math.round(Math.max(0, cents) / 100).toLocaleString('en-US');

/**
 * Owner's request (Dec 2026): once, when the agents' share from their seats first reaches half, all, then twice the
 * brokerage's RightAlly fee. Owners only; closing it is remembered on the server, so it never shows again.
 */
export function MilestonePopup() {
    const m = usePage().props.milestone;
    const [open, setOpen] = useState(false);
    useEffect(() => setOpen(m !== null && m !== undefined), [m]);
    if (!m) {
        return null;
    }
    const net = m.share_cents - m.fee_cents;
    const close = (then?: string) => {
        setOpen(false);
        router.post(
            `/settings/partner/milestones/${m.id}/seen`,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => (then ? router.visit(then) : undefined),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={(o) => (o ? setOpen(true) : close())}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <span
                        aria-hidden="true"
                        className="mb-2 flex size-11 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300"
                    >
                        <Trophy className="size-5" />
                    </span>
                    <DialogTitle className="text-xl">{m.headline}</DialogTitle>
                    <DialogDescription className="text-base">
                        {m.milestone === 50
                            ? 'Your share from your agents’ seats is now more than half your monthly package, and it comes off your bill.'
                            : m.milestone === 100
                              ? 'Your share from your agents’ seats is now more than your monthly package. From here, RightAlly pays you.'
                              : 'Your share from your agents’ seats is now twice your monthly package.'}
                    </DialogDescription>
                </DialogHeader>
                <dl className="grid grid-cols-2 gap-2">
                    <div className="rounded-md bg-muted p-3">
                        <dt className="text-sm text-muted-foreground">
                            Your share last month
                        </dt>
                        <dd className="text-xl font-semibold tabular-nums">
                            {usd(m.share_cents)}
                        </dd>
                    </div>
                    <div className="rounded-md bg-muted p-3">
                        <dt className="text-sm text-muted-foreground">
                            Your package
                        </dt>
                        <dd className="text-xl font-semibold tabular-nums">
                            {usd(m.fee_cents)}
                        </dd>
                    </div>
                </dl>
                <p className="text-base">
                    {m.agents} paying agent{m.agents === 1 ? '' : 's'}.{' '}
                    {net >= 0 ? (
                        <>
                            Net to you:{' '}
                            <strong className="text-emerald-700 dark:text-emerald-400">
                                +{usd(net)} a month
                            </strong>
                        </>
                    ) : (
                        <>Left to pay: {usd(-net)} a month</>
                    )}
                </p>
                <DialogFooter className="flex-wrap gap-2 sm:gap-2">
                    <Button variant="outline" onClick={() => close('/users')}>
                        Invite more agents
                    </Button>
                    <Button onClick={() => close('/settings/partner')}>
                        See my earnings
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
