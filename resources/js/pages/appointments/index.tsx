import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatUsPhone } from '@/components/ui/number-inputs';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { cn } from '@/lib/utils';

type Appointment = {
    ulid: string;
    kind: string;
    label: string;
    at: string;
    day: string;
    time: string;
    contact: string | null;
    name: string;
    phone: string | null;
    email: string | null;
    agent: string | null;
    location: string | null;
    notes: string | null;
    title: string;
    requested: boolean;
    done: boolean;
    cancelled: boolean;
    canChange: boolean;
};
type Person = { ulid: string; name: string };
type Props = {
    view: 'upcoming' | 'requests' | 'past' | 'cancelled';
    filters: { agent: number | null; kind: string | null };
    appointments: Appointment[];
    counts: { requests: number };
    kinds: { key: string; label: string }[];
    agents: { id: number; name: string }[];
    me: number;
    timezone: string;
    bookingOn: boolean;
    mine: {
        ulid: string;
        kind: string;
        contact: string;
        status: string;
        agreement_status: string;
        updated_at: string;
    }[];
    contact: Person | null;
    recent: Person[];
};

const keep = { preserveScroll: true, preserveState: true };
const select = 'h-10 rounded-md border bg-background px-2 text-sm';
const views = [
    ['upcoming', 'Coming up'],
    ['requests', 'Needs a time'],
    ['past', 'Past'],
    ['cancelled', 'Called off'],
] as const;

/**
 * AP2: Appointments. Every call, showing, listing appointment and meeting by day; the times clients asked for that
 * the agent still has to confirm; booking a new one; and the guided listing or buyer meeting (AP1).
 */
export default function Appointments(props: Props) {
    const { view, filters, appointments, counts } = props;
    const [booking, setBooking] = useState(props.contact !== null);
    const go = (next: Record<string, string | number | null>) =>
        router.get(
            '/appointments',
            Object.fromEntries(
                Object.entries({
                    view,
                    agent: filters.agent,
                    kind: filters.kind,
                    ...next,
                }).filter(
                    ([k, v]) =>
                        v !== null &&
                        v !== '' &&
                        !(k === 'view' && v === 'upcoming'),
                ),
            ),
            { preserveScroll: true },
        );
    const byDay = useMemo(() => {
        const out: { day: string; items: Appointment[] }[] = [];
        for (const a of appointments) {
            const last = out[out.length - 1];
            if (last && last.day === a.day) {
                last.items.push(a);
            } else {
                out.push({ day: a.day, items: [a] });
            }
        }

        return out;
    }, [appointments]);

    return (
        <>
            <Head title="Appointments" />
            <div className="mx-auto grid w-full max-w-4xl gap-5 p-4 md:p-6">
                <PageHeader
                    title="Appointments"
                    description="Calls, showings and meetings with your clients. Book one, confirm the times clients asked for, and see your day."
                    actions={
                        <Button onClick={() => setBooking(!booking)}>
                            {booking ? 'Close' : 'Book an appointment'}
                        </Button>
                    }
                />

                {!props.bookingOn && (
                    <p className="rounded-lg border bg-muted/40 px-4 py-3 text-sm">
                        Clients can book times with you from your website once
                        you set your hours in{' '}
                        <Link
                            href="/settings/availability"
                            className="underline"
                        >
                            Settings › My availability
                        </Link>
                        . Until then, the website assistant takes their
                        preferred time and it shows here under "Needs a time".
                    </p>
                )}

                {booking && (
                    <BookForm {...props} onDone={() => setBooking(false)} />
                )}

                <div className="flex flex-wrap items-center gap-2">
                    <div
                        role="group"
                        aria-label="Show"
                        className="inline-flex flex-wrap rounded-md border p-0.5"
                    >
                        {views.map(([key, label]) => (
                            <Button
                                key={key}
                                size="sm"
                                variant={view === key ? 'secondary' : 'ghost'}
                                aria-pressed={view === key}
                                onClick={() => go({ view: key })}
                            >
                                {label}
                                {key === 'requests' && counts.requests > 0 && (
                                    <Badge
                                        variant="destructive"
                                        className="ml-1"
                                    >
                                        {counts.requests}
                                    </Badge>
                                )}
                            </Button>
                        ))}
                    </div>
                    {props.agents.length > 0 && (
                        <select
                            aria-label="Agent"
                            className={select}
                            value={filters.agent ?? ''}
                            onChange={(e) => go({ agent: e.target.value })}
                        >
                            <option value="">Everyone</option>
                            {props.agents.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.name}
                                </option>
                            ))}
                        </select>
                    )}
                    <select
                        aria-label="Kind"
                        className={select}
                        value={filters.kind ?? ''}
                        onChange={(e) => go({ kind: e.target.value })}
                    >
                        <option value="">Every kind</option>
                        {props.kinds.map((k) => (
                            <option key={k.key} value={k.key}>
                                {k.label}
                            </option>
                        ))}
                    </select>
                </div>

                {view === 'requests' && appointments.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        These clients asked for a time. Confirm it, or choose
                        another and let them know.
                    </p>
                )}

                {appointments.length === 0 ? (
                    <EmptyState
                        title={
                            view === 'requests'
                                ? 'No times waiting for you'
                                : view === 'upcoming'
                                  ? 'Nothing booked yet'
                                  : 'Nothing here'
                        }
                        description={
                            view === 'upcoming'
                                ? 'Book an appointment, or share your booking link so clients can choose a time.'
                                : undefined
                        }
                    />
                ) : (
                    byDay.map((g) => (
                        <section key={g.day} className="grid gap-2">
                            <h2 className="text-sm font-semibold">{g.day}</h2>
                            {g.items.map((a) => (
                                <Row
                                    key={a.ulid}
                                    a={a}
                                    showAgent={props.agents.length > 0}
                                />
                            ))}
                        </section>
                    ))
                )}

                <Guided {...props} />
            </div>
        </>
    );
}

