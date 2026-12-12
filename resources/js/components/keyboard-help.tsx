import { useState } from 'react';

import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useShortcuts } from '@/hooks/use-shortcuts';

const KEYS: [string, string][] = [
    ['Ctrl K', 'Search anything'],
    ['/', 'Search this list'],
    ['J / K', 'Next / previous person in a list'],
    ['Enter', 'Open the person'],
    ['C', 'Call (on a contact)'],
    ['T', 'Text (on a contact)'],
    ['E', 'Email (on a contact)'],
    ['N', 'Write a note or a voice update'],
    ['?', 'Show these keys'],
];

/** Dec 2026: "?" shows the keyboard shortcuts. */
export function KeyboardHelp() {
    const [open, setOpen] = useState(false);
    useShortcuts({ '?': () => setOpen(true) });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent>
                <DialogTitle>Keyboard shortcuts</DialogTitle>
                <DialogDescription>
                    For working fast at a desk. They don't work while you're
                    typing in a box.
                </DialogDescription>
                <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-base">
                    {KEYS.map(([k, what]) => (
                        <div key={k} className="contents">
                            <dt>
                                <kbd className="rounded border px-2 py-0.5 text-sm">
                                    {k}
                                </kbd>
                            </dt>
                            <dd>{what}</dd>
                        </div>
                    ))}
                </dl>
            </DialogContent>
        </Dialog>
    );
}
