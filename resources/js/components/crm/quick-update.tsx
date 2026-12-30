import { router } from '@inertiajs/react';
import { useState } from 'react';

import { confirmCredits } from '@/components/credit-consent';
import { NextStep } from '@/components/crm/next-step';
import { VoiceButton } from '@/components/crm/voice-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { postJson } from '@/lib/http';

type Proposal = {
    note: string;
    call_outcome: string | null;
    lifecycle: string | null;
    tags: string[];
    task_title: string;
    task_due: string | null;
    task_due_at?: string | null;
    pipeline_stage?: { id: number; name: string } | null;
};

const lifecycleWords: Record<string, string> = {
    lead: 'Lead',
    active: 'Active client',
    under_contract: 'Under contract',
    past_client: 'Past client',
    sphere: 'Sphere',
};

const outcomes: Record<string, string> = {
    connected: 'Connected',
    left_voicemail: 'Left voicemail',
    no_answer: 'No answer',
    wrong_number: 'Wrong number',
};

/** Say or type what happened; review the proposed update; Confirm. Nothing changes before Confirm. */
export function QuickUpdate({
    contactUlid,
    name,
}: {
    contactUlid: string;
    name?: string;
}) {
    const [text, setText] = useState('');
    // Dec 2026: after a confirmed update with no follow-up task, one tap for what comes next.
    const [next, setNext] = useState(false);
    const [proposal, setProposal] = useState<Proposal | null>(null);
    const [moveStage, setMoveStage] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const preview = async (value = text) => {
        if (value.trim() === '') return;
        if (!(await confirmCredits('ai.crm_voice_log'))) return;
        setBusy(true);
        setError(null);
        try {
            const { proposal: p } = await postJson<{ proposal: Proposal }>(
                `/contacts/${contactUlid}/voice-log/parse`,
                { text: value },
            );
            setProposal(p);
            setMoveStage(true);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <section
            aria-label="Quick update"
            className="grid gap-2 rounded-lg border p-3"
        >
            <div className="flex items-center justify-between gap-2">
                <p className="text-sm font-medium">Quick update</p>
                <VoiceButton
                    label="Speak update"
                    onText={(t) => {
                        setText(t);
                        void preview(t);
                    }}
                />
            </div>
            <Textarea
                aria-label="What happened?"
                placeholder="e.g. Talked to Pat, pre-approved for 340, wants to see homes Saturday"
                value={text}
                onChange={(e) => setText(e.target.value)}
            />
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {!proposal && (
                <Button
                    size="sm"
                    className="justify-self-end"
                    disabled={busy || text.trim() === ''}
                    onClick={() => void preview()}
                >
                    {busy ? 'Reading…' : 'Preview'}
                </Button>
            )}
            {proposal && (
                <div className="grid gap-2 rounded-md border bg-muted/30 p-3 text-sm">
                    <label className="grid gap-1">
                        Note
                        <Textarea
                            value={proposal.note}
                            onChange={(e) =>
                                setProposal({
                                    ...proposal,
                                    note: e.target.value,
                                })
                            }
                        />
                    </label>
                    {proposal.call_outcome && (
                        <p>Call: {outcomes[proposal.call_outcome]}</p>
                    )}
                    {/* QA 28 Dec (BUG-078): plain words, and the pipeline stage the update points to. */}
                    {proposal.lifecycle && (
                        <p>
                            Contact type:{' '}
                            {lifecycleWords[proposal.lifecycle] ??
                                proposal.lifecycle.replace(/_/g, ' ')}
                        </p>
                    )}
                    {proposal.pipeline_stage && (
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                className="size-4"
                                checked={moveStage}
                                onChange={(e) => setMoveStage(e.target.checked)}
                            />
                            Move to {proposal.pipeline_stage.name} in the
                            pipeline
                        </label>
                    )}
                    {proposal.tags.length > 0 && (
                        <p>Tags: {proposal.tags.join(', ')}</p>
                    )}
                    <label className="grid gap-1">
                        Follow-up task (optional)
                        <Input
                            value={proposal.task_title}
                            onChange={(e) =>
                                setProposal({
                                    ...proposal,
                                    task_title: e.target.value,
                                })
                            }
                        />
                    </label>
                    {/* QA 30 Dec (B171): the preview shows when the task is due, and it can be changed. */}
                    {proposal.task_title.trim() !== '' && (
                        <label className="grid gap-1 text-sm">
                            Task due
                            <Input
                                type="datetime-local"
                                value={proposal.task_due_at ?? ''}
                                onChange={(e) =>
                                    setProposal({
                                        ...proposal,
                                        task_due_at: e.target.value || null,
                                    })
                                }
                            />
                            {!proposal.task_due_at && (
                                <span className="text-muted-foreground">
                                    {proposal.task_due === 'today'
                                        ? 'Today, 5pm'
                                        : proposal.task_due === 'next_week'
                                          ? 'Next Monday, 9am'
                                          : 'Tomorrow, 9am'}
                                    , unless you pick a date and time.
                                </span>
                            )}
                        </label>
                    )}
                    <div className="flex justify-end gap-2">
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setProposal(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            size="sm"
                            onClick={() =>
                                router.post(
                                    `/contacts/${contactUlid}/voice-log`,
                                    {
                                        ...proposal,
                                        pipeline_stage: moveStage
                                            ? (proposal.pipeline_stage ?? null)
                                            : null,
                                    },
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => {
                                            setNext(
                                                proposal.task_title.trim() ===
                                                    '',
                                            );
                                            setProposal(null);
                                            setText('');
                                        },
                                    },
                                )
                            }
                        >
                            Confirm
                        </Button>
                    </div>
                </div>
            )}
            {next && (
                <NextStep
                    contactUlid={contactUlid}
                    name={name}
                    onDone={() => setNext(false)}
                />
            )}
        </section>
    );
}
