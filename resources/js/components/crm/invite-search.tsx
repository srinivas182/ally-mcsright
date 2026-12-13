import { Copy, Mail } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import { postJson } from '@/lib/http';

/**
 * Dec 2026 (owner's request): "Invite to my home search". One personal link that signs the contact in on your
 * website's home search, so the homes they look at and save show on their timeline. Email it, or copy it to text.
 */
export function InviteSearch({
    contactUlid,
    canEmail,
}: {
    contactUlid: string;
    canEmail: boolean;
}) {
    const [state, setState] = useState<
        | { kind: 'idle' }
        | { kind: 'busy' }
        | { kind: 'sent' }
        | { kind: 'copied' }
        | { kind: 'error'; message: string }
    >({ kind: 'idle' });
    const go = async (send: boolean) => {
        setState({ kind: 'busy' });
        try {
            const res = await postJson<{ link: string }>(
                `/contacts/${contactUlid}/search-invite`,
                { send },
            );
            if (!send) {
                await navigator.clipboard?.writeText(res.link);
            }
            setState({ kind: send ? 'sent' : 'copied' });
        } catch (e) {
            setState({
                kind: 'error',
                message:
                    e instanceof Error
                        ? e.message
                        : 'That didn\'t work. Please try again.',
            });
        }
    };

    return (
        <section className="grid gap-2 rounded-lg border p-4 text-sm">
            <h3 className="font-semibold">Invite to my home search</h3>
            <p className="text-muted-foreground">
                One link signs them in on your website. Every home they look at
                or save then shows here, so you know what they want before you
                call.
            </p>
            <div className="flex flex-wrap gap-2">
                {canEmail && (
                    <Button
                        type="button"
                        disabled={state.kind === 'busy'}
                        onClick={() => void go(true)}
                    >
                        <Mail aria-hidden="true" /> Email the invite
                    </Button>
                )}
                <Button
                    type="button"
                    variant="outline"
                    disabled={state.kind === 'busy'}
                    onClick={() => void go(false)}
                >
                    <Copy aria-hidden="true" /> Copy link to text
                </Button>
            </div>
            <p role="status" className="min-h-5">
                {state.kind === 'sent' &&
                    'Sent. It\'s on their timeline too. The link works for 14 days.'}
                {state.kind === 'copied' &&
                    'Link copied. Paste it into a text from Messages. It works for 14 days and signs in as them, so send it only to them.'}
                {state.kind === 'error' && (
                    <span className="text-destructive">{state.message}</span>
                )}
            </p>
        </section>
    );
}
