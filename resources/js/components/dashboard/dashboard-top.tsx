import { usePage } from '@inertiajs/react';
import { Plus, SlidersHorizontal } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import { type Need, NeedsToday } from '@/components/dashboard/needs-today';
import {
    type NumberChoices,
    type NumberTile,
    YourNumbers,
} from '@/components/dashboard/your-numbers';
import { Button } from '@/components/ui/button';
import { greeting, localHour } from '@/components/welcome-hero';

/**
 * UX2 (owner's design, Dec 2026): the top of an owner's and an agent's home: a greeting with today's date and how
 * much needs them, "Edit dashboard" and "Add a number", what needs them today, and the numbers they chose.
 */
export function DashboardTop({
    firstName,
    note,
    needs,
    numbers,
    numberChoices,
    children,
}: {
    firstName: string;
    /** A line under the greeting in place of the count (an assistant working for an agent). */
    note?: string | null;
    needs: Need[];
    numbers: NumberTile[];
    numberChoices: NumberChoices | null;
    /** Shown between the greeting and "Needs you today" (setup progress). */
    children?: ReactNode;
}) {
    const timeZone = (
        usePage().props as { auth?: { user?: { timezone?: string | null } } }
    ).auth?.user?.timezone;
    const now = new Date();
    const today = now.toLocaleDateString('en-US', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: timeZone ?? undefined,
    });
    const waiting = needs.length;
    const [editing, setEditing] = useState(false);
    const [adding, setAdding] = useState(false);

    return (
        <>
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 className="text-[28px] leading-tight font-semibold">
                        {greeting(localHour(now, timeZone))}, {firstName}
                    </h1>
                    <p className="mt-1 text-[15.5px] text-muted-foreground">
                        {today}.{' '}
                        {note ??
                            (waiting === 0
                                ? 'Nothing is waiting for you.'
                                : `${waiting} ${waiting === 1 ? 'thing needs' : 'things need'} you today.`)}
                    </p>
                </div>
                {numberChoices && (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant={editing ? 'default' : 'outline'}
                            onClick={() => setEditing((e) => !e)}
                            aria-pressed={editing}
                        >
                            <SlidersHorizontal
                                className="size-4"
                                aria-hidden="true"
                            />
                            {editing ? 'Done' : 'Edit dashboard'}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setAdding(true)}
                        >
                            <Plus className="size-4" aria-hidden="true" />
                            Add a number
                        </Button>
                    </div>
                )}
            </div>
            {children}
            <NeedsToday needs={needs} />
            {numberChoices && (
                <YourNumbers
                    numbers={numbers}
                    choices={numberChoices}
                    editing={editing}
                    adding={adding}
                    onAddingChange={setAdding}
                />
            )}
        </>
    );
}
