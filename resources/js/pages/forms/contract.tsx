import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Textarea } from '@/components/ui/textarea';

type Question = {
    key: string;
    group: string;
    ask: string;
    help: string;
    type:
        | 'text'
        | 'longtext'
        | 'money'
        | 'days'
        | 'years'
        | 'percent'
        | 'year'
        | 'date'
        | 'yesno'
        | 'choice';
    options?: Record<string, string>;
    optional?: boolean;
    answer: unknown;
    answered: boolean;
    later: boolean;
    suggestion: unknown;
};
type Props = {
    deal: { ulid: string; street: string; city: string | null; state: string };
    supported: boolean;
    manages: boolean;
    interview: {
        questions: Question[];
        next: string | null;
        done: boolean;
        groups: Record<string, string>;
        name: string;
    } | null;
    summary: {
        lines: { group: string; label: string; value: string; key: string }[];
        warnings: string[];
        blanks: string[];
        forms: {
            name: string;
            why: string;
            template: string | null;
            optional: boolean;
        }[];
    } | null;
    guide: { state: string; where: string; steps: string[] } | null;
};

const opts = { preserveScroll: true };

/** Stored answers and suggestions as text for the answer box (money in cents → dollars). */
function asText(q: Question, v: unknown): string {
    if (v === null || v === undefined) {
        return '';
    }
    if (q.type === 'money' && typeof v === 'number') {
        return (v / 100).toLocaleString('en-US', {
            maximumFractionDigits: 2,
        });
    }
    return typeof v === 'string' || typeof v === 'number' ? String(v) : '';
}

/**
 * CA1 (Dec 2026): the contract assistant. One plain question at a time, a summary to check, then the TREC contract
 * filled from the answers. It never suggests what to offer or pay, and never writes legal wording.
 */
export default function Contract({
    deal,
    supported,
    interview,
    summary,
    manages,
    guide,
}: Props) {
    const [current, setCurrent] = useState<string | null>(
        interview?.next ?? null,
    );
    useEffect(() => setCurrent(interview?.next ?? null), [interview?.next]);
    const questions = interview?.questions ?? [];
    const q = questions.find((x) => x.key === current) ?? null;
    const position = q ? questions.indexOf(q) + 1 : questions.length;
    const back = `/forms/deals/${deal.ulid}`;

    return (
        <>
            <Head title={`Contract — ${deal.street}`} />
            <div className="flex max-w-3xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title={interview?.name ?? 'Write the contract'}
                    description={`${deal.street}${deal.city ? `, ${deal.city}` : ''}`}
                    actions={
                        <Link className="text-sm underline" href={back}>
                            Back to forms
                        </Link>
                    }
                />
                {!supported || !interview || !summary ? (
                    <p className="rounded-lg border p-4 text-lg">
                        The contract assistant writes buyer offers, listing
                        agreements and leases in Texas, Florida, Illinois and
                        Mississippi, for now. For this deal, choose the forms
                        yourself on the forms page.
                    </p>
                ) : q ? (
                    <QuestionCard
                        key={q.key}
                        q={q}
                        position={position}
                        total={questions.length}
                        group={interview.groups[q.group] ?? ''}
                        url={`/forms/deals/${deal.ulid}/contract/answer`}
                        onBack={() => {
                            const i = questions.indexOf(q);
                            if (i > 0) {
                                setCurrent(questions[i - 1].key);
                            }
                        }}
                        onSkipAhead={() => setCurrent(null)}
                        onSaved={(fresh, next) => {
                            const at = fresh.findIndex((x) => x.key === q.key);
                            const after = at >= 0 ? fresh[at + 1] : undefined;
                            // The question after this one; at the end, the first one still open (or the summary).
                            setCurrent(after ? after.key : next);
                        }}
                    />
                ) : (
                    <Summary
                        deal={deal}
                        summary={summary}
                        onEdit={(key) => setCurrent(key)}
                        unanswered={questions.filter((x) => !x.answered)}
                        manages={manages}
                        guide={guide}
                    />
                )}
                <p className="text-xs text-muted-foreground">
                    The assistant fills in the forms with your answers. It does
                    not give legal advice or write legal wording. Your broker
                    approves the contract before it goes to your client.
                </p>
            </div>
        </>
    );
}

