import {
    RoleAssignDialog,
    type Grant,
    type RoleOption,
} from '@/components/role-assign-dialog';
import { ViewAsDialog } from '@/components/view-as-dialog';
import { RejectRefund } from '@/components/reject-refund';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { MoreHorizontalIcon } from 'lucide-react';
import { useState } from 'react';

import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { EmptyState } from '@/components/ui/empty-state';
import { FormField } from '@/components/ui/form-field';
import { Input } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

type UserRow = {
    ulid: string;
    name: string;
    email: string;
    kind: string;
    kind_label: string;
    status: 'active' | 'invited' | 'suspended' | 'deactivated';
    last_active_at: string | null;
    is_me: boolean;
};

type InvitationRow = {
    ulid: string;
    email: string;
    name: string;
    kind_label: string;
    expires_at: string;
    expired: boolean;
    comp_plan?: string | null;
    seat?: string | null;
    is_agent?: boolean;
};

type Props = {
    users: {
        data: UserRow[];
        current_page: number;
        last_page: number;
        total: number;
    };
    invitations: InvitationRow[];
    signInHelp?: {
        ulid: string;
        name: string;
        email: string;
        asked_at: string;
    }[];
    filters: { search: string; kind: string; status: string };
    kinds: { value: string; label: string }[];
    agents: { id: number; name: string }[];
    sponsors: { ulid: string; name: string }[];
    plans: { ulid: string; name: string; default: boolean }[];
    /** B4: the agent seats the brokerage's package covers (null when not offered here). */
    seats?: {
        total: number;
        used: number;
        left: number;
        plans: { ulid: string; name: string; price_cents: number }[];
    } | null;
    can: { invite: boolean; manage: boolean; roles?: boolean };
    roles?: RoleOption[];
    grants?: Record<string, Grant[]>;
};

const ALL = 'all';

const statusVariant = {
    active: 'default',
    invited: 'secondary',
    suspended: 'destructive',
    deactivated: 'outline',
} as const;

/** Initials for the round badge: "Maria Chen" → "MC". */
function initials(name: string): string {
    return (
        name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((w) => Array.from(w)[0]?.toUpperCase() ?? '')
            .join('') || '?'
    );
}

/** One colour per kind of person, so owners, staff and agents are told apart at a glance. */
const KIND_COLOUR: Record<string, string> = {
    owner: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950 dark:text-indigo-200',
    staff: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-200',
    agent: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200',
    assistant:
        'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200',
};

function lastActive(value: string | null): string {
    if (!value) {
        return 'Never';
    }
    return new Date(value).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
}

