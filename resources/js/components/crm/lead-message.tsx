/**
 * A lead's message, easy to read: what they asked for first (a call, a showing, what they are looking for), then, for
 * leads from the website chat, the conversation itself one message per line behind "Show the chat". Other messages
 * (a form, a portal) are shown as written, keeping their line breaks.
 */
export function LeadMessage({ message }: { message: string }) {
    const lines = message.split('\n');
    const at = lines.findIndex((l) => /^Chat with .+:$/.test(l.trim()));
    if (at < 0) {
        return <p className="line-clamp-6 whitespace-pre-line">“{message}”</p>;
    }
    const summary = lines.slice(0, at).filter((l) => l.trim() !== '');
    const turns = lines
        .slice(at + 1)
        .filter((l) => l.trim() !== '')
        .map((l) => {
            const m =
                /^(Visitor|Assistant|Agent \(a person on the team\)):\s*(.*)$/.exec(
                    l,
                );

            return m
                ? { who: m[1].startsWith('Agent') ? 'Agent' : m[1], text: m[2] }
                : { who: '', text: l };
        });

    return (
        <div className="grid gap-1">
            {summary.map((l) => (
                <p key={l} className="font-medium">
                    {l}
                </p>
            ))}
            <details className="rounded-md border bg-background/60 px-3 py-2">
                <summary className="cursor-pointer text-sm text-muted-foreground">
                    Show the chat ({turns.length} messages)
                </summary>
                <ol className="mt-2 grid gap-1.5 text-sm">
                    {turns.map((t, i) => (
                        <li
                            key={i}
                            className={
                                t.who === 'Visitor'
                                    ? 'rounded-md bg-primary/5 px-2 py-1'
                                    : 'px-2 py-1'
                            }
                        >
                            {t.who !== '' && (
                                <span className="font-semibold">
                                    {t.who === 'Visitor' ? 'Them' : t.who}:{' '}
                                </span>
                            )}
                            {t.text}
                        </li>
                    ))}
                </ol>
            </details>
        </div>
    );
}