function QuestionCard({
    q,
    position,
    total,
    group,
    url,
    onBack,
    onSkipAhead,
    onSaved,
}: {
    q: Question;
    position: number;
    total: number;
    group: string;
    url: string;
    onBack: () => void;
    onSkipAhead: () => void;
    /** QA 28 Dec (#28, #29): after an answer, the next question in order (also after Back). */
    onSaved: (questions: Question[], next: string | null) => void;
}) {
    const [value, setValue] = useState<string>(
        q.answered ? asText(q, q.answer) : asText(q, q.suggestion),
    );
    const [error, setError] = useState<string | null>(null);
    const save = (v: unknown, later = false) =>
        router.post(
            url,
            { key: q.key, value: v as string, later },
            {
                ...opts,
                onError: (e) => setError(Object.values(e)[0] ?? 'Try again.'),
                onSuccess: (page) => {
                    setError(null);
                    const fresh = (
                        page.props as {
                            interview?: {
                                questions: Question[];
                                next: string | null;
                            } | null;
                        }
                    ).interview;
                    onSaved(fresh?.questions ?? [], fresh?.next ?? null);
                },
            },
        );
    const suggestion =
        q.suggestion !== null && q.suggestion !== undefined && !q.answered
            ? asText(q, q.suggestion)
            : null;

    return (
        <section
            aria-labelledby="question"
            className="grid gap-4 rounded-xl border p-5"
        >
            <div className="flex items-center justify-between text-sm text-muted-foreground">
                <span>{group}</span>
                <span>
                    Question {position} of {total}
                </span>
            </div>
            <div className="grid gap-1">
                <h2 id="question" className="text-2xl font-semibold">
                    {q.ask}
                </h2>
                <p className="text-muted-foreground">{q.help}</p>
            </div>
            {q.type === 'choice' && q.options ? (
                <div className="grid gap-2">
                    {Object.entries(q.options).map(([k, label]) => (
                        <Button
                            key={k}
                            type="button"
                            size="lg"
                            variant={q.answer === k ? 'secondary' : 'outline'}
                            className="h-auto justify-start py-3 text-left text-base whitespace-normal"
                            onClick={() => save(k)}
                        >
                            {label}
                        </Button>
                    ))}
                </div>
            ) : q.type === 'yesno' ? (
                <div className="flex gap-2">
                    {(
                        [
                            ['yes', 'Yes'],
                            ['no', 'No'],
                        ] as const
                    ).map(([k, label]) => (
                        <Button
                            key={k}
                            type="button"
                            size="lg"
                            className="min-w-24 text-base"
                            variant={
                                q.answered && (q.answer ? 'yes' : 'no') === k
                                    ? 'secondary'
                                    : 'outline'
                            }
                            onClick={() => save(k)}
                        >
                            {label}
                        </Button>
                    ))}
                </div>
            ) : (
                <form
                    className="grid gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        save(value);
                    }}
                >
                    {q.type === 'longtext' ? (
                        <Textarea
                            aria-label={q.ask}
                            rows={4}
                            className="text-base"
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                        />
                    ) : (
                        <div className="flex items-center gap-2">
                            {q.type === 'money' && (
                                <span className="text-xl" aria-hidden="true">
                                    $
                                </span>
                            )}
                            <Input
                                aria-label={q.ask}
                                className="h-12 text-lg"
                                type={q.type === 'date' ? 'date' : 'text'}
                                inputMode={
                                    [
                                        'money',
                                        'days',
                                        'year',
                                        'years',
                                        'percent',
                                    ].includes(q.type)
                                        ? 'decimal'
                                        : undefined
                                }
                                value={value}
                                onChange={(e) => setValue(e.target.value)}
                            />
                            {q.type === 'days' && (
                                <span className="text-lg">days</span>
                            )}
                            {q.type === 'years' && (
                                <span className="text-lg">years</span>
                            )}
                            {q.type === 'percent' && (
                                <span className="text-lg">%</span>
                            )}
                        </div>
                    )}
                    {suggestion && value !== suggestion && (
                        <button
                            type="button"
                            className="justify-self-start text-sm text-primary underline"
                            onClick={() => setValue(suggestion)}
                        >
                            Use what RightAlly has: {q.type === 'money' && '$'}
                            {suggestion}
                        </button>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" size="lg">
                            Next
                        </Button>
                    </div>
                </form>
            )}
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
            <div className="flex flex-wrap gap-2 border-t pt-3">
                <Button
                    type="button"
                    variant="ghost"
                    onClick={onBack}
                    disabled={position <= 1}
                >
                    Back
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    onClick={() => save(null, true)}
                >
                    I don&apos;t know yet
                </Button>
                <Button type="button" variant="ghost" onClick={onSkipAhead}>
                    See the summary
                </Button>
            </div>
        </section>
    );
}

