export type WeekData = {
    reply_minutes: number | null;
    leads: number;
    calls: number;
    tasks_done: number;
    contacted: number;
    goal: number | null;
};

const reply = (m: number | null) =>
    m === null ? '—' : m < 60 ? `${m} min` : `${Math.round(m / 60)} h`;

/** Dec 2026: the last 7 days in four numbers an agent can act on. */
export function YourWeek({ week }: { week: WeekData }) {
    const cells: [string, string, string | null][] = [
        [
            'First reply to new leads',
            reply(week.reply_minutes),
            week.leads > 0
                ? `typical, over ${week.leads} new ${week.leads === 1 ? 'lead' : 'leads'}`
                : 'no new leads this week',
        ],
        ['Calls made', String(week.calls), null],
        ['Tasks done', String(week.tasks_done), null],
        [
            'People you talked to',
            week.goal !== null
                ? `${week.contacted} of ${week.goal}`
                : String(week.contacted),
            week.goal !== null ? 'your weekly goal' : null,
        ],
    ];

    return (
        <section aria-labelledby="your-week" className="grid gap-3">
            <h2 id="your-week" className="text-lg font-semibold">
                Your last 7 days
            </h2>
            <dl className="grid grid-cols-2 gap-3 md:grid-cols-4">
                {cells.map(([label, value, note]) => (
                    <div key={label} className="rounded-xl border p-4">
                        <dt className="text-sm text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="text-3xl font-semibold">{value}</dd>
                        {note && (
                            <dd className="text-sm text-muted-foreground">
                                {note}
                            </dd>
                        )}
                    </div>
                ))}
            </dl>
        </section>
    );
}

/** Dec 2026: each agent's last 7 days, for the broker. */
export function TeamWeek({ team }: { team: (WeekData & { name: string })[] }) {
    if (team.length === 0) {
        return null;
    }

    return (
        <section aria-labelledby="team-week" className="grid gap-3">
            <h2 id="team-week" className="text-lg font-semibold">
                Your agents' last 7 days
            </h2>
            <div className="overflow-x-auto rounded-xl border">
                <table className="w-full text-left text-base">
                    <thead className="bg-muted/50 text-sm text-muted-foreground">
                        <tr>
                            <th className="p-3 font-medium">Agent</th>
                            <th className="p-3 font-medium">
                                First reply to new leads
                            </th>
                            <th className="p-3 font-medium">Calls</th>
                            <th className="p-3 font-medium">Tasks done</th>
                            <th className="p-3 font-medium">
                                People talked to
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {team.map((a) => (
                            <tr key={a.name}>
                                <td className="p-3 font-medium">{a.name}</td>
                                <td className="p-3">
                                    {reply(a.reply_minutes)}
                                    {a.leads > 0 && (
                                        <span className="text-sm text-muted-foreground">
                                            {' '}
                                            ({a.leads} leads)
                                        </span>
                                    )}
                                </td>
                                <td className="p-3">{a.calls}</td>
                                <td className="p-3">{a.tasks_done}</td>
                                <td className="p-3">
                                    {a.goal !== null
                                        ? `${a.contacted} of ${a.goal}`
                                        : a.contacted}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
