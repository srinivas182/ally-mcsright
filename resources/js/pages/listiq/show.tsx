import type { FormDataConvertible } from '@inertiajs/core';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import {
    TourAndVideoPanel,
    type TourAndVideo,
} from '@/components/listiq/tour-and-video';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Textarea } from '@/components/ui/textarea';

type Listing = {
    ulid: string;
    street: string;
    city: string | null;
    state?: string | null;
    zip?: string | null;
    facts: Record<string, string | number | null> | null;
    notes: string | null;
    showing: string | null;
    manual: Record<string, boolean>;
    descriptions: { style: string; text: string }[];
    description: string | null;
    description_es: string | null;
    remarks_limit: number;
    status: string;
    flags: { phrase: string; instead: string }[];
};
type Item = {
    key: string;
    label: string;
    done: boolean;
    auto: boolean;
    hint: string;
};
type Room = {
    key: string;
    label: string;
    tip: string;
    suggested: number;
    count: number;
};
type Marketing = {
    in_mls: boolean;
    page_url: string | null;
    codes: {
        code: string;
        kind: string;
        label: string;
        scans: number;
        leads: number;
        url: string | null;
    }[];
    kinds: Record<string, string>;
    activity: {
        views: number;
        scans: number;
        code_leads: number;
        open_houses: number;
        visitors: number;
    };
    floor_plan: string | null;
    tour: TourAndVideo['tour'];
    matterport: TourAndVideo['matterport'];
    video: TourAndVideo['video'];
    open_houses: {
        ulid: string;
        starts: string;
        ended: boolean;
        visitors: number;
    }[];
};
type Showings = {
    mode: string;
    access: string | null;
    seller_note: string | null;
    summary: {
        shown: number;
        answered: number;
        interest: number | null;
        price: { low: number; right: number; high: number };
        comments: string[];
    };
    list: {
        ulid: string;
        when: string;
        name: string;
        brokerage: string | null;
        status: string;
        feedback: {
            interest: number;
            price: string;
            comments: string | null;
        } | null;
        upcoming: boolean;
    }[];
    portal: boolean;
};
type Photo = {
    ulid: string;
    kind: string;
    room: string;
    room_label: string;
    caption: string | null;
    use: boolean;
    status: string;
    error: string | null;
    url: string | null;
    style: string | null;
};

