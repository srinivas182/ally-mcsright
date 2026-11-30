import { router, usePage } from '@inertiajs/react';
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

const KEY = 'ra-licence-alert';
const WORDS: Record<string, string> = {
    expired: 'expired',
    inactive: 'inactive',
    suspended: 'suspended',
    not_found: 'not found',
};

/** Today's date, so "Remind me tomorrow" lasts until the next day. */
function today(): string {
    return new Date().toISOString().slice(0, 10);
}

/**
 * LV3: when one of the brokerage's licences is expired, inactive, suspended or not found in the state's records, the
 * owner sees this once a day: which licence, what the website shows meanwhile, and a button to update it.
 */
export function LicenceAlert() {
    const alert = usePage().props.licenceAlert;
    const [open, setOpen] = useState(false);
    useEffect(() => {
        if (!alert) {
            return;
        }
        let seen: string | null = null;
        try {
            seen = window.localStorage.getItem(KEY);
        } catch {
            seen = null;
        }
        setOpen(seen !== today());
    }, [alert]);
    if (!alert) {
        return null;
    }
    const later = () => {
        try {
            window.localStorage.setItem(KEY, today());
        } catch {
            // private window: it simply asks again next time
        }
        setOpen(false);
    };
    const one = alert.licences.length === 1;

    return (
        <Dialog open={open} onOpenChange={(o) => (o ? setOpen(true) : later())}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle className="text-xl">
                        {one
                            ? 'Your licence needs attention'
                            : 'Your licences need attention'}
                    </DialogTitle>
                    <DialogDescription className="text-base text-foreground">
                        The state&apos;s records show:
                    </DialogDescription>
                </DialogHeader>
                <ul className="grid gap-1 text-base">
                    {alert.licences.map((l) => (
                        <li key={`${l.state}-${l.number}`}>
                            <strong>
                                {l.state} licence {l.number}
                            </strong>
                            : {WORDS[l.status] ?? l.status}
                        </li>
                    ))}
                </ul>
                <p className="text-base">
                    {alert.mode === 'closed'
                        ? 'Your website shows a "coming soon" page until you have an active licence, because a brokerage may not advertise without one.'
                        : alert.mode === 'landing'
                          ? 'Your website shows as a landing page without listings until a licence is active.'
                          : 'Listings from MLS boards in that state may stop until it is active again.'}{' '}
                    Renew it with the state, then update it here. We check the
                    state&apos;s records every day.
                </p>
                {!alert.landing_design && (
                    <p className="text-base">
                        {alert.mode === 'closed'
                            ? 'You can choose a landing page design now (a page about your brokerage, without listings). It goes live once a licence is active or being checked.'
                            : 'Meanwhile you can switch your website to a landing page design: a page about your brokerage, without listings.'}{' '}
                        Switch back to a listing design once your licence is
                        confirmed.
                    </p>
                )}
                <DialogFooter className="flex-wrap gap-2 sm:gap-2">
                    <Button variant="outline" onClick={later}>
                        Remind me tomorrow
                    </Button>
                    {!alert.landing_design && (
                        <Button
                            variant="outline"
                            onClick={() => {
                                later();
                                router.visit('/settings/website#design');
                            }}
                        >
                            Choose a landing page
                        </Button>
                    )}
                    <Button
                        onClick={() => {
                            later();
                            router.visit('/settings/licences');
                        }}
                    >
                        Update my licence
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
