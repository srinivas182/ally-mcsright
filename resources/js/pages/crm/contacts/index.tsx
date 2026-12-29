import { Head, Link, router, useForm } from '@inertiajs/react';
import { PlusIcon, SparklesIcon } from 'lucide-react';
import { useMemo, useState } from 'react';

import { useShortcuts } from '@/hooks/use-shortcuts';

import { VoiceButton } from '@/components/crm/voice-button';
import { postJson } from '@/lib/http';
import { Badge } from '@/components/ui/badge';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { FilterBar } from '@/components/ui/filter-bar';
import { FormField } from '@/components/ui/form-field';
import { Input } from '@/components/ui/input';
import { PhoneInput, formatUsPhone } from '@/components/ui/number-inputs';
import { PageHeader } from '@/components/ui/page-header';
import { Pagination } from '@/components/ui/pagination';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { words } from '@/lib/words';

type Row = {
    ulid: string;
    name: string;
    email: string | null;
    phone: string | null;
    origin: 'personal' | 'company';
    source: string;
    lifecycle: string;
    owner: string | null;
    /** Dec 2026: waiting for a reply (a new lead or a message), and where their deal stands. */
    waiting?: boolean;
    deal?: string | null;
};

type ListItem = {
    key: string;
    name: string;
    count: number;
    ready_made: boolean;
    shared: boolean;
    mine: boolean;
};

type Props = {
    contacts: {
        data: Row[];
        current_page: number;
        last_page: number;
        total: number;
    };
    filters: {
        search: string;
        origin: string;
        lifecycle: string;
        list: string;
        tag: string;
    };
    lists: ListItem[];
    stageCounts?: Record<string, number>;
    plans?: { ulid: string; name: string }[];
    tags: string[];
    lifecycles: string[];
    sources: string[];
    isManager: boolean;
};

const ALL = 'all';
const label = (v: string) => words(v);

