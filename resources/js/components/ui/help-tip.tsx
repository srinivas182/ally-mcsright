import { CircleHelp } from 'lucide-react';

import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';

/**
 * Owner feedback (Dec 2026): "if people don't understand a setting, they won't use it". A small "?" next to a label
 * that explains, in plain words, what the setting does and where it shows. Opens on tap or click (works on phones),
 * not only on hover.
 */
export function HelpTip({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <Popover>
            <PopoverTrigger
                type="button"
                className="inline-flex size-6 shrink-0 items-center justify-center rounded-full text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                aria-label={`What is "${label}"?`}
            >
                <CircleHelp className="size-4" aria-hidden="true" />
            </PopoverTrigger>
            <PopoverContent className="max-w-xs text-sm leading-relaxed">
                {children}
            </PopoverContent>
        </Popover>
    );
}
