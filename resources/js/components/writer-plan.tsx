export type TopicGroup = {
    group: string;
    topics: { key: string; label: string }[];
};
export type Plan = {
    every: string;
    days: string[];
    date: string;
    time: string;
};

const field = 'rounded-md border bg-background p-2 text-base';
const DAYS: [string, string][] = [
    ['mon', 'Monday'],
    ['tue', 'Tuesday'],
    ['wed', 'Wednesday'],
    ['thu', 'Thursday'],
    ['fri', 'Friday'],
    ['sat', 'Saturday'],
    ['sun', 'Sunday'],
];

/**
 * CT3: which topics the writer covers. None ticked means all of them; ticked topics take turns, the one used longest
 * ago first.
 */
export function TopicPicker({
    groups,
    value,
    onChange,
}: {
    groups: TopicGroup[];
    value: string[];
    onChange: (next: string[]) => void;
}) {
    const toggle = (key: string, on: boolean) =>
        onChange(on ? [...value, key] : value.filter((k) => k !== key));

    return (
        <fieldset className="grid gap-3">
            <legend className="mb-1 font-medium">Topics to write about</legend>
            <p className="text-muted-foreground">
                {value.length === 0
                    ? 'Nothing ticked: the writer uses every topic below.'
                    : `${value.length} ticked: the writer takes turns between them.`}{' '}
                Topics that rank places by who lives there (such as
                &quot;safest&quot; or &quot;best schools&quot;) are left out on
                purpose, under fair housing rules.
            </p>
            <div className="grid gap-4 sm:grid-cols-2">
                {groups.map((g) => (
                    <div key={g.group} className="grid gap-1">
                        <p className="font-medium">{g.group}</p>
                        {g.topics.map((t) => (
                            <label
                                key={t.key}
                                className="flex items-center gap-3 text-base"
                            >
                                <input
                                    type="checkbox"
                                    className="size-5"
                                    checked={value.includes(t.key)}
                                    onChange={(e) =>
                                        toggle(t.key, e.target.checked)
                                    }
                                />
                                {t.label}
                            </label>
                        ))}
                    </div>
                ))}
            </div>
            {value.length > 0 && (
                <div>
                    <button
                        type="button"
                        className="text-primary underline"
                        onClick={() => onChange([])}
                    >
                        Clear: use every topic
                    </button>
                </div>
            )}
        </fieldset>
    );
}

/** CT3: how often to publish, and at what time. It can only slow the writer down, never past what it has earned. */
export function SchedulePicker({
    value,
    onChange,
}: {
    value: Plan;
    onChange: (next: Plan) => void;
}) {
    const set = (patch: Partial<Plan>) => onChange({ ...value, ...patch });

    return (
        <fieldset className="grid gap-3">
            <legend className="mb-1 font-medium">How often to publish</legend>
            <div className="grid gap-3 sm:grid-cols-3">
                <label className="grid gap-1">
                    How often
                    <select
                        className={field}
                        value={value.every}
                        onChange={(e) =>
                            set({
                                every: e.target.value,
                                days:
                                    e.target.value === 'weekly'
                                        ? ['tue']
                                        : e.target.value === 'twice'
                                          ? ['tue', 'fri']
                                          : [],
                                time:
                                    e.target.value !== 'default' && !value.time
                                        ? '08:00'
                                        : value.time,
                            })
                        }
                    >
                        <option value="default">
                            As often as earned (recommended for larger
                            brokerages)
                        </option>
                        <option value="alternate">Every other day</option>
                        <option value="twice">Twice a week</option>
                        <option value="weekly">Once a week</option>
                        <option value="monthly">Once a month</option>
                    </select>
                </label>
                {value.every === 'weekly' && (
                    <label className="grid gap-1">
                        On
                        <select
                            className={field}
                            value={value.days[0] ?? 'tue'}
                            onChange={(e) => set({ days: [e.target.value] })}
                        >
                            {DAYS.map(([k, l]) => (
                                <option key={k} value={k}>
                                    {l}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                {value.every === 'twice' &&
                    [0, 1].map((i) => (
                        <label key={i} className="grid gap-1">
                            {i === 0 ? 'First day' : 'Second day'}
                            <select
                                className={field}
                                value={
                                    value.days[i] ?? (i === 0 ? 'tue' : 'fri')
                                }
                                onChange={(e) => {
                                    const days = [...value.days];
                                    days[i] = e.target.value;
                                    set({ days });
                                }}
                            >
                                {DAYS.map(([k, l]) => (
                                    <option key={k} value={k}>
                                        {l}
                                    </option>
                                ))}
                            </select>
                        </label>
                    ))}
                {value.every === 'monthly' && (
                    <label className="grid gap-1">
                        On the
                        <select
                            className={field}
                            value={value.date}
                            onChange={(e) => set({ date: e.target.value })}
                        >
                            {Array.from({ length: 28 }, (_, i) =>
                                String(i + 1),
                            ).map((d) => (
                                <option key={d} value={d}>
                                    {d}
                                </option>
                            ))}
                            <option value="last">Last day of the month</option>
                        </select>
                    </label>
                )}
                <label className="grid gap-1">
                    Goes live at
                    <select
                        className={field}
                        value={value.time}
                        onChange={(e) => set({ time: e.target.value })}
                    >
                        {value.every === 'default' && (
                            <option value="">As soon as approved</option>
                        )}
                        {Array.from({ length: 16 }, (_, i) => i + 6).map(
                            (h) => {
                                const v = `${String(h).padStart(2, '0')}:00`;
                                const label = `${h > 12 ? h - 12 : h}:00 ${h < 12 ? 'am' : 'pm'}`;

                                return (
                                    <option key={v} value={v}>
                                        {label}
                                    </option>
                                );
                            },
                        )}
                    </select>
                </label>
            </div>
            <p className="text-sm text-muted-foreground">
                The draft is written the evening before, so you can approve it
                in time. Your writer never goes faster than it has earned: 3 a
                week to start, up to 1 a day once Google indexes the posts.
            </p>
        </fieldset>
    );
}
