import { usePage } from '@inertiajs/react';
import { BellRing } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { postJson } from '@/lib/http';

function keyBytes(base64: string): Uint8Array<ArrayBuffer> {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4))
        .replace(/-/g, '+')
        .replace(/_/g, '/');
    const raw = atob(padded);
    const out = new Uint8Array(new ArrayBuffer(raw.length));
    for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
}

type State = 'hidden' | 'off' | 'busy' | 'on' | 'blocked';

/**
 * Dec 2026: "Get new leads on this phone". Push alerts are switched on by the person, from each phone or computer, so
 * a new lead or a reply shows up within seconds; tapping it opens the lead. On an iPhone it works once RightAlly is on
 * the home screen (Share → Add to Home Screen).
 */
export function PushAlerts() {
    const { pushKey } = usePage().props;
    const [state, setState] = useState<State>('hidden');

    useEffect(() => {
        if (
            !pushKey ||
            typeof window === 'undefined' ||
            !('serviceWorker' in navigator) ||
            !('PushManager' in window) ||
            !('Notification' in window)
        ) {
            return;
        }
        if (Notification.permission === 'denied') {
            setState('blocked');
            return;
        }
        navigator.serviceWorker.ready
            .then((reg) => reg.pushManager.getSubscription())
            .then((sub) => setState(sub ? 'on' : 'off'))
            .catch(() => setState('off'));
    }, [pushKey]);

    if (state === 'hidden' || state === 'on') {
        return null;
    }

    const turnOn = async () => {
        if (!pushKey) return;
        setState('busy');
        try {
            if ((await Notification.requestPermission()) !== 'granted') {
                setState('blocked');
                return;
            }
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: keyBytes(pushKey),
            });
            const json = sub.toJSON();
            await postJson('/push/subscribe', {
                endpoint: json.endpoint,
                keys: json.keys,
                device: navigator.userAgent.slice(0, 120),
            });
            setState('on');
        } catch {
            setState('off');
        }
    };

    return (
        <section className="flex flex-wrap items-center gap-3 rounded-xl border p-4">
            <BellRing className="size-6 text-primary" aria-hidden="true" />
            <div className="grid flex-1 gap-1">
                <p className="font-semibold">Get new leads on this phone</p>
                <p className="text-sm text-muted-foreground">
                    {state === 'blocked'
                        ? 'Alerts are blocked for RightAlly in this browser. Allow notifications for this site in the browser settings, then come back.'
                        : 'An alert the moment a lead or a reply arrives; tap it to open the lead with Call ready. On an iPhone, first add RightAlly to your home screen.'}
                </p>
            </div>
            {state !== 'blocked' && (
                <Button size="lg" onClick={turnOn} disabled={state === 'busy'}>
                    Turn on alerts
                </Button>
            )}
        </section>
    );
}