function BookForm({
    kinds,
    agents,
    me,
    timezone,
    contact,
    recent,
    onDone,
}: Props & { onDone: () => void }) {
    const tomorrow = new Date(Date.now() + 86_400_000)
        .toISOString()
        .slice(0, 10);
    const form = useForm({
        contact: contact?.ulid ?? '',
        kind: 'call',
        date: tomorrow,
        time: '10:00',
        minutes: '',
        agent: agents.length > 0 ? String(me) : '',
        location: '',
        notes: '',
        tell: true,
    });
    const [q, setQ] = useState('');
    const [found, setFound] = useState<Person[]>([]);
    const picked = contact;
    useEffect(() => {
        if (q.trim().length < 2) {
            setFound([]);

            return;
        }
        const t = setTimeout(() => {
            fetch(`/contacts/lookup?q=${encodeURIComponent(q.trim())}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            })
                .then((r) => r.json())
                .then((d: { contacts: Person[] }) => setFound(d.contacts))
                .catch(() => setFound([]));
        }, 250);

        return () => clearTimeout(t);
    }, [q]);
    const options = picked
        ? [picked, ...recent.filter((r) => r.ulid !== picked.ulid)]
        : recent;

    return (
        <form
            className="grid gap-3 rounded-lg border bg-card p-4 text-sm md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/appointments/book', {
                    ...keep,
                    onSuccess: () => onDone(),
                });
            }}
        >
            <div className="grid gap-1 md:col-span-2">
                <label htmlFor="book-search">With</label>
                <div className="flex flex-wrap gap-2">
                    <Input
                        id="book-search"
                        className="w-56"
                        placeholder="Search name or email"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                    />
                    <select
                        aria-label="Who the appointment is with"
                        className={cn(select, 'min-w-56 flex-1')}
                        value={form.data.contact}
                        onChange={(e) =>
                            form.setData('contact', e.target.value)
                        }
                    >
                        <option value="">Choose someone…</option>
                        {found.length > 0 && (
                            <optgroup label="Search results">
                                {found.map((f) => (
                                    <option key={`f-${f.ulid}`} value={f.ulid}>
                                        {f.name}
                                    </option>
                                ))}
                            </optgroup>
                        )}
                        <optgroup label="Recent">
                            {options.map((r) => (
                                <option key={r.ulid} value={r.ulid}>
                                    {r.name}
                                </option>
                            ))}
                        </optgroup>
                    </select>
                </div>
                {found.length > 0 && (
                    <span className="text-muted-foreground">
                        Pick from the list: {found.length} found.
                    </span>
                )}
            </div>
            <label className="grid gap-1">
                What kind
                <select
                    className={select}
                    value={form.data.kind}
                    onChange={(e) => form.setData('kind', e.target.value)}
                >
                    {kinds.map((k) => (
                        <option key={k.key} value={k.key}>
                            {k.label}
                        </option>
                    ))}
                </select>
            </label>
            {agents.length > 0 && (
                <label className="grid gap-1">
                    Agent
                    <select
                        className={select}
                        value={form.data.agent}
                        onChange={(e) => form.setData('agent', e.target.value)}
                    >
                        {agents.map((a) => (
                            <option key={a.id} value={a.id}>
                                {a.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <label className="grid gap-1">
                Day
                <Input
                    type="date"
                    value={form.data.date}
                    onChange={(e) => form.setData('date', e.target.value)}
                />
            </label>
            <label className="grid gap-1">
                Time ({timezone.replace('_', ' ')})
                <Input
                    type="time"
                    value={form.data.time}
                    onChange={(e) => form.setData('time', e.target.value)}
                />
            </label>
            <label className="grid gap-1">
                How long (minutes, optional)
                <Input
                    inputMode="numeric"
                    placeholder="30 for a call, 60 otherwise"
                    value={form.data.minutes}
                    onChange={(e) =>
                        form.setData(
                            'minutes',
                            e.target.value.replace(/[^0-9]/g, ''),
                        )
                    }
                />
            </label>
            <label className="grid gap-1">
                Where (optional)
                <Input
                    maxLength={200}
                    placeholder="Address, office, or video link"
                    value={form.data.location}
                    onChange={(e) => form.setData('location', e.target.value)}
                />
            </label>
            <label className="grid gap-1 md:col-span-2">
                Notes (optional)
                <Input
                    maxLength={2000}
                    value={form.data.notes}
                    onChange={(e) => form.setData('notes', e.target.value)}
                />
            </label>
            <label className="flex items-center gap-2 md:col-span-2">
                <input
                    type="checkbox"
                    checked={form.data.tell}
                    onChange={(e) => form.setData('tell', e.target.checked)}
                />
                Send them a confirmation (text and email, only if they agreed to
                hear from you)
            </label>
            {Object.values(form.errors)[0] && (
                <p role="alert" className="text-destructive md:col-span-2">
                    {Object.values(form.errors)[0]}
                </p>
            )}
            <div className="md:col-span-2">
                <Button
                    type="submit"
                    disabled={form.processing || form.data.contact === ''}
                >
                    Book it
                </Button>
            </div>
        </form>
    );
}

function Row({ a, showAgent }: { a: Appointment; showAgent: boolean }) {
    const [changing, setChanging] = useState(false);
    const [date, setDate] = useState(a.at.slice(0, 10));
    const [time, setTime] = useState(a.at.slice(11, 16));
    const [tell, setTell] = useState(true);
    const open = a.canChange && !a.done && !a.cancelled;
    const setTimeTo = (d: string, t: string) =>
        router.post(
            `/appointments/booked/${a.ulid}/time`,
            { date: d, time: t, tell },
            keep,
        );

    return (
        <article
            className={cn(
                'grid gap-2 rounded-lg border bg-card p-3 text-sm',
                a.requested && 'border-amber-400',
            )}
        >
            <div className="flex flex-wrap items-center gap-2">
                <span className="w-20 font-semibold">{a.time}</span>
                <Badge variant="outline">{a.label}</Badge>
                {a.requested && (
                    <Badge variant="secondary">Client asked: confirm</Badge>
                )}
                {a.done && <Badge>Done</Badge>}
                {a.cancelled && <Badge variant="destructive">Called off</Badge>}
                {a.contact ? (
                    <Link
                        href={`/contacts/${a.contact}`}
                        className="font-medium underline"
                    >
                        {a.name}
                    </Link>
                ) : (
                    <span className="font-medium">{a.name}</span>
                )}
                {a.phone && (
                    <a
                        href={`tel:${a.phone}`}
                        className="text-muted-foreground underline"
                    >
                        {formatUsPhone(a.phone)}
                    </a>
                )}
                {showAgent && a.agent && (
                    <span className="ml-auto text-muted-foreground">
                        with {a.agent}
                    </span>
                )}
            </div>
            {(a.location || a.notes) && (
                <p className="text-muted-foreground">
                    {a.location && <>Where: {a.location}. </>}
                    {a.notes}
                </p>
            )}
            {open && (
                <div className="flex flex-wrap items-center gap-2">
                    {a.requested ? (
                        <Button size="sm" onClick={() => setTimeTo(date, time)}>
                            Confirm {a.day.toLowerCase()} at {a.time}
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `/appointments/booked/${a.ulid}/done`,
                                    {},
                                    keep,
                                )
                            }
                        >
                            Mark done
                        </Button>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setChanging(!changing)}
                    >
                        {a.requested ? 'Choose another time' : 'Change time'}
                    </Button>
                    {(a.kind === 'listing' || a.kind === 'buyer') &&
                        a.contact && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.post('/appointments', {
                                        kind:
                                            a.kind === 'listing'
                                                ? 'listing'
                                                : 'buyer',
                                        contact: a.contact,
                                    })
                                }
                            >
                                Start the guided meeting
                            </Button>
                        )}
                    <Button
                        size="sm"
                        variant="ghost"
                        className="text-destructive"
                        onClick={() =>
                            router.post(
                                `/appointments/booked/${a.ulid}/cancel`,
                                { tell },
                                keep,
                            )
                        }
                    >
                        Call off
                    </Button>
                    <label className="flex items-center gap-1 text-muted-foreground">
                        <input
                            type="checkbox"
                            checked={tell}
                            onChange={(e) => setTell(e.target.checked)}
                        />
                        Let them know
                    </label>
                </div>
            )}
            {open && changing && (
                <form
                    className="flex flex-wrap items-end gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setTimeTo(date, time);
                    }}
                >
                    <label className="grid gap-1">
                        Day
                        <Input
                            type="date"
                            value={date}
                            onChange={(e) => setDate(e.target.value)}
                        />
                    </label>
                    <label className="grid gap-1">
                        Time
                        <Input
                            type="time"
                            value={time}
                            onChange={(e) => setTime(e.target.value)}
                        />
                    </label>
                    <Button type="submit" size="sm">
                        Save the new time
                    </Button>
                </form>
            )}
        </article>
    );
}

/** AP1: the guided listing appointment or buyer consultation, step by step beside the client. */
function Guided({ mine, contact, recent }: Props) {
    const form = useForm({
        kind: 'listing',
        contact: contact?.ulid ?? recent[0]?.ulid ?? '',
    });

    return (
        <section className="mt-4 grid gap-3 border-t pt-5">
            <div>
                <h2 className="text-base font-semibold">
                    Guided listing or buyer meeting
                </h2>
                <p className="text-sm text-muted-foreground">
                    Step by step on a laptop or tablet beside your client. It
                    ends with the listing created or the buyer agreement
                    recorded, and a summary emailed to them.{' '}
                    <Link href="/appointments/coaching" className="underline">
                        My coaching from recorded appointments
                    </Link>
                </p>
            </div>
            <form
                className="grid gap-3 rounded-lg border p-4 text-sm sm:grid-cols-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/appointments');
                }}
            >
                <label className="grid gap-1">
                    What kind
                    <select
                        className={select}
                        value={form.data.kind}
                        onChange={(e) => form.setData('kind', e.target.value)}
                    >
                        <option value="listing">
                            Listing appointment (seller)
                        </option>
                        <option value="buyer">Buyer consultation</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    With
                    <select
                        className={select}
                        value={form.data.contact}
                        onChange={(e) =>
                            form.setData('contact', e.target.value)
                        }
                    >
                        {recent.map((r) => (
                            <option key={r.ulid} value={r.ulid}>
                                {r.name}
                            </option>
                        ))}
                    </select>
                </label>
                <div className="flex items-end">
                    <Button
                        variant="outline"
                        disabled={form.processing || form.data.contact === ''}
                    >
                        Start
                    </Button>
                </div>
            </form>
            {mine.length > 0 && (
                <ul className="grid gap-2">
                    {mine.map((m) => (
                        <li key={m.ulid}>
                            <Link
                                href={`/appointments/${m.ulid}`}
                                className="flex flex-wrap items-center gap-2 rounded-lg border p-3 text-sm hover:bg-muted/50"
                            >
                                <span className="font-medium">{m.contact}</span>
                                <span className="text-muted-foreground">
                                    {m.kind === 'listing'
                                        ? 'Listing appointment'
                                        : 'Buyer consultation'}
                                </span>
                                <span className="ml-auto flex gap-2">
                                    {m.kind === 'buyer' && (
                                        <Badge
                                            variant={
                                                m.agreement_status === 'signed'
                                                    ? 'default'
                                                    : 'destructive'
                                            }
                                        >
                                            {m.agreement_status === 'signed'
                                                ? 'Agreement signed'
                                                : 'Agreement not signed'}
                                        </Badge>
                                    )}
                                    <Badge variant="outline">
                                        {m.status === 'done'
                                            ? 'Done'
                                            : 'In progress'}
                                    </Badge>
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