function Summary({
    deal,
    summary,
    onEdit,
    unanswered,
    manages,
    guide,
}: {
    manages: boolean;
    guide: Props['guide'];
    deal: Props['deal'];
    summary: NonNullable<Props['summary']>;
    onEdit: (key: string) => void;
    unanswered: Question[];
}) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const groups = [...new Set(summary.lines.map((l) => l.group))];
    // Dec 2026: a seller's disclosure (optional) is attached when the brokerage has it; it never holds the contract up.
    const missing = summary.forms.filter(
        (f) => f.template === null && !f.optional,
    );

    return (
        <section className="grid gap-4" aria-labelledby="summary-title">
            <h2 id="summary-title" className="text-2xl font-semibold">
                Check the answers
            </h2>
            {summary.warnings.length > 0 && (
                <ul className="grid gap-1 rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                    {summary.warnings.map((w) => (
                        <li key={w}>{w}</li>
                    ))}
                </ul>
            )}
            {groups.map((g) => (
                <div key={g} className="grid gap-1">
                    <h3 className="text-sm font-medium text-muted-foreground">
                        {g}
                    </h3>
                    <dl className="divide-y rounded-lg border">
                        {summary.lines
                            .filter((l) => l.group === g)
                            .map((l) => (
                                <div
                                    key={l.label}
                                    className="flex items-center gap-3 p-3"
                                >
                                    <dt className="flex-1 text-muted-foreground">
                                        {l.label}
                                    </dt>
                                    <dd className="text-right font-medium">
                                        {l.value}
                                    </dd>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => onEdit(l.key)}
                                    >
                                        Change
                                    </Button>
                                </div>
                            ))}
                    </dl>
                </div>
            ))}
            {unanswered.length > 0 && (
                <div className="grid gap-1 rounded-lg border p-3">
                    <h3 className="font-medium">Still to answer</h3>
                    <ul className="grid gap-1">
                        {unanswered.map((q) => (
                            <li key={q.key}>
                                <button
                                    type="button"
                                    className="underline"
                                    onClick={() => onEdit(q.key)}
                                >
                                    {q.ask}
                                </button>
                                {q.later
                                    ? " (you chose: I don't know yet)"
                                    : ''}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <div className="grid gap-1">
                <h3 className="text-sm font-medium text-muted-foreground">
                    Forms this needs
                </h3>
                <ul className="divide-y rounded-lg border">
                    {summary.forms.map((f) => (
                        <li
                            key={f.name}
                            className="flex items-start justify-between gap-2 p-3"
                        >
                            <span>
                                <span className="font-medium">{f.name}</span>
                                <span className="block text-sm text-muted-foreground">
                                    {f.why}
                                </span>
                            </span>
                            {f.template ? (
                                <Badge variant="secondary">Ready</Badge>
                            ) : f.optional ? (
                                <Badge variant="outline">
                                    Attach if you have it
                                </Badge>
                            ) : (
                                <Badge variant="destructive">
                                    Not in your library
                                </Badge>
                            )}
                        </li>
                    ))}
                </ul>
                {/* Dec 2026 (owner): where this state's forms come from, so nobody has to guess. */}
                {missing.length > 0 && guide && (
                    <div className="rounded-lg border bg-muted/40 p-3 text-sm">
                        <p className="font-medium">
                            Where {guide.state} forms come from
                        </p>
                        <p className="text-muted-foreground">{guide.where}</p>
                        {manages && (
                            <ol className="mt-2 list-decimal space-y-1 pl-5">
                                {guide.steps.map((step) => (
                                    <li key={step}>{step}</li>
                                ))}
                            </ol>
                        )}
                    </div>
                )}
                {missing.length > 0 &&
                    (manages ? (
                        <p className="text-sm">
                            Add the missing forms once for the whole brokerage
                            under{' '}
                            <Link
                                href="/forms/contract-forms"
                                className="underline"
                            >
                                Forms → Contract forms
                            </Link>
                            .
                        </p>
                    ) : (
                        <p className="flex flex-wrap items-center gap-2 text-sm">
                            Your broker adds these forms once for everyone. Your
                            answers are saved.
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.post(
                                        `/forms/deals/${deal.ulid}/contract/ask-for-forms`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Tell my broker
                            </Button>
                        </p>
                    ))}
            </div>
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
            <div>
                <Button
                    size="lg"
                    disabled={busy || missing.length > 0}
                    onClick={() =>
                        router.post(
                            `/forms/deals/${deal.ulid}/contract/prepare`,
                            {},
                            {
                                onStart: () => setBusy(true),
                                onFinish: () => setBusy(false),
                                onError: (e) =>
                                    setError(
                                        Object.values(e)[0] ?? 'Try again.',
                                    ),
                            },
                        )
                    }
                >
                    Prepare the contract
                </Button>
                <p className="mt-1 text-sm text-muted-foreground">
                    Makes the filled forms for you to check. Nothing is sent.
                </p>
            </div>
        </section>
    );
}
