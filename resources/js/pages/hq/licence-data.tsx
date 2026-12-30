import { Head, useForm } from '@inertiajs/react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';

type State = {
    code: string;
    name: string;
    enabled: boolean;
    records: number;
    loaded_at: string | null;
    sponsors: boolean;
    daily: boolean;
};

/** Where to get a state's list when it has no public download (Dec 2026). */
const STATE_HINTS: Record<string, string> = {
    MS: 'the Real Estate Commission has no download, only a one-by-one search on its website. Ask the commission for its licensee list as a spreadsheet (info@mrec.state.ms.us, 601-321-6970) and upload it here, or turn on ARELLO.',
};

/**
 * B3: HQ › License data. Each state's list of licensees: it checks licenses at sign-up and shows a brokerage the
 * agents licensed under it. Texas and Florida download by themselves; other states (Mississippi has no download) are uploaded here.
 */
export default function LicenceData({
    states,
    arello,
}: {
    states: State[];
    arello: boolean;
}) {
    const form = useForm<{ state: string; file: File | null }>({
        state: states.find((s) => s.enabled && !s.daily)?.code ?? 'LA',
        file: null,
    });
    const open = states.filter((s) => s.enabled);
    // B5: open states with no list here: ARELLO checks them when it's on; otherwise HQ does, by hand.
    const byHand = arello ? [] : open.filter((s) => s.records === 0);

    return (
        <>
            <Head title="License data" />
            <div className="mx-auto grid w-full max-w-4xl gap-6 p-4 md:p-6">
                <PageHeader
                    title="License data"
                    description="Each state's list of licensees. With a list here, sign-ups in that state are checked automatically and brokerages see the agents licensed under them. Without one, HQ confirms each sign-up's license by hand."
                />

                {byHand.length > 0 && (
                    <div
                        role="status"
                        className="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
                    >
                        <p className="font-medium">
                            Licenses can't be checked automatically in{' '}
                            {byHand.map((s) => s.name).join(', ')}.
                        </p>
                        <p>
                            Sign-ups there wait for HQ to confirm the license by
                            hand (HQ › Sign-ups). Upload the state's list below,
                            or turn on ARELLO in{' '}
                            <a className="underline" href="/hq/services">
                                Outside services › Agent license look-up
                            </a>
                            .
                        </p>
                        {byHand
                            .filter((s) => STATE_HINTS[s.code] !== undefined)
                            .map((s) => (
                                <p key={s.code} className="mt-2">
                                    {s.name}: {STATE_HINTS[s.code]}
                                </p>
                            ))}
                    </div>
                )}

                <form
                    className="grid gap-3 rounded-lg border p-4 text-sm md:grid-cols-[auto_1fr_auto] md:items-end"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/hq/licence-data', {
                            forceFormData: true,
                            preserveScroll: true,
                            onSuccess: () => form.reset('file'),
                        });
                    }}
                >
                    <label className="grid gap-1">
                        State
                        <select
                            className="h-9 rounded-md border bg-background px-2"
                            value={form.data.state}
                            onChange={(e) =>
                                form.setData('state', e.target.value)
                            }
                        >
                            {states.map((s) => (
                                <option key={s.code} value={s.code}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="grid gap-1">
                        The state's list (CSV or text file with a header row)
                        <input
                            type="file"
                            accept=".csv,.txt,.tsv,text/csv,text/plain"
                            onChange={(e) =>
                                form.setData(
                                    'file',
                                    e.target.files?.[0] ?? null,
                                )
                            }
                        />
                    </label>
                    <Button
                        type="submit"
                        disabled={form.processing || form.data.file === null}
                    >
                        {form.processing ? 'Loading…' : 'Upload'}
                    </Button>
                    <p className="text-muted-foreground md:col-span-3">
                        Needed columns: license number and status. Also used
                        when present: name, expiration date, license type and
                        the sponsoring broker's license number. A new upload
                        replaces that state's earlier list.
                    </p>
                    {Object.values(form.errors)[0] && (
                        <p
                            role="alert"
                            className="text-destructive md:col-span-3"
                        >
                            {Object.values(form.errors)[0]}
                        </p>
                    )}
                </form>

                <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left">
                            <tr>
                                <th className="p-2">State</th>
                                <th className="p-2">Licenses</th>
                                <th className="p-2">Loaded</th>
                                <th className="p-2">Agents under each firm</th>
                                <th className="p-2">Sign-ups checked</th>
                            </tr>
                        </thead>
                        <tbody>
                            {open.map((s) => (
                                <tr key={s.code} className="border-t">
                                    <td className="p-2 font-medium">
                                        {s.name}
                                        {s.daily && (
                                            <Badge
                                                variant="outline"
                                                className="ml-2"
                                            >
                                                Downloads daily
                                            </Badge>
                                        )}
                                    </td>
                                    <td className="p-2">
                                        {s.records.toLocaleString('en-US')}
                                    </td>
                                    <td className="p-2">
                                        {s.loaded_at
                                            ? new Date(
                                                  s.loaded_at,
                                              ).toLocaleDateString('en-US')
                                            : '—'}
                                    </td>
                                    <td className="p-2">
                                        {s.sponsors
                                            ? 'Yes'
                                            : 'Not in this list'}
                                    </td>
                                    <td className="p-2">
                                        {s.records > 0 ? (
                                            <Badge>Automatically</Badge>
                                        ) : arello ? (
                                            <Badge variant="outline">
                                                With ARELLO
                                            </Badge>
                                        ) : (
                                            <Badge variant="secondary">
                                                By HQ, by hand
                                            </Badge>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}
