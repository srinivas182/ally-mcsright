import { Head, Link, router } from '@inertiajs/react';
import { CheckCircle2, CircleAlert, Sparkles, Upload } from 'lucide-react';
import { useRef, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';

type Form = {
    name: string;
    why: string;
    needed: boolean;
    template: string | null;
};
type Checklist = {
    state: string | null;
    state_name: string | null;
    supported: boolean;
    auto: boolean;
    where: string | null;
    steps: string[];
    groups: { title: string; forms: Form[] }[];
    missing: number;
    ready: boolean;
};

/**
 * Owner's request (19 Dec 2026): the contract forms Ally fills for the brokerage's state, found or missing, uploaded from
 * here under the name the contract assistant looks for, with how Ally uses them.
 */
export default function ContractForms({ checklist }: { checklist: Checklist }) {
    return (
        <>
            <Head title="Contract forms" />
            <div className="mx-auto grid w-full max-w-4xl gap-5 p-4 md:p-6">
                <PageHeader
                    title="Contract forms"
                    description={
                        checklist.supported
                            ? `The ${checklist.state_name} forms Ally fills in when your agents write a contract. ${checklist.ready ? 'Everything needed is here.' : `${checklist.missing} needed form${checklist.missing === 1 ? ' is' : 's are'} missing.`}`
                            : 'The contract assistant writes contracts in Texas, Florida, Illinois and Mississippi. Your forms and e-signing still work for every state.'
                    }
                    actions={
                        <Button asChild variant="outline">
                            <Link href="/forms/templates">All forms</Link>
                        </Button>
                    }
                />

                <section
                    aria-label="How Ally uses these forms"
                    className="grid gap-2 rounded-lg border border-primary/30 bg-primary/5 p-4 text-sm"
                >
                    <h2 className="flex items-center gap-2 font-semibold">
                        <Sparkles className="size-4" aria-hidden="true" /> How
                        Ally uses these forms
                    </h2>
                    <ol className="grid list-decimal gap-1 pl-5">
                        <li>
                            On a deal, your agent presses{' '}
                            <strong>Write the contract</strong> and answers
                            plain questions, typed or spoken.
                        </li>
                        <li>
                            Ally picks the forms this deal needs from this list
                            (a loan adds the financing addendum, an older home
                            the lead-based paint form) and fills every box from
                            the answers and the deal.
                        </li>
                        <li>
                            Ally never suggests amounts and never writes legal
                            wording. Your agent checks the contract, then it
                            comes to you to approve before the client signs.
                        </li>
                        <li>
                            When you open a form and fix where a box sits, the
                            fix is kept for every agent and every contract.
                        </li>
                    </ol>
                </section>

                {checklist.supported && (
                    <section className="grid gap-2 rounded-lg border p-4 text-sm">
                        <h2 className="font-semibold">
                            Where your {checklist.state_name} forms come from
                        </h2>
                        <p className="text-muted-foreground">
                            {checklist.where}
                        </p>
                        {!checklist.auto && (
                            <p>
                                These forms are licensed to your association's
                                members, so RightAlly can't supply them. Upload
                                each one once below. RightAlly names it the way
                                Ally looks for it.
                            </p>
                        )}
                    </section>
                )}

                {checklist.groups.map((g) => (
                    <section
                        key={g.title}
                        aria-label={g.title}
                        className="grid gap-2 rounded-lg border p-4 text-sm"
                    >
                        <h2 className="font-semibold">{g.title}</h2>
                        <ul className="grid gap-2">
                            {g.forms.map((f) => (
                                <FormRow
                                    key={f.name}
                                    form={f}
                                    auto={
                                        checklist.auto &&
                                        g.title === 'Buyer offers'
                                    }
                                />
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </>
    );
}

function FormRow({ form, auto }: { form: Form; auto: boolean }) {
    const file = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const upload = (f: File) => {
        setBusy(true);
        setError(null);
        router.post(
            '/forms/templates',
            { name: form.name, file: f },
            {
                forceFormData: true,
                preserveScroll: true,
                onError: (e) =>
                    setError(
                        Object.values(e)[0] ?? 'The form could not be added.',
                    ),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <li className="flex flex-wrap items-start justify-between gap-3 rounded-md border p-3">
            <div className="grid min-w-0 flex-1 gap-0.5">
                <span className="flex flex-wrap items-center gap-2 font-medium">
                    {form.template ? (
                        <CheckCircle2
                            className="size-4 text-emerald-600"
                            aria-label="Added"
                        />
                    ) : (
                        <CircleAlert
                            className={`size-4 ${form.needed ? 'text-amber-600' : 'text-muted-foreground'}`}
                            aria-label="Missing"
                        />
                    )}
                    {form.name}
                    <Badge variant={form.needed ? 'default' : 'secondary'}>
                        {form.needed ? 'Needed' : 'When a deal needs it'}
                    </Badge>
                </span>
                <span className="text-muted-foreground">{form.why}</span>
                {error && (
                    <span role="alert" className="text-destructive">
                        {error}
                    </span>
                )}
            </div>
            {form.template ? (
                <Button asChild size="sm" variant="outline">
                    <a href={`/forms/templates#t-${form.template}`}>
                        Check its boxes
                    </a>
                </Button>
            ) : auto ? (
                <span className="text-xs text-muted-foreground">
                    RightAlly adds this TREC form for you (daily).
                </span>
            ) : (
                <>
                    <input
                        ref={file}
                        type="file"
                        accept="application/pdf"
                        className="sr-only"
                        aria-label={`PDF of ${form.name}`}
                        onChange={(e) => {
                            const f = e.target.files?.[0];
                            if (f) {
                                upload(f);
                            }
                            e.target.value = '';
                        }}
                    />
                    <Button
                        size="sm"
                        disabled={busy}
                        onClick={() => file.current?.click()}
                    >
                        <Upload aria-hidden="true" />
                        {busy ? 'Adding…' : 'Upload PDF'}
                    </Button>
                </>
            )}
        </li>
    );
}
