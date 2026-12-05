import { useForm } from '@inertiajs/react';

import { confirmCredits } from '@/components/credit-consent';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/**
 * "Write a post with AI": a brief in, a checked draft out (figures only from the MLS, Fair Housing wording removed,
 * scored for search and AI answers). Brokers use it on the brokerage's blog; agents on My blog (Dec 2026), from their
 * own AI credits first. Nothing is published by the AI.
 */
export function AiWriter({
    places,
    url,
}: {
    places: { slug: string; name: string }[];
    url: string;
}) {
    const form = useForm({
        topic: '',
        audience: '',
        tone: 'friendly',
        length: 'medium',
        area: '',
        keywords: '',
    });

    return (
        <form
            className="grid gap-3 rounded-lg border p-4 text-sm"
            onSubmit={(e) => {
                e.preventDefault();
                void confirmCredits('ai.site_post').then(
                    (ok) => ok && form.post(url),
                );
            }}
        >
            <h2 className="font-semibold">Write a post with AI</h2>
            <p className="text-muted-foreground">
                AI writes a draft from your brief, using only real figures from
                your MLS data. It checks the draft for search and AI answers and
                for Fair Housing wording. Nothing is published until you choose
                to. Uses AI credits.
            </p>
            <Input
                aria-label="Topic"
                placeholder="Topic, e.g. How much are closing costs in Austin?"
                value={form.data.topic}
                onChange={(e) => form.setData('topic', e.target.value)}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <Input
                    aria-label="Readers"
                    placeholder="Readers, e.g. first-time buyers"
                    value={form.data.audience}
                    onChange={(e) => form.setData('audience', e.target.value)}
                />
                <Input
                    aria-label="Keywords"
                    placeholder="Keywords (optional)"
                    value={form.data.keywords}
                    onChange={(e) => form.setData('keywords', e.target.value)}
                />
                <select
                    aria-label="Area figures"
                    className="rounded-md border bg-background px-2 py-2"
                    value={form.data.area}
                    onChange={(e) => form.setData('area', e.target.value)}
                >
                    <option value="">No market figures</option>
                    {places.map((p) => (
                        <option key={p.slug} value={p.slug}>
                            Use figures for {p.name}
                        </option>
                    ))}
                </select>
                <div className="flex gap-2">
                    <select
                        aria-label="Tone"
                        className="flex-1 rounded-md border bg-background px-2"
                        value={form.data.tone}
                        onChange={(e) => form.setData('tone', e.target.value)}
                    >
                        <option value="friendly">Friendly</option>
                        <option value="expert">Expert</option>
                        <option value="luxury">Luxury</option>
                    </select>
                    <select
                        aria-label="Length"
                        className="flex-1 rounded-md border bg-background px-2"
                        value={form.data.length}
                        onChange={(e) => form.setData('length', e.target.value)}
                    >
                        <option value="short">Short</option>
                        <option value="medium">Medium</option>
                        <option value="long">Long</option>
                    </select>
                </div>
            </div>
            {Object.values(form.errors).map((m) => (
                <p key={m} className="text-destructive">
                    {m}
                </p>
            ))}
            <div>
                <Button
                    disabled={form.processing || form.data.topic.trim() === ''}
                >
                    {form.processing
                        ? 'Writing… (up to a minute)'
                        : 'Write draft'}
                </Button>
            </div>
        </form>
    );
}