export default function UsersIndex(props: Props) {
    const {
        users,
        invitations,
        filters,
        kinds,
        agents,
        sponsors,
        plans,
        seats = null,
        can,
        roles,
        grants,
    } = props;
    const [inviting, setInviting] = useState(false);
    const [search, setSearch] = useState(filters.search);
    const form = useForm({
        email: '',
        first_name: '',
        last_name: '',
        kind:
            kinds.find((k) => k.value === 'agent')?.value ??
            kinds[0]?.value ??
            '',
        assisted_user_id: '',
        sponsor: '',
        plan: '',
        seat: '',
    });

    function apply(next: Partial<Props['filters']>) {
        const query = { ...filters, search, ...next };
        router.get(
            '/users',
            Object.fromEntries(
                Object.entries(query).filter(([, v]) => v !== '' && v !== ALL),
            ),
            { preserveState: true, replace: true },
        );
    }

    const viewer = usePage().props.auth.user as { kind?: string } | null;
    const isOwner = viewer?.kind === 'owner';
    const [rolesFor, setRolesFor] = useState<{
        ulid: string;
        name: string;
    } | null>(null);
    const [viewAs, setViewAs] = useState<{ ulid: string; name: string } | null>(
        null,
    );
    const act = (path: string) =>
        router.post(path, {}, { preserveScroll: true });
    // Reject and refund: an agent whose license turned out not to be theirs.
    const [rejecting, setRejecting] = useState<{
        ulid: string;
        name: string;
    } | null>(null);
    // Story 12: deactivating signs the person out at once, so it asks first; an agent's open deals and clients stay
    // in their name, so the dialog points to Leaving (offboarding) on the roster, where they are handed over.
    const [deactivating, setDeactivating] = useState<{
        ulid: string;
        name: string;
        kind: string;
    } | null>(null);

    return (
        <>
            <Head title="People" />
            <div className="flex flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold">People</h1>
                        <p className="text-sm text-muted-foreground">
                            {/* QA 28 Dec (#17): 1 person, 2 people. */}
                            {users.total}{' '}
                            {users.total === 1 ? 'person can' : 'people can'}{' '}
                            sign in here
                        </p>
                    </div>
                    {can.invite && (
                        <Button onClick={() => setInviting(true)}>
                            Invite someone
                        </Button>
                    )}
                </header>

                {(props.signInHelp ?? []).length > 0 && (
                    <SignInHelpRequests requests={props.signInHelp ?? []} />
                )}

                {invitations.length > 0 && (
                    <section className="grid gap-2 rounded-lg border p-4">
                        <h2 className="text-sm font-medium">
                            Waiting to accept ({invitations.length})
                        </h2>
                        {seats && seats.total > 0 && (
                            <p
                                className={`text-sm ${seats.left === 0 ? 'font-medium text-destructive' : 'text-muted-foreground'}`}
                            >
                                {seats.used} of {seats.total} covered seats
                                used, invitations included.
                                {seats.left === 0 &&
                                    ' Anyone else you invite pays for their own seat.'}
                            </p>
                        )}
                        {invitations.map((invitation) => (
                            <div
                                key={invitation.ulid}
                                className="flex flex-wrap items-center justify-between gap-2 text-sm"
                            >
                                <span>
                                    {invitation.name || invitation.email}{' '}
                                    <span className="text-muted-foreground">
                                        {invitation.email} ·{' '}
                                        {invitation.kind_label}
                                        {invitation.is_agent && (
                                            <>
                                                {' · '}
                                                {invitation.seat
                                                    ? `Seat paid by you (${seats?.plans.find((p) => p.ulid === invitation.seat)?.name ?? 'covered'})`
                                                    : 'Pays for their own seat'}
                                                {' · '}
                                                {invitation.comp_plan
                                                    ? `Commission plan: ${plans.find((p) => p.ulid === invitation.comp_plan)?.name ?? 'chosen'}`
                                                    : 'Commission plan: your default'}
                                            </>
                                        )}
                                    </span>{' '}
                                    {invitation.expired && (
                                        <Badge variant="secondary">
                                            Expired
                                        </Badge>
                                    )}
                                </span>
                                {can.invite && (
                                    <span className="flex gap-2">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                act(
                                                    `/users/invitations/${invitation.ulid}/resend`,
                                                )
                                            }
                                        >
                                            Resend
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                act(
                                                    `/users/invitations/${invitation.ulid}/revoke`,
                                                )
                                            }
                                        >
                                            Revoke
                                        </Button>
                                    </span>
                                )}
                            </div>
                        ))}
                    </section>
                )}

                <form
                    className="flex flex-wrap gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        apply({});
                    }}
                >
                    <Input
                        aria-label="Search people"
                        placeholder="Search name or email"
                        className="max-w-xs"
                        type="search"
                        value={search}
                        onChange={(e) => {
                            setSearch(e.target.value);
                            // QA 28 Dec (#16): emptying the box shows everyone again.
                            if (
                                e.target.value === '' &&
                                filters.search !== ''
                            ) {
                                apply({ search: '' });
                            }
                        }}
                    />
                    {filters.search !== '' && (
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => {
                                setSearch('');
                                apply({ search: '' });
                            }}
                        >
                            Clear search
                        </Button>
                    )}
                    <Select
                        value={filters.kind || ALL}
                        onValueChange={(kind) => apply({ kind })}
                    >
                        <SelectTrigger
                            aria-label="Filter by role"
                            className="w-40"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Everyone</SelectItem>
                            {kinds.map((k) => (
                                <SelectItem key={k.value} value={k.value}>
                                    {k.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Select
                        value={filters.status || ALL}
                        onValueChange={(status) => apply({ status })}
                    >
                        <SelectTrigger
                            aria-label="Filter by status"
                            className="w-40"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Any status</SelectItem>
                            <SelectItem value="active">Active</SelectItem>
                            <SelectItem value="suspended">Suspended</SelectItem>
                            <SelectItem value="deactivated">
                                Deactivated
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <Button type="submit" variant="secondary">
                        Search
                    </Button>
                </form>

                {users.data.length === 0 ? (
                    <EmptyState
                        title="No one matches"
                        description="Try another search, or invite someone new."
                    />
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {users.data.map((user) => (
                            <li
                                key={user.ulid}
                                className="flex flex-wrap items-center justify-between gap-3 p-4"
                            >
                                <div className="flex items-center gap-3">
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'grid size-10 shrink-0 place-items-center rounded-full text-sm font-semibold',
                                            KIND_COLOUR[user.kind] ??
                                                'bg-muted text-muted-foreground',
                                        )}
                                    >
                                        {initials(user.name)}
                                    </span>
                                    <div className="grid gap-0.5">
                                        <span className="font-medium">
                                            {user.name}
                                            {user.is_me && (
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    (you)
                                                </span>
                                            )}
                                        </span>
                                        <span className="text-sm text-muted-foreground">
                                            {user.email} · {user.kind_label} ·
                                            Last active{' '}
                                            {lastActive(user.last_active_at)}
                                        </span>
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Badge
                                        variant={statusVariant[user.status]}
                                        className="capitalize"
                                    >
                                        {user.status}
                                    </Badge>
                                    {can.manage && !user.is_me && (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={`Actions for ${user.name}`}
                                                >
                                                    <MoreHorizontalIcon />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                {user.status === 'active' && (
                                                    <DropdownMenuItem
                                                        onSelect={() =>
                                                            act(
                                                                `/users/${user.ulid}/suspend`,
                                                            )
                                                        }
                                                    >
                                                        Suspend
                                                    </DropdownMenuItem>
                                                )}
                                                {user.status !== 'active' && (
                                                    <DropdownMenuItem
                                                        onSelect={() =>
                                                            act(
                                                                `/users/${user.ulid}/reactivate`,
                                                            )
                                                        }
                                                    >
                                                        Reactivate
                                                    </DropdownMenuItem>
                                                )}
                                                {isOwner &&
                                                    user.kind !== 'owner' &&
                                                    user.status ===
                                                        'active' && (
                                                        <DropdownMenuItem
                                                            onSelect={() =>
                                                                setViewAs(user)
                                                            }
                                                        >
                                                            Log in as
                                                        </DropdownMenuItem>
                                                    )}
                                                {can.roles && (
                                                    <DropdownMenuItem
                                                        onSelect={() =>
                                                            setRolesFor(user)
                                                        }
                                                    >
                                                        Roles…
                                                    </DropdownMenuItem>
                                                )}
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        act(
                                                            `/users/${user.ulid}/sign-out-everywhere`,
                                                        )
                                                    }
                                                >
                                                    Sign out everywhere
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        act(
                                                            `/users/${user.ulid}/security-reset`,
                                                        )
                                                    }
                                                >
                                                    Reset sign-in security
                                                </DropdownMenuItem>
                                                {user.status !==
                                                    'deactivated' && (
                                                    <DropdownMenuItem
                                                        className="text-destructive"
                                                        onSelect={() =>
                                                            setDeactivating({
                                                                ulid: user.ulid,
                                                                name: user.name,
                                                                kind: user.kind,
                                                            })
                                                        }
                                                    >
                                                        Deactivate…
                                                    </DropdownMenuItem>
                                                )}
                                                {user.kind === 'agent' &&
                                                    user.status !==
                                                        'deactivated' && (
                                                        <DropdownMenuItem
                                                            className="text-destructive"
                                                            onSelect={() =>
                                                                setRejecting({
                                                                    ulid: user.ulid,
                                                                    name: user.name,
                                                                })
                                                            }
                                                        >
                                                            Reject and refund…
                                                        </DropdownMenuItem>
                                                    )}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}

                <Dialog
                    open={deactivating !== null}
                    onOpenChange={(open) => !open && setDeactivating(null)}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                Deactivate {deactivating?.name}?
                            </DialogTitle>
                            <DialogDescription>
                                They are signed out straight away and can no
                                longer sign in. You can reactivate them later.
                            </DialogDescription>
                        </DialogHeader>
                        {deactivating?.kind === 'agent' && (
                            <p className="text-sm">
                                Is this agent leaving? Their open deals,
                                listings and clients stay in their name. Use{' '}
                                <a
                                    className="font-medium underline"
                                    href={`/roster/${deactivating.ulid}`}
                                >
                                    Start offboarding
                                </a>{' '}
                                on their roster page first: it shows what to
                                hand over and deactivates them when you finish.
                            </p>
                        )}
                        <DialogFooter>
                            <Button
                                variant="outline"
                                onClick={() => setDeactivating(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                variant="destructive"
                                onClick={() => {
                                    if (deactivating) {
                                        act(
                                            `/users/${deactivating.ulid}/deactivate`,
                                        );
                                    }
                                    setDeactivating(null);
                                }}
                            >
                                Deactivate now
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                {rejecting && (
                    <RejectRefund
                        url={`/users/${rejecting.ulid}/reject-refund`}
                        who={rejecting.name}
                        what="Their seat plan is cancelled and their latest payment refunded in full (if they paid by card), their account closed, and they're emailed why. You get a copy."
                        onDone={() => setRejecting(null)}
                    />
                )}

                <Pagination
                    page={users.current_page}
                    lastPage={users.last_page}
                    total={users.total}
                    onPageChange={(page) =>
                        router.get(
                            '/users',
                            { ...filters, page },
                            { preserveState: true },
                        )
                    }
                />
            </div>

            <Dialog open={inviting} onOpenChange={setInviting}>
                <DialogContent className="max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Invite someone</DialogTitle>
                        <DialogDescription>
                            They get an email with a link to set their password.
                            The link expires in 7 days.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        id="invite-form"
                        className="grid gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post('/users/invitations', {
                                preserveScroll: true,
                                onSuccess: () => {
                                    setInviting(false);
                                    form.reset();
                                },
                            });
                        }}
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <FormField
                                label="First name"
                                error={form.errors.first_name}
                                required
                            >
                                {(control) => (
                                    <Input
                                        {...control}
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
                                required
                            >
                                {(control) => (
                                    <Input
                                        {...control}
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
                        <FormField
                            label="Email"
                            error={form.errors.email}
                            required
                        >
                            {(control) => (
                                <Input
                                    {...control}
                                    type="email"
                                    value={form.data.email}
                                    onChange={(e) =>
                                        form.setData('email', e.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <FormField label="Role" error={form.errors.kind}>
                            {(control) => (
                                <Select
                                    value={form.data.kind}
                                    onValueChange={(kind) =>
                                        form.setData('kind', kind)
                                    }
                                >
                                    <SelectTrigger {...control}>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {kinds.map((k) => (
                                            <SelectItem
                                                key={k.value}
                                                value={k.value}
                                            >
                                                {k.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </FormField>
                        {form.data.kind === 'agent' && (
                            <div className="grid gap-4">
                                <FormField
                                    label="Sponsor"
                                    help="Who brought them in. They join their network tree and revenue share."
                                    error={form.errors.sponsor}
                                >
                                    {(control) => (
                                        <Select
                                            value={
                                                form.data.sponsor || '__none'
                                            }
                                            onValueChange={(v) =>
                                                form.setData(
                                                    'sponsor',
                                                    v === '__none' ? '' : v,
                                                )
                                            }
                                        >
                                            <SelectTrigger {...control}>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="__none">
                                                    No sponsor (under the
                                                    company)
                                                </SelectItem>
                                                {sponsors.map((a) => (
                                                    <SelectItem
                                                        key={a.ulid}
                                                        value={a.ulid}
                                                    >
                                                        {a.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    )}
                                </FormField>
                                {seats && seats.total > 0 && (
                                    <FormField
                                        label="Who pays for their seat"
                                        help={
                                            seats.left > 0
                                                ? `Your package covers ${seats.total} agent seats: ${seats.left} left. Covered agents add no card.`
                                                : `All ${seats.total} covered seats are in use. This agent pays for their own seat, or take a covered seat back from another agent first.`
                                        }
                                        error={form.errors.seat}
                                    >
                                        {(control) => (
                                            <Select
                                                value={
                                                    form.data.seat || '__pays'
                                                }
                                                onValueChange={(v) =>
                                                    form.setData(
                                                        'seat',
                                                        v === '__pays' ? '' : v,
                                                    )
                                                }
                                            >
                                                <SelectTrigger {...control}>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="__pays">
                                                        The agent pays for their
                                                        own seat
                                                    </SelectItem>
                                                    {seats.plans.map((p) => (
                                                        <SelectItem
                                                            key={p.ulid}
                                                            value={p.ulid}
                                                            disabled={
                                                                seats.left === 0
                                                            }
                                                        >
                                                            Covered by the
                                                            brokerage: {p.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        )}
                                    </FormField>
                                )}
                                {plans.length > 0 && (
                                    <FormField
                                        label="Commission plan"
                                        help="The plan they start on. You can move them later."
                                        error={form.errors.plan}
                                    >
                                        {(control) => (
                                            <Select
                                                value={
                                                    form.data.plan ||
                                                    '__default'
                                                }
                                                onValueChange={(v) =>
                                                    form.setData(
                                                        'plan',
                                                        v === '__default'
                                                            ? ''
                                                            : v,
                                                    )
                                                }
                                            >
                                                <SelectTrigger {...control}>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="__default">
                                                        Default plan
                                                        {plans.find(
                                                            (p) => p.default,
                                                        )
                                                            ? ` (${plans.find((p) => p.default)?.name})`
                                                            : ''}
                                                    </SelectItem>
                                                    {plans
                                                        .filter(
                                                            (p) => !p.default,
                                                        )
                                                        .map((p) => (
                                                            <SelectItem
                                                                key={p.ulid}
                                                                value={p.ulid}
                                                            >
                                                                {p.name}
                                                            </SelectItem>
                                                        ))}
                                                </SelectContent>
                                            </Select>
                                        )}
                                    </FormField>
                                )}
                            </div>
                        )}
                        {form.data.kind === 'assistant' && (
                            <FormField
                                label="Assists"
                                help="The agent this assistant works for"
                                error={form.errors.assisted_user_id}
                                required
                            >
                                {(control) => (
                                    <Select
                                        value={form.data.assisted_user_id}
                                        onValueChange={(id) =>
                                            form.setData('assisted_user_id', id)
                                        }
                                    >
                                        <SelectTrigger {...control}>
                                            <SelectValue placeholder="Choose an agent" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {agents.map((a) => (
                                                <SelectItem
                                                    key={a.id}
                                                    value={String(a.id)}
                                                >
                                                    {a.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            </FormField>
                        )}
                    </form>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setInviting(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            form="invite-form"
                            disabled={form.processing}
                        >
                            Send invitation
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {viewAs && (
                <ViewAsDialog
                    name={viewAs.name}
                    url={`/users/${viewAs.ulid}/impersonate`}
                    onClose={() => setViewAs(null)}
                />
            )}
            {rolesFor && (
                <RoleAssignDialog
                    user={rolesFor}
                    roles={roles ?? []}
                    grants={grants?.[rolesFor.ulid] ?? []}
                    onClose={() => setRolesFor(null)}
                />
            )}
        </>
    );
}

UsersIndex.layout = {
    breadcrumbs: [{ title: 'People', href: '/users' }],
};

/**
 * SX3: people who lost the phone they sign in with. The broker checks it is really them (by calling the number they
 * already have, or in person) before resetting their sign-in.
 */
function SignInHelpRequests({
    requests,
}: {
    requests: NonNullable<Props['signInHelp']>;
}) {
    const [checked, setChecked] = useState<Record<string, boolean>>({});

    return (
        <section
            aria-labelledby="sign-in-help"
            className="grid gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-base text-amber-950 dark:bg-amber-950 dark:text-amber-100"
        >
            <h2 id="sign-in-help" className="font-medium">
                Asked for help signing in ({requests.length})
            </h2>
            {requests.map((r) => (
                <div key={r.ulid} className="grid gap-2">
                    <p>
                        <strong>{r.name}</strong> ({r.email}) lost the phone
                        they sign in with. Call them on the number you already
                        have for them first.
                    </p>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            className="size-5"
                            checked={checked[r.ulid] ?? false}
                            onChange={(e) =>
                                setChecked({
                                    ...checked,
                                    [r.ulid]: e.target.checked,
                                })
                            }
                        />
                        I spoke with them and it is really them
                    </label>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            size="lg"
                            disabled={!checked[r.ulid]}
                            onClick={() =>
                                router.post(
                                    `/users/sign-in-help/${r.ulid}/reset`,
                                    { confirmed: true },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Reset sign-in
                        </Button>
                        <Button
                            size="lg"
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `/users/sign-in-help/${r.ulid}/decline`,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Not them
                        </Button>
                    </div>
                </div>
            ))}
        </section>
    );
}
