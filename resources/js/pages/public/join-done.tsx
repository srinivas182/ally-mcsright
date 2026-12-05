import { Head } from '@inertiajs/react';
import { CheckCircle2, Clock } from 'lucide-react';

import { Button } from '@/components/ui/button';

/**
 * CM4: after joining. The account opens as soon as the payment is confirmed (usually within a minute).
 * B1 hold: when the state's license records can't be read here, the brokerage confirms the license first and
 * emails the agent the link to finish.
 */
export default function JoinDone({
    brokerage,
    check = false,
    cancelled = false,
}: {
    brokerage: string;
    check?: boolean;
    cancelled?: boolean;
}) {
    return (
        <>
            <Head title={`Welcome to ${brokerage}`}>
                <meta name="robots" content="noindex, nofollow" />
            </Head>
            <main className="grid min-h-screen place-items-center bg-muted/40 px-4">
                <div className="grid max-w-md gap-4 rounded-2xl border bg-card p-8 text-center shadow-sm">
                    {check || cancelled ? (
                        <Clock
                            className="mx-auto size-12 text-amber-600"
                            aria-hidden="true"
                        />
                    ) : (
                        <CheckCircle2
                            className="mx-auto size-12 text-emerald-600"
                            aria-hidden="true"
                        />
                    )}
                    <h1 className="text-2xl font-bold">
                        {check
                            ? 'Almost there'
                            : cancelled
                              ? 'Payment not finished'
                              : `Welcome to ${brokerage}!`}
                    </h1>
                    {check ? (
                        <p className="text-muted-foreground">
                            {brokerage} will confirm your license with the state
                            before you pay or your account opens. You'll get an
                            email as soon as it's confirmed, usually within one
                            business day, with a link to finish joining.
                        </p>
                    ) : cancelled ? (
                        <p className="text-muted-foreground">
                            Nothing was charged. Use the link in your email from{' '}
                            {brokerage} whenever you're ready to finish.
                        </p>
                    ) : (
                        <>
                            <p className="text-muted-foreground">
                                Your license checked out. As soon as your
                                payment is confirmed (usually within a minute),
                                your account opens. Sign in with the email and
                                password you just chose.
                            </p>
                            <Button asChild size="lg">
                                <a href="/login">Sign in</a>
                            </Button>
                        </>
                    )}
                </div>
            </main>
        </>
    );
}