function QuickAdd({
    open,
    onOpenChange,
    sources,
}: {
    open: boolean;
    onOpenChange: (v: boolean) => void;
    sources: string[];
}) {
    const [phoneDisplay, setPhoneDisplay] = useState('');
    const form = useForm({
        first_name: '',
        last_name: '',
        email: '',
        phone: '',
        source: 'manual',
    });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    {/* QA 28 Dec (Story 8 #12): room for the close button. */}
                    <div className="flex items-center justify-between gap-2 pr-8">
                        <DialogTitle>Add a contact</DialogTitle>
                        <VoiceButton
                            label="Say it"
                            onText={async (text) => {
                                try {
                                    const { contact } = await postJson<{
                                        contact: {
                                            first_name: string;
                                            last_name: string;
                                            email: string;
                                            phone: string;
                                            source: string;
                                        };
                                    }>('/contacts/quick-add/parse', { text });
                                    form.setData({
                                        ...form.data,
                                        first_name: contact.first_name,
                                        last_name: contact.last_name,
                                        email: contact.email,
                                        phone: contact.phone,
                                        source: contact.source,
                                    });
                                    setPhoneDisplay(
                                        formatUsPhone(contact.phone),
                                    );
                                } catch {
                                    // keep the form as typed
                                }
                            }}
                        />
                    </div>
                    <DialogDescription>
                        A name plus an email or phone is enough. You can add the
                        rest later.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="quick-add"
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/contacts', {
                            onSuccess: () => {
                                form.reset();
                                setPhoneDisplay('');
                                onOpenChange(false);
                            },
                        });
                    }}
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label="First name"
                            error={form.errors.first_name}
                        >
                            {(c) => (
                                <Input
                                    {...c}
                                    value={form.data.first_name}
                                    onChange={(e) =>
                                        form.setData(
                                            'first_name',
                                            e.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label="Last name"
                            error={form.errors.last_name}
                        >
                            {(c) => (
                                <Input
                                    {...c}
                                    value={form.data.last_name}
                                    onChange={(e) =>
                                        form.setData(
                                            'last_name',
                                            e.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>
                    </div>
                    <FormField label="Email" error={form.errors.email}>
                        {(c) => (
                            <Input
                                {...c}
                                type="email"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField label="Mobile phone" error={form.errors.phone}>
                        {(c) => (
                            <PhoneInput
                                {...c}
                                value={phoneDisplay}
                                onChange={(display) => {
                                    setPhoneDisplay(display);
                                    form.setData('phone', display);
                                }}
                            />
                        )}
                    </FormField>
                    <FormField label="Source" error={form.errors.source}>
                        {(c) => (
                            <Select
                                value={form.data.source}
                                onValueChange={(v) => form.setData('source', v)}
                            >
                                <SelectTrigger {...c}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {sources.map((s) => (
                                        <SelectItem
                                            key={s}
                                            value={s}
                                            className="capitalize"
                                        >
                                            {label(s)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                    </FormField>
                    {errors.duplicate && (
                        <p role="alert" className="text-sm">
                            <Link
                                href={`/contacts/${errors.duplicate}`}
                                className="text-primary underline"
                            >
                                Open the existing contact
                            </Link>
                        </p>
                    )}
                </form>
                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="quick-add"
                        disabled={form.processing}
                    >
                        Add contact
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function SaveList({
    filters,
    isManager,
}: {
    filters: Props['filters'];
    isManager: boolean;
}) {
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '', shared: false });
    const saved = {
        ...(filters.lifecycle ? { lifecycle: [filters.lifecycle] } : {}),
        ...(filters.origin ? { origin: filters.origin } : {}),
        ...(filters.tag ? { tags: [filters.tag] } : {}),
    };

    return (
        <>
            <Button variant="outline" size="sm" onClick={() => setOpen(true)}>
                Save as list
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Save as a smart list</DialogTitle>
                        <DialogDescription>
                            It stays up to date as contacts change.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        id="save-list"
                        className="grid gap-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.transform((d) => ({ ...d, filters: saved }));
                            form.post('/smart-lists', {
                                onSuccess: () => setOpen(false),
                            });
                        }}
                    >
                        <FormField label="List name" error={form.errors.name}>
                            {(c) => (
                                <Input
                                    {...c}
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        {isManager && (
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="size-4 rounded border"
                                    checked={form.data.shared}
                                    onChange={(e) =>
                                        form.setData('shared', e.target.checked)
                                    }
                                />
                                Share with the whole brokerage
                            </label>
                        )}
                    </form>
                    <DialogFooter>
                        <Button
                            type="submit"
                            form="save-list"
                            disabled={form.processing}
                        >
                            Save list
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

export default function ContactsIndex({
    contacts,
    filters,
    lists,
    stageCounts = {},
    plans = [],
    tags,
    lifecycles,
    sources,
    isManager,
}: Props) {
    // Simple mode's "Add a person" opens the quick add straight away (/contacts?add=1).
    const [adding, setAdding] = useState(
        () =>
            typeof window !== 'undefined' &&
            new URLSearchParams(window.location.search).has('add'),
    );
    const [search, setSearch] = useState(filters.search);
    // Dec 2026: J / K move through the list, Enter opens, / searches (not while typing).
    const [focus, setFocus] = useState(-1);
    const keys = useMemo(() => {
        const move = (by: number) =>
            setFocus((i) => {
                const n = Math.max(
                    0,
                    Math.min(contacts.data.length - 1, i + by),
                );
                document
                    .querySelector<HTMLElement>(`[data-row="${n}"]`)
                    ?.focus();

                return n;
            });

        return {
            j: () => move(1),
            k: () => move(-1),
            '/': () =>
                document
                    .querySelector<HTMLInputElement>(
                        'input[aria-label="Search contacts"]',
                    )
                    ?.focus(),
        };
    }, [contacts.data.length]);
    useShortcuts(keys);

    const apply = (next: Partial<Props['filters']>) => {
        const query = { ...filters, search, ...next };
        router.get(
            '/contacts',
            Object.fromEntries(
                Object.entries(query).filter(([, v]) => v !== '' && v !== ALL),
            ),
            {
                preserveState: true,
                replace: true,
            },
        );
    };
    const active =
        filters.search !== '' ||
        filters.origin !== '' ||
        filters.lifecycle !== '';

    return (
        <>
            <Head title="Contacts" />
            <div className="flex flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Contacts"
                    description={`${contacts.total} ${isManager ? 'contacts you can see' : 'of your contacts'}`}
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <Link
                                    href={`/contacts/work${filters.list ? `?list=${filters.list}` : ''}`}
                                >
                                    Work this list
                                </Link>
                            </Button>
                            {/* Dec 2026: the everyday buttons stay; the rest are one tap away under More. */}
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button variant="outline">More</Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem asChild>
                                        <Link href="/contacts/ask">
                                            <SparklesIcon aria-hidden="true" />{' '}
                                            Ask your database
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link href="/contacts/pond">
                                            Lead pond
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link href="/contacts/texting-consent">
                                            Texting consent
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link href="/follow-up-plans">
                                            Follow-up plans
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link href="/opportunities">
                                            Pipeline
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <a
                                            href="/my-people/download"
                                            title="Everyone you added yourself, with notes and tags. They are yours to keep."
                                        >
                                            Download my people
                                        </a>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                            {/* QA 28 Dec (N010): add many at once from a spreadsheet. */}
                            <Button variant="outline" asChild>
                                <Link href="/apps/csv_import">
                                    Import contacts
                                </Link>
                            </Button>
                            <Button onClick={() => setAdding(true)}>
                                <PlusIcon aria-hidden="true" /> Add contact
                            </Button>
                        </>
                    }
                />

                <StageTabs counts={stageCounts} current={filters.lifecycle} />
                <ListTiles lists={lists} current={filters.list} />
                {filters.list !== '' && (
                    <ListActions
                        list={lists.find((l) => l.key === filters.list) ?? null}
                        plans={plans}
                    />
                )}

                <FilterBar
                    active={active}
                    onClear={() => router.get('/contacts')}
                >
                    <form
                        className="contents"
                        onSubmit={(e) => {
                            e.preventDefault();
                            apply({});
                        }}
                    >
                        <Input
                            aria-label="Search contacts"
                            placeholder="Name, email or phone"
                            className="max-w-xs"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </form>
                    <Select
                        value={filters.origin || ALL}
                        onValueChange={(origin) => apply({ origin })}
                    >
                        <SelectTrigger
                            aria-label="Filter by origin"
                            className="w-auto min-w-40"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                Personal and company
                            </SelectItem>
                            <SelectItem value="personal">
                                Personal sphere
                            </SelectItem>
                            <SelectItem value="company">Company</SelectItem>
                        </SelectContent>
                    </Select>
                    <Select
                        value={filters.lifecycle || ALL}
                        onValueChange={(lifecycle) => apply({ lifecycle })}
                    >
                        <SelectTrigger
                            aria-label="Filter by stage"
                            className="w-40"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                All (not archived)
                            </SelectItem>
                            {lifecycles.map((l) => (
                                <SelectItem
                                    key={l}
                                    value={l}
                                    className="capitalize"
                                >
                                    {label(l)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {tags.length > 0 && (
                        <Select
                            value={filters.tag || ALL}
                            onValueChange={(tag) => apply({ tag })}
                        >
                            <SelectTrigger
                                aria-label="Filter by tag"
                                className="w-40"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>Any tag</SelectItem>
                                {tags.map((t) => (
                                    <SelectItem key={t} value={t}>
                                        {t}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    )}
                    {(filters.lifecycle || filters.origin || filters.tag) &&
                        filters.list === '' && (
                            <SaveList filters={filters} isManager={isManager} />
                        )}
                </FilterBar>

                {contacts.data.length === 0 ? (
                    <EmptyState
                        title={active ? 'No contacts match' : 'No contacts yet'}
                        description={
                            active
                                ? 'Try another search.'
                                : 'Use Add contact at the top for one person, or bring a list from a spreadsheet.'
                        }
                        action={
                            !active && (
                                <Button variant="outline" asChild>
                                    <Link href="/apps/csv_import">
                                        Import a spreadsheet (CSV)
                                    </Link>
                                </Button>
                            )
                        }
                    />
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {contacts.data.map((c, i) => (
                            <li key={c.ulid}>
                                <Link
                                    data-row={i}
                                    aria-current={
                                        focus === i ? 'true' : undefined
                                    }
                                    href={`/contacts/${c.ulid}`}
                                    className="flex flex-wrap items-center justify-between gap-2 p-4 hover:bg-muted/40 focus-visible:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <span className="grid gap-0.5">
                                        <span className="font-medium">
                                            {c.name}
                                        </span>
                                        <span className="text-sm text-muted-foreground">
                                            {[
                                                c.email,
                                                c.phone
                                                    ? formatUsPhone(c.phone)
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ') ||
                                                'No contact details'}
                                            {isManager && c.owner
                                                ? ` · ${c.owner}`
                                                : ''}
                                        </span>
                                    </span>
                                    <span className="flex flex-wrap gap-2">
                                        {c.waiting && (
                                            <Badge className="bg-amber-400 text-amber-950 hover:bg-amber-400">
                                                Waiting for you
                                            </Badge>
                                        )}
                                        {c.deal && (
                                            <Badge variant="secondary">
                                                Deal: {c.deal}
                                            </Badge>
                                        )}
                                        <Badge
                                            variant="outline"
                                            className="capitalize"
                                        >
                                            {label(c.lifecycle)}
                                        </Badge>
                                        {c.origin === 'personal' && (
                                            <Badge variant="secondary">
                                                Personal
                                            </Badge>
                                        )}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}

                <Pagination
                    page={contacts.current_page}
                    lastPage={contacts.last_page}
                    total={contacts.total}
                    onPageChange={(page) =>
                        router.get(
                            '/contacts',
                            { ...filters, page },
                            { preserveState: true },
                        )
                    }
                />
            </div>
            <QuickAdd
                open={adding}
                onOpenChange={setAdding}
                sources={sources}
            />
        </>
    );
}

ContactsIndex.layout = {
    breadcrumbs: [{ title: 'Contacts', href: '/contacts' }],
};

/** Dec 2026: the lists worked every day, as big tiles with how many people are on each. */
const EVERYDAY = [
    'new-leads',
    'no-contact-7',
    'overdue-tasks',
    'keep-in-touch',
    'birthdays-week',
    'referral-ask',
];

function ListTiles({ lists, current }: { lists: ListItem[]; current: string }) {
    const everyday = EVERYDAY.map((k) => lists.find((l) => l.key === k)).filter(
        (l): l is ListItem => l !== undefined,
    );
    const own = lists.filter((l) => !l.ready_made);
    const rest = lists.filter((l) => l.ready_made && !EVERYDAY.includes(l.key));
    const tile = (key: string, name: string, count: number | null) => {
        const on = current === key;

        return (
            <li key={key || 'all'}>
                <button
                    type="button"
                    aria-pressed={on}
                    onClick={() =>
                        router.get('/contacts', key === '' ? {} : { list: key })
                    }
                    className={`flex h-full w-full flex-col items-start gap-1 rounded-xl border p-3 text-left hover:border-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none ${on ? 'border-primary bg-primary/5' : ''}`}
                >
                    {count !== null && (
                        <span
                            className={`text-2xl font-semibold ${count > 0 ? '' : 'text-muted-foreground'}`}
                        >
                            {count}
                        </span>
                    )}
                    <span className="text-sm">{name}</span>
                </button>
            </li>
        );
    };

    return (
        <section aria-label="Lists" className="grid gap-2">
            <ul className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
                {tile('', 'Everyone', null)}
                {everyday.map((l) => tile(l.key, l.name, l.count))}
                {own.map((l) => tile(l.key, l.name, l.count))}
            </ul>
            {rest.length > 0 && (
                <details open={rest.some((l) => l.key === current)}>
                    <summary className="cursor-pointer text-sm underline">
                        More lists ({rest.length})
                    </summary>
                    <ul className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
                        {rest.map((l) => tile(l.key, l.name, l.count))}
                    </ul>
                </details>
            )}
        </section>
    );
}

/** Dec 2026: one list of people, by stage, with how many are in each (Leads and Pipeline stay one tap away). */
const STAGES: [string, string][] = [
    ['', 'Everyone'],
    ['lead', 'Leads'],
    ['active', 'Active clients'],
    ['under_contract', 'Under contract'],
    ['past_client', 'Past clients'],
    ['sphere', 'Sphere'],
];

function StageTabs({
    counts,
    current,
}: {
    counts: Record<string, number>;
    current: string;
}) {
    const total = Object.values(counts).reduce((a, b) => a + b, 0);

    return (
        <nav
            aria-label="Stage"
            className="flex flex-wrap items-center gap-2 border-b pb-2"
        >
            {STAGES.map(([key, name]) => (
                <Button
                    key={key || 'all'}
                    size="lg"
                    variant={current === key ? 'default' : 'ghost'}
                    aria-current={current === key ? 'page' : undefined}
                    onClick={() =>
                        router.get('/contacts', key ? { lifecycle: key } : {})
                    }
                >
                    {name}
                    <span className="ml-1 text-sm opacity-70">
                        {key ? (counts[key] ?? 0) : total}
                    </span>
                </Button>
            ))}
            <span className="ml-auto flex gap-2">
                <Button variant="outline" asChild>
                    <Link href="/leads">New leads inbox</Link>
                </Button>
                <Button variant="outline" asChild>
                    <Link href="/opportunities">Board view</Link>
                </Button>
            </span>
        </nav>
    );
}

/** Dec 2026: work the chosen list in one tap: call them one by one, or put them all on a follow-up plan. */
function ListActions({
    list,
    plans,
}: {
    list: ListItem | null;
    plans: { ulid: string; name: string }[];
}) {
    const [plan, setPlan] = useState(plans[0]?.ulid ?? '');
    if (list === null || list.count === 0) {
        return null;
    }

    return (
        <section
            aria-label={`Work "${list.name}"`}
            className="flex flex-wrap items-center gap-2 rounded-lg border bg-muted/30 p-3"
        >
            <span className="font-medium">
                {list.count} {list.count === 1 ? 'person' : 'people'}:
            </span>
            <Button size="lg" asChild>
                <Link href={`/outreach/calls?list=${list.key}`}>
                    Call them one by one
                </Link>
            </Button>
            {plans.length > 0 && (
                <span className="flex flex-wrap items-center gap-2">
                    <select
                        aria-label="Follow-up plan"
                        className="min-h-11 rounded-md border bg-background px-2"
                        value={plan}
                        onChange={(e) => setPlan(e.target.value)}
                    >
                        {plans.map((p) => (
                            <option key={p.ulid} value={p.ulid}>
                                {p.name}
                            </option>
                        ))}
                    </select>
                    <Button
                        size="lg"
                        variant="outline"
                        disabled={plan === ''}
                        onClick={() =>
                            router.post(
                                `/smart-lists/${list.key}/enroll`,
                                { plan },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Put {list.count > 500 ? 'the first 500' : 'them all'} on
                        this plan
                    </Button>
                </span>
            )}
            <span className="text-sm text-muted-foreground">
                A plan only texts or emails people who agreed to it, in allowed
                hours.
            </span>
        </section>
    );
}