/** One listing in List-IQ (LI1): checklist, guided shoot, photos (order, captions, enhance, stage), description. */
export default function ListIqShow({
    listing: l,
    checklist,
    rooms,
    tips,
    photos,
    styles,
    can,
    marketing: m,
    showings: sh,
}: {
    listing: Listing;
    checklist: Item[];
    rooms: Room[];
    tips: string[];
    photos: Photo[];
    styles: string[];
    can: { stage: boolean; enhance: boolean };
    marketing: Marketing;
    showings: Showings;
}) {
    const opts = { preserveScroll: true };
    const errors = usePage().props.errors as Record<string, string>;
    const base = `/list-iq/${l.ulid}`;
    // QA 30 Dec (B196): saves on leaving a box run side by side, so moving straight to the next box never cancels
    // the save of the one before.
    const patch = (data: Record<string, FormDataConvertible>) =>
        router.patch(base, data, { ...opts, async: true });
    const [room, setRoom] = useState(
        rooms.find((r) => r.count < r.suggested)?.key ?? 'front',
    );
    const [notes, setNotes] = useState(l.notes ?? '');
    const [showing, setShowing] = useState(l.showing ?? '');
    const [text, setText] = useState(l.description ?? '');
    const [es, setEs] = useState(l.description_es ?? '');
    // FX8: show the saved description and Spanish version as soon as the server returns them (Save, Spanish version).
    useEffect(() => setText(l.description ?? ''), [l.description]);
    useEffect(() => setEs(l.description_es ?? ''), [l.description_es]);
    const [style, setStyle] = useState(styles[0] ?? 'modern');
    const [kind, setKind] = useState('sign');
    const [access, setAccess] = useState(sh.access ?? '');
    const [note, setNote] = useState(sh.seller_note ?? '');
    const [oh, setOh] = useState({ date: '', from: '13:00', to: '16:00' });
    const done = checklist.filter((i) => i.done).length;
    const busy = photos.some(
        (p) => p.status === 'queued' || p.status === 'processing',
    );

    useEffect(() => {
        if (!busy) return;
        const t = setInterval(
            () => router.reload({ only: ['photos', 'checklist'] }),
            8000,
        );
        return () => clearInterval(t);
    }, [busy]);

    return (
        <>
            <Head title={`List-IQ · ${l.street}`} />
            <div className="grid gap-5 p-4 text-base">
                <PageHeader
                    title={l.street}
                    description={
                        l.status === 'ready'
                            ? 'Ready to go live.'
                            : `${done} of ${checklist.length} done.`
                    }
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <Link href="/list-iq">All listings</Link>
                            </Button>
                            <Button asChild>
                                <a href={`${base}/package`}>
                                    Download the MLS package
                                </a>
                            </Button>
                        </div>
                    }
                />

                {/* QA 30 Dec (B184): correct the address, or remove a listing started by mistake. */}
                <details className="rounded-lg border p-4">
                    <summary className="cursor-pointer font-semibold">
                        Change the address or remove this listing
                    </summary>
                    <form
                        className="mt-3 grid gap-2 sm:grid-cols-4"
                        noValidate
                        onSubmit={(e) => {
                            e.preventDefault();
                            const f = new FormData(e.currentTarget);
                            const v = (k: string) => {
                                const x = f.get(k);
                                return typeof x === 'string' ? x : '';
                            };
                            router.patch(
                                base,
                                {
                                    street: v('street'),
                                    city: v('city'),
                                    state: v('state'),
                                    zip: v('zip'),
                                },
                                opts,
                            );
                        }}
                    >
                        <label className="grid gap-1 text-sm sm:col-span-2">
                            Street address
                            <Input name="street" defaultValue={l.street} />
                        </label>
                        <label className="grid gap-1 text-sm">
                            City
                            <Input name="city" defaultValue={l.city ?? ''} />
                        </label>
                        <div className="grid grid-cols-2 gap-2">
                            <label className="grid gap-1 text-sm">
                                State
                                <Input
                                    name="state"
                                    maxLength={2}
                                    defaultValue={l.state ?? ''}
                                />
                            </label>
                            <label className="grid gap-1 text-sm">
                                ZIP
                                <Input
                                    name="zip"
                                    inputMode="numeric"
                                    defaultValue={l.zip ?? ''}
                                />
                            </label>
                        </div>
                        {(errors.street ?? errors.zip ?? errors.state) && (
                            <p className="text-sm text-red-700 sm:col-span-4">
                                {errors.street ?? errors.zip ?? errors.state}
                            </p>
                        )}
                        <div className="flex flex-wrap gap-2 sm:col-span-4">
                            <Button type="submit">Save the address</Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    if (
                                        window.confirm(
                                            `Remove ${l.street} from List-IQ? Its photos and notes go too.`,
                                        )
                                    )
                                        router.delete(base);
                                }}
                            >
                                Remove this listing
                            </Button>
                        </div>
                        {errors.listing && (
                            <p className="text-sm text-red-700 sm:col-span-4">
                                {errors.listing}
                            </p>
                        )}
                    </form>
                </details>

                <section
                    className="grid gap-2 rounded-lg border p-4"
                    aria-labelledby="ready"
                >
                    <h2 id="ready" className="font-semibold">
                        Checklist
                    </h2>
                    <ul className="grid gap-2 sm:grid-cols-2">
                        {checklist.map((i) => (
                            <li key={i.key} className="flex items-start gap-2">
                                {i.auto ? (
                                    <span
                                        aria-hidden
                                        className={`mt-1 inline-block size-4 rounded-full ${i.done ? 'bg-emerald-500' : 'border-2 border-muted-foreground'}`}
                                    />
                                ) : (
                                    <input
                                        type="checkbox"
                                        className="mt-1 size-5"
                                        checked={i.done}
                                        onChange={(e) =>
                                            patch({
                                                manual: {
                                                    [i.key]: e.target.checked,
                                                },
                                            })
                                        }
                                        aria-label={i.label}
                                    />
                                )}
                                <span>
                                    {i.label}
                                    <span className="block text-sm text-muted-foreground">
                                        {i.hint}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>

                <section
                    className="grid gap-3 rounded-lg border p-4"
                    aria-labelledby="shoot"
                >
                    <h2 id="shoot" className="font-semibold">
                        Photo shoot
                    </h2>
                    <ul className="list-disc pl-5 text-sm text-muted-foreground">
                        {tips.map((t) => (
                            <li key={t}>{t}</li>
                        ))}
                    </ul>
                    <div
                        className="flex flex-wrap gap-2"
                        role="radiogroup"
                        aria-label="Room"
                    >
                        {rooms.map((r) => (
                            <Button
                                key={r.key}
                                type="button"
                                size="sm"
                                variant={room === r.key ? 'default' : 'outline'}
                                aria-pressed={room === r.key}
                                onClick={() => setRoom(r.key)}
                            >
                                {r.label}{' '}
                                {r.count > 0
                                    ? `(${r.count})`
                                    : r.suggested > 0
                                      ? ''
                                      : ''}
                            </Button>
                        ))}
                    </div>
                    <p className="text-sm">
                        {rooms.find((r) => r.key === room)?.tip}
                    </p>
                    <label className="grid gap-1 text-sm">
                        Add photos of this room
                        <input
                            type="file"
                            accept="image/*"
                            multiple
                            capture="environment"
                            onChange={(e) => {
                                const files = Array.from(e.target.files ?? []);
                                if (files.length > 0)
                                    router.post(
                                        `${base}/photos`,
                                        { room, photos: files },
                                        { ...opts, forceFormData: true },
                                    );
                            }}
                        />
                    </label>
                    {(errors.photos || errors.room) && (
                        <p className="text-sm text-red-700">
                            {errors.photos ?? errors.room}
                        </p>
                    )}
                </section>

                {photos.length > 0 && (
                    <section className="grid gap-3" aria-labelledby="photos">
                        <div className="flex flex-wrap items-end justify-between gap-2">
                            <h2 id="photos" className="font-semibold">
                                Photos, in order
                            </h2>
                            {can.stage && (
                                <label className="grid gap-1 text-sm">
                                    Staging style
                                    <select
                                        className="h-9 rounded-md border bg-background px-2"
                                        value={style}
                                        onChange={(e) =>
                                            setStyle(e.target.value)
                                        }
                                    >
                                        {styles.map((s) => (
                                            <option key={s} value={s}>
                                                {s}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                        </div>
                        {errors.photo && (
                            <p className="text-sm text-red-700">
                                {errors.photo}
                            </p>
                        )}
                        <ol className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {photos.map((p, i) => (
                                <li
                                    key={p.ulid}
                                    className={`grid gap-2 rounded-lg border p-2 ${p.use ? '' : 'opacity-60'}`}
                                >
                                    {p.url ? (
                                        <img
                                            src={p.url}
                                            alt={p.caption ?? p.room_label}
                                            className="aspect-[3/2] w-full rounded object-cover"
                                            loading="lazy"
                                        />
                                    ) : (
                                        <div className="grid aspect-[3/2] place-items-center rounded bg-muted text-sm">
                                            {p.status === 'failed'
                                                ? (p.error ?? 'Failed')
                                                : 'Working on it…'}
                                        </div>
                                    )}
                                    <div className="flex flex-wrap items-center gap-1 text-xs">
                                        <span>#{i + 1}</span>
                                        {p.kind === 'staged' && (
                                            <Badge>Virtually staged</Badge>
                                        )}
                                        {p.kind === 'enhanced' && (
                                            <Badge variant="outline">
                                                Enhanced
                                            </Badge>
                                        )}
                                        {!p.use && (
                                            <Badge variant="outline">
                                                Not used
                                            </Badge>
                                        )}
                                    </div>
                                    <Input
                                        aria-label="Caption"
                                        defaultValue={p.caption ?? ''}
                                        onBlur={(e) =>
                                            e.target.value !==
                                                (p.caption ?? '') &&
                                            router.patch(
                                                `${base}/photos/${p.ulid}`,
                                                { caption: e.target.value },
                                                opts,
                                            )
                                        }
                                    />
                                    <div className="flex flex-wrap gap-1">
                                        {i > 0 && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                aria-label="Move earlier"
                                                onClick={() => {
                                                    const order = photos.map(
                                                        (x) => x.ulid,
                                                    );
                                                    [order[i - 1], order[i]] = [
                                                        order[i],
                                                        order[i - 1],
                                                    ];
                                                    router.post(
                                                        `${base}/photos/order`,
                                                        { order },
                                                        opts,
                                                    );
                                                }}
                                            >
                                                ↑
                                            </Button>
                                        )}
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                router.patch(
                                                    `${base}/photos/${p.ulid}`,
                                                    { use: !p.use },
                                                    opts,
                                                )
                                            }
                                        >
                                            {p.use ? 'Leave out' : 'Use'}
                                        </Button>
                                        {p.kind === 'original' &&
                                            p.status === 'ready' &&
                                            can.enhance && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        router.post(
                                                            `${base}/photos/${p.ulid}/enhance`,
                                                            {},
                                                            opts,
                                                        )
                                                    }
                                                >
                                                    Enhance
                                                </Button>
                                            )}
                                        {p.kind === 'original' &&
                                            p.status === 'ready' &&
                                            can.stage && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        router.post(
                                                            `${base}/photos/${p.ulid}/stage`,
                                                            { style },
                                                            opts,
                                                        )
                                                    }
                                                >
                                                    Stage
                                                </Button>
                                            )}
                                    </div>
                                </li>
                            ))}
                        </ol>
                    </section>
                )}

                <section
                    className="grid gap-3 rounded-lg border p-4"
                    aria-labelledby="showings-title"
                    id="showings"
                >
                    <h2 id="showings-title" className="font-semibold">
                        Showings
                    </h2>
                    <div
                        className="flex flex-wrap gap-2"
                        role="radiogroup"
                        aria-label="How showings are approved"
                    >
                        {(
                            [
                                ['approve', 'I approve each one'],
                                ['auto', 'Approve automatically (8am–8pm)'],
                            ] as const
                        ).map(([k, label]) => (
                            <Button
                                key={k}
                                size="sm"
                                variant={sh.mode === k ? 'default' : 'outline'}
                                aria-pressed={sh.mode === k}
                                onClick={() => patch({ showing_mode: k })}
                            >
                                {label}
                            </Button>
                        ))}
                    </div>
                    <label className="grid gap-1 text-sm">
                        Access instructions (sent only to approved showings;
                        kept encrypted)
                        <Textarea
                            rows={2}
                            value={access}
                            onChange={(e) => setAccess(e.target.value)}
                            onBlur={() =>
                                access !== (sh.access ?? '') &&
                                patch({
                                    access,
                                    ...(note !== (sh.seller_note ?? '')
                                        ? { seller_note: note }
                                        : {}),
                                })
                            }
                        />
                    </label>
                    {/* QA 28 Dec (BUG-095): a Save button like the other boxes, and a note once it is saved. */}
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={access === (sh.access ?? '')}
                            onClick={() => patch({ access })}
                        >
                            Save access instructions
                        </Button>
                        {access !== '' && access === (sh.access ?? '') && (
                            <span
                                role="status"
                                className="text-muted-foreground"
                            >
                                Saved (kept encrypted)
                            </span>
                        )}
                    </div>
                    <p className="text-sm">
                        {sh.summary.shown} shown · {sh.summary.answered} with
                        feedback
                        {sh.summary.interest !== null &&
                            ` · interest ${sh.summary.interest} of 5 · price: ${sh.summary.price.low} good value, ${sh.summary.price.right} about right, ${sh.summary.price.high} too high`}
                    </p>
                    {sh.list.length > 0 && (
                        <ul className="grid gap-2 text-sm">
                            {sh.list.map((s) => (
                                <li
                                    key={s.ulid}
                                    className="flex flex-wrap items-center gap-2 rounded border p-2"
                                >
                                    <span className="min-w-0 flex-1">
                                        <strong>{s.when}</strong> · {s.name}
                                        {s.brokerage
                                            ? ` (${s.brokerage})`
                                            : ''}{' '}
                                        · {s.status}
                                        {s.feedback &&
                                            ` · interest ${s.feedback.interest}/5, price ${s.feedback.price}${s.feedback.comments ? `: “${s.feedback.comments}”` : ''}`}
                                    </span>
                                    {s.status === 'requested' && s.upcoming && (
                                        <>
                                            <Button
                                                size="sm"
                                                onClick={() =>
                                                    router.post(
                                                        `${base}/showings/${s.ulid}`,
                                                        { approve: true },
                                                        opts,
                                                    )
                                                }
                                            >
                                                Approve
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    router.post(
                                                        `${base}/showings/${s.ulid}`,
                                                        { approve: false },
                                                        opts,
                                                    )
                                                }
                                            >
                                                Decline
                                            </Button>
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <label className="grid gap-1 text-sm">
                        Your note to the seller
                        {sh.portal
                            ? ' (shown in their deal portal)'
                            : ' (shown once the listing deal has a portal)'}
                        <Textarea
                            rows={3}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            onBlur={() =>
                                note !== (sh.seller_note ?? '') &&
                                patch({
                                    seller_note: note,
                                    ...(access !== (sh.access ?? '')
                                        ? { access }
                                        : {}),
                                })
                            }
                        />
                    </label>
                </section>

                <section
                    className="grid gap-3 rounded-lg border p-4"
                    aria-labelledby="marketing"
                >
                    <h2 id="marketing" className="font-semibold">
                        Marketing
                    </h2>
                    <label className="flex items-start gap-2">
                        <input
                            type="checkbox"
                            className="mt-1 size-5"
                            checked={m.in_mls}
                            onChange={(e) =>
                                router.post(
                                    `${base}/mls`,
                                    { on: e.target.checked },
                                    opts,
                                )
                            }
                        />
                        <span>
                            It's in the MLS
                            <span className="block text-sm text-muted-foreground">
                                The listing's page, QR codes and flyer go public
                                only then (the MLS Clear Cooperation rule:
                                public marketing must reach the MLS within one
                                business day).
                            </span>
                        </span>
                    </label>
                    {/* QA 28 Dec (FB-33): a warning before it goes public unfinished (it can still be ticked). */}
                    {!m.in_mls &&
                        (photos.length === 0 || done < checklist.length) && (
                            <p
                                role="note"
                                className="rounded border border-amber-400 bg-amber-50 p-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-200"
                            >
                                Not ready yet:{' '}
                                {photos.length === 0 ? 'no photos, and ' : ''}
                                {done} of {checklist.length} checklist items
                                done. The public page will show what is there
                                now.
                            </p>
                        )}
                    {m.in_mls && m.page_url && (
                        <p className="text-sm">
                            Listing page:{' '}
                            <a
                                className="break-all underline"
                                href={m.page_url}
                                target="_blank"
                                rel="noreferrer"
                            >
                                {m.page_url}
                            </a>
                        </p>
                    )}
                    <ul className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-5">
                        {(
                            [
                                [m.activity.views, 'page views'],
                                [m.activity.scans, 'QR scans'],
                                [m.activity.code_leads, 'leads from codes'],
                                [m.activity.open_houses, 'open houses'],
                                [m.activity.visitors, 'visitors'],
                            ] as const
                        ).map(([n, label]) => (
                            <li key={label} className="rounded border p-2">
                                <strong className="block text-lg">{n}</strong>
                                {label}
                            </li>
                        ))}
                    </ul>
                    <div className="grid gap-2">
                        <h3 className="text-sm font-semibold">QR codes</h3>
                        <div className="flex flex-wrap items-end gap-2">
                            <select
                                className="h-10 rounded-md border bg-background px-3"
                                aria-label="Where the code goes"
                                value={kind}
                                onChange={(e) => setKind(e.target.value)}
                            >
                                {Object.entries(m.kinds).map(([k, label]) => (
                                    <option key={k} value={k}>
                                        {label}
                                    </option>
                                ))}
                            </select>
                            <Button
                                variant="outline"
                                onClick={() =>
                                    router.post(`${base}/codes`, { kind }, opts)
                                }
                            >
                                New code
                            </Button>
                            <Button variant="outline" asChild>
                                <a href={`${base}/flyer`}>Flyer (PDF)</a>
                            </Button>
                        </div>
                        {m.codes.length > 0 && (
                            <ul className="grid gap-1 text-sm">
                                {m.codes.map((c) => (
                                    <li
                                        key={c.code}
                                        className="flex flex-wrap items-center gap-2"
                                    >
                                        <span className="min-w-0 flex-1">
                                            {c.label}: {c.scans} scans,{' '}
                                            {c.leads} leads
                                        </span>
                                        {c.url && (
                                            <a
                                                className="underline"
                                                href={`${base}/codes/${c.code}`}
                                            >
                                                Download QR
                                            </a>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div className="grid gap-2">
                        <h3 className="text-sm font-semibold">Open houses</h3>
                        <form
                            className="flex flex-wrap items-end gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                router.post(`${base}/open-houses`, oh, opts);
                            }}
                        >
                            <label className="grid gap-1 text-sm">
                                Date
                                <Input
                                    type="date"
                                    value={oh.date}
                                    onChange={(e) =>
                                        setOh({ ...oh, date: e.target.value })
                                    }
                                />
                            </label>
                            <label className="grid gap-1 text-sm">
                                From
                                <Input
                                    type="time"
                                    value={oh.from}
                                    onChange={(e) =>
                                        setOh({ ...oh, from: e.target.value })
                                    }
                                />
                            </label>
                            <label className="grid gap-1 text-sm">
                                To
                                <Input
                                    type="time"
                                    value={oh.to}
                                    onChange={(e) =>
                                        setOh({ ...oh, to: e.target.value })
                                    }
                                />
                            </label>
                            <Button variant="outline">Add</Button>
                        </form>
                        {(errors.starts_at || errors.ends_at) && (
                            <p className="text-sm text-red-700">
                                {errors.starts_at ?? errors.ends_at}
                            </p>
                        )}
                        <ul className="grid gap-1 text-sm">
                            {m.open_houses.map((o) => (
                                <li
                                    key={o.ulid}
                                    className="flex flex-wrap items-center gap-2"
                                >
                                    <span className="min-w-0 flex-1">
                                        {o.starts} · {o.visitors} visitors
                                        {o.ended ? ' · ended' : ''}
                                    </span>
                                    {!o.ended && (
                                        <Button size="sm" asChild>
                                            <Link
                                                href={`${base}/open-houses/${o.ulid}`}
                                            >
                                                Open the sign-in kiosk
                                            </Link>
                                        </Button>
                                    )}
                                    {/* QA 30 Dec (B187): cancel one with no visitors. */}
                                    {o.visitors === 0 && !o.ended && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            type="button"
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        `Cancel the open house on ${o.starts}?`,
                                                    )
                                                )
                                                    router.delete(
                                                        `${base}/open-houses/${o.ulid}`,
                                                        opts,
                                                    );
                                            }}
                                        >
                                            Cancel
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                    <label className="grid gap-1 text-sm">
                        Floor plan (PDF or image from your floor-plan app)
                        <input
                            type="file"
                            accept=".pdf,image/*"
                            onChange={(e) => {
                                const f = e.target.files?.[0];
                                if (f)
                                    router.post(
                                        `${base}/floor-plan`,
                                        { floor_plan: f },
                                        { ...opts, forceFormData: true },
                                    );
                            }}
                        />
                    </label>
                    {m.floor_plan && (
                        <a
                            className="text-sm underline"
                            href={m.floor_plan}
                            target="_blank"
                            rel="noreferrer"
                        >
                            See the floor plan
                        </a>
                    )}
                    {errors.floor_plan && (
                        <p className="text-sm text-red-700">
                            {errors.floor_plan}
                        </p>
                    )}
                    <TourAndVideoPanel base={base} m={m} errors={errors} />
                </section>

                <section
                    className="grid gap-3 rounded-lg border p-4"
                    aria-labelledby="desc"
                >
                    <h2 id="desc" className="font-semibold">
                        Description
                    </h2>
                    <label className="grid gap-1 text-sm">
                        What's special about this home (your notes; the AI uses
                        only these and the facts)
                        <Textarea
                            rows={3}
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            onBlur={() =>
                                notes !== (l.notes ?? '') && patch({ notes })
                            }
                        />
                    </label>
                    <Button
                        className="justify-self-start"
                        variant="outline"
                        onClick={() =>
                            router.post(`${base}/describe`, {}, opts)
                        }
                    >
                        {l.descriptions.length > 0
                            ? 'Write three new drafts'
                            : 'Write three drafts for me'}
                    </Button>
                    {errors.notes && (
                        <p className="text-sm text-red-700">{errors.notes}</p>
                    )}
                    {l.descriptions.length > 0 && (
                        <div className="grid gap-2 lg:grid-cols-3">
                            {l.descriptions.map((d) => (
                                <div
                                    key={d.style}
                                    className="grid gap-2 rounded border p-3 text-sm"
                                >
                                    <strong className="capitalize">
                                        {d.style}
                                    </strong>
                                    <p>{d.text}</p>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="justify-self-start"
                                        onClick={() => setText(d.text)}
                                    >
                                        Use this one
                                    </Button>
                                </div>
                            ))}
                        </div>
                    )}
                    <label className="grid gap-1 text-sm">
                        The description ({text.length} of {l.remarks_limit}{' '}
                        characters)
                        <Textarea
                            rows={6}
                            value={text}
                            onChange={(e) => setText(e.target.value)}
                        />
                    </label>
                    {l.flags.length > 0 && (
                        <ul className="rounded border border-amber-300 bg-amber-50 p-3 text-sm dark:border-amber-800 dark:bg-amber-950/30">
                            {l.flags.map((f) => (
                                <li key={f.phrase}>
                                    Fair Housing: “{f.phrase}”. Instead,{' '}
                                    {f.instead}.
                                </li>
                            ))}
                        </ul>
                    )}
                    {errors.description && (
                        <p className="text-sm text-red-700">
                            {errors.description}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button
                            onClick={() => patch({ description: text })}
                            disabled={text.length > l.remarks_limit}
                        >
                            Save description
                        </Button>
                        {l.description && (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    router.post(`${base}/translate`, {}, opts)
                                }
                            >
                                Spanish version
                            </Button>
                        )}
                    </div>
                    {l.description_es !== null && (
                        <label className="grid gap-1 text-sm">
                            Spanish
                            <Textarea
                                rows={5}
                                value={es}
                                onChange={(e) => setEs(e.target.value)}
                                onBlur={() =>
                                    es !== l.description_es &&
                                    patch({ description_es: es })
                                }
                            />
                        </label>
                    )}
                </section>

                <section
                    className="grid gap-2 rounded-lg border p-4"
                    aria-labelledby="showing"
                >
                    <h2 id="showing" className="font-semibold">
                        Showing instructions
                    </h2>
                    <Textarea
                        rows={3}
                        aria-labelledby="showing"
                        placeholder="Lockbox on the front door; 2 hours' notice; dog in the yard."
                        value={showing}
                        onChange={(e) => setShowing(e.target.value)}
                        onBlur={() =>
                            showing !== (l.showing ?? '') && patch({ showing })
                        }
                    />
                </section>
            </div>
        </>
    );
}
