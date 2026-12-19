import { Contact, Copy, Facebook, MessageSquare, QrCode } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';

export type PageScoreData = {
    url: string;
    card?: string;
    share: string;
    qr: boolean;
    views: number;
    views_before: number;
    enquiries: number;
};

/**
 * Dec 2026: how the agent's page did this week (people who looked, people who got in touch), and one tap to share it:
 * text, Facebook, copy for an Instagram bio, or the QR code for a sign or a card. Also their digital business card,
 * to show or text after meeting someone.
 */
export function PageScore({ data }: { data: PageScoreData }) {
    const [copied, setCopied] = useState(false);
    const change = data.views - data.views_before;
    const text = encodeURIComponent(
        `Here's my page, with homes for sale and how to reach me: ${data.share}`,
    );

    return (
        <section
            aria-labelledby="page-score"
            className="grid gap-3 rounded-xl border p-4"
        >
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="page-score" className="text-lg font-semibold">
                    Your page this week
                </h2>
                <a
                    href={data.url}
                    target="_blank"
                    rel="noreferrer"
                    className="text-sm underline"
                >
                    Open my page
                </a>
            </div>
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div className="rounded-lg bg-muted/50 p-3">
                    <dt className="text-sm text-muted-foreground">
                        People who looked
                    </dt>
                    <dd className="text-3xl font-semibold">{data.views}</dd>
                    {data.views_before > 0 && change !== 0 && (
                        <dd className="text-sm text-muted-foreground">
                            {change > 0 ? `${change} more` : `${-change} fewer`}{' '}
                            than last week
                        </dd>
                    )}
                </div>
                <div className="rounded-lg bg-muted/50 p-3">
                    <dt className="text-sm text-muted-foreground">
                        Got in touch
                    </dt>
                    <dd className="text-3xl font-semibold">{data.enquiries}</dd>
                </div>
            </dl>
            {data.views === 0 && (
                <p className="text-sm text-muted-foreground">
                    Share your page so people find it: in a text to past
                    clients, on Facebook, or in your Instagram bio.
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <Button size="lg" variant="outline" asChild>
                    <a
                        href={`sms:?&body=${text}`}
                        onClick={(e) => {
                            // QA 16 Dec (Lakshmi B032): the phone's own share sheet keeps the whole link to the
                            // agent's page; some text apps cut a link inside the message body.
                            if (typeof navigator.share === 'function') {
                                e.preventDefault();
                                void navigator
                                    .share({
                                        text: "Here's my page, with homes for sale and how to reach me:",
                                        url: data.share,
                                    })
                                    .catch(() => undefined);
                            }
                        }}
                    >
                        <MessageSquare aria-hidden="true" /> Text it
                    </a>
                </Button>
                <Button size="lg" variant="outline" asChild>
                    <a
                        href={`https://www.facebook.com/sharer/sharer.php?u=${encodeURIComponent(data.share)}`}
                        target="_blank"
                        rel="noreferrer"
                    >
                        <Facebook aria-hidden="true" /> Facebook
                    </a>
                </Button>
                <Button
                    size="lg"
                    variant="outline"
                    type="button"
                    onClick={() => {
                        // QA 18 Dec (Lakshmi B082): always say what happened.
                        const done = () => {
                            setCopied(true);
                            toast.success(
                                'Copied. Paste it into your Instagram bio.',
                            );
                        };
                        const fallback = () =>
                            window.prompt('Copy this link:', data.share);
                        if (!navigator.clipboard) {
                            fallback();
                            return;
                        }
                        navigator.clipboard
                            .writeText(data.share)
                            .then(done)
                            .catch(fallback);
                    }}
                >
                    <Copy aria-hidden="true" />{' '}
                    {copied ? 'Copied' : 'Copy for Instagram bio'}
                </Button>
                {data.card && (
                    <Button size="lg" variant="outline" asChild>
                        <a href={data.card} target="_blank" rel="noreferrer">
                            <Contact aria-hidden="true" /> My business card
                        </a>
                    </Button>
                )}
                {data.qr && (
                    <Button size="lg" variant="outline" asChild>
                        <a
                            href="/settings/my-website/qr.png"
                            download="my-page-qr.png"
                        >
                            <QrCode aria-hidden="true" /> QR code
                        </a>
                    </Button>
                )}
            </div>
        </section>
    );
}
