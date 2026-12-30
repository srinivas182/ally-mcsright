import { router } from '@inertiajs/react';
import { Check, Pipette, RotateCcw, TriangleAlert } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';

export type Look = {
    primary: string;
    office: 'full' | 'accent' | 'off';
    menu: 'dark' | 'soft' | 'light';
    letters: 'modern' | 'classic' | 'friendly';
    text: 'normal' | 'large' | 'xl';
    default: string;
};

const SWATCHES = [
    '#1f4e8c',
    '#0e6e6b',
    '#8a1c3d',
    '#2f6b3a',
    '#5b3fa0',
    '#b4531a',
    '#1f2937',
    '#a87a12',
];

/** WCAG contrast of white text on a colour, to say whether buttons in it are easy to read. */
function whiteContrast(hex: string): number {
    const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255);
    const l = c.map((v) =>
        v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4,
    );
    const lum = 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2];

    return 1.05 / (lum + 0.05);
}

function Choice<T extends string>({
    label,
    hint,
    value,
    options,
    onChange,
}: {
    label: string;
    hint: string;
    value: T;
    options: [T, string][];
    onChange: (v: T) => void;
}) {
    return (
        <div className="grid gap-2 border-t pt-4 sm:grid-cols-[170px_1fr] sm:gap-5">
            <div>
                <p className="font-semibold">{label}</p>
                <p className="text-sm text-muted-foreground">{hint}</p>
            </div>
            <div
                role="radiogroup"
                aria-label={label}
                className="inline-flex flex-wrap gap-1 self-start rounded-lg bg-muted p-1"
            >
                {options.map(([v, name]) => (
                    <button
                        key={v}
                        type="button"
                        role="radio"
                        aria-checked={value === v}
                        onClick={() => onChange(v)}
                        className={`rounded-md px-4 py-2 text-sm font-semibold ${
                            value === v
                                ? 'bg-background text-foreground shadow-sm'
                                : 'text-muted-foreground hover:text-foreground'
                        }`}
                    >
                        {name}
                    </button>
                ))}
            </div>
        </div>
    );
}

/** Whether a #rrggbb colour is light enough that white letters on it are hard to read. */
function isLight(hex: string): boolean {
    const m = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex);
    if (!m) {
        return false;
    }
    const [r, g, b] = [m[1], m[2], m[3]].map((h) => {
        const c = parseInt(h, 16) / 255;

        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.4;
}

/** A small picture of the back office with the choices made so far. */
function Preview({
    look,
    lastGood,
    name,
}: {
    look: Look;
    lastGood: string;
    name?: string;
}) {
    // QA 19 and 21 Dec (Dinakar BUG-042): only a real colour code changes the preview ("blue" keeps the last good one).
    const valid = /^#[0-9a-fA-F]{6}$/.test(look.primary);
    const colour =
        look.office === 'off' ? look.default : valid ? look.primary : lastGood;
    const menuColour = look.office === 'full' ? colour : look.default;
    const menu =
        look.menu === 'dark'
            ? {
                  bg: `color-mix(in srgb, ${menuColour} 55%, black)`,
                  fg: 'rgba(255,255,255,.8)',
                  on: 'rgba(255,255,255,.16)',
                  onFg: '#fff',
              }
            : look.menu === 'soft'
              ? {
                    bg: `color-mix(in srgb, ${menuColour} 12%, white)`,
                    fg: '#3b4250',
                    on: '#fff',
                    onFg: menuColour,
                }
              : {
                    bg: '#fff',
                    fg: '#3b4250',
                    on: `color-mix(in srgb, ${menuColour} 10%, white)`,
                    onFg: menuColour,
                };
    const font =
        look.letters === 'classic'
            ? "Georgia, 'Times New Roman', serif"
            : look.letters === 'friendly'
              ? "ui-rounded, 'Nunito', system-ui, sans-serif"
              : undefined;

    return (
        <div
            className="overflow-hidden rounded-lg border"
            aria-label="Preview of your back office"
        >
            <div
                className="grid grid-cols-[130px_1fr]"
                style={{ minHeight: 170 }}
            >
                <div
                    className="grid content-start gap-1 p-3 text-xs"
                    style={{ background: menu.bg, color: menu.fg }}
                >
                    <span
                        className="mb-2 font-bold"
                        style={{
                            color: look.menu === 'dark' ? '#fff' : '#12151a',
                        }}
                    >
                        {name || 'Your brokerage'}
                    </span>
                    {['Dashboard', 'CRM', 'Transactions', 'Marketing'].map(
                        (m, i) => (
                            <span
                                key={m}
                                className="rounded px-2 py-1"
                                style={
                                    i === 1
                                        ? {
                                              background: menu.on,
                                              color: menu.onFg,
                                              fontWeight: 600,
                                          }
                                        : undefined
                                }
                            >
                                {m}
                            </span>
                        ),
                    )}
                </div>
                <div className="bg-muted/40 p-4">
                    <p
                        className="text-base font-semibold"
                        style={{ fontFamily: font }}
                    >
                        Contacts
                    </p>
                    <div className="mt-3 h-2 w-3/4 rounded bg-muted" />
                    <div className="mt-2 h-2 w-1/2 rounded bg-muted" />
                    <span
                        className="mt-4 inline-block rounded-md px-3 py-1.5 text-xs font-semibold"
                        // QA 19 Dec (Dinakar BUG-043): dark letters on a light colour, as the back office does.
                        style={{
                            background: colour,
                            color: isLight(colour) ? '#12151a' : '#fff',
                        }}
                    >
                        Add contact
                    </span>
                </div>
            </div>
        </div>
    );
}

/**
 * UX2 (owner's design, Dec 2026): Brand and colors › Back office look. One place for the brokerage's main colour,
 * how far it goes, the menu style, the letters and the text size; the whole back office follows once saved.
 */
export function BackOfficeLook({
    look: start,
    kitColour,
    name,
}: {
    look: Look;
    kitColour?: string;
    name?: string;
}) {
    const [look, setLook] = useState<Look>(start);
    const [saving, setSaving] = useState(false);
    // QA 21 Dec (Dinakar BUG-042): the last real colour code typed, for the preview while a code is half typed.
    const [lastGood, setLastGood] = useState(start.primary);
    const set = <K extends keyof Look>(k: K, v: Look[K]) => {
        if (k === 'primary' && /^#[0-9a-fA-F]{6}$/.test(String(v))) {
            setLastGood(String(v));
        }
        setLook((l) => ({ ...l, [k]: v }));
    };
    const valid = /^#[0-9a-fA-F]{6}$/.test(look.primary);
    const readable = valid && whiteContrast(look.primary) >= 4.5;
    const changed = JSON.stringify(look) !== JSON.stringify(start);

    return (
        <section
            aria-labelledby="look-title"
            className="grid gap-4 rounded-lg border p-4"
        >
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="look-title" className="text-lg font-semibold">
                        Back office look
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Set it once. Your back office, website, emails, signing
                        pages and PDFs all follow.
                    </p>
                </div>
                <Button
                    type="button"
                    disabled={!valid || saving || !changed}
                    onClick={() => {
                        setSaving(true);
                        router.post(
                            '/settings/website/look',
                            {
                                primary: look.primary,
                                office: look.office,
                                menu: look.menu,
                                letters: look.letters,
                                text: look.text,
                            },
                            {
                                preserveScroll: true,
                                // The colours are set in the page head, so the page loads again to show them.
                                onSuccess: () => window.location.reload(),
                                onFinish: () => setSaving(false),
                            },
                        );
                    }}
                >
                    <Check className="size-4" aria-hidden="true" />
                    {saving ? 'Saving…' : 'Save and use everywhere'}
                </Button>
            </div>

            <div className="grid gap-5 lg:grid-cols-[1fr_300px]">
                <div className="grid gap-4">
                    <div className="grid gap-2 sm:grid-cols-[170px_1fr] sm:gap-5">
                        <div>
                            <p className="font-semibold">
                                Back office and website color
                            </p>
                            <p className="text-sm text-muted-foreground">
                                Buttons, links and highlights. Also your
                                website's main color.
                            </p>
                        </div>
                        <div className="grid gap-3">
                            <div className="flex flex-wrap gap-2">
                                {SWATCHES.map((c) => (
                                    <button
                                        key={c}
                                        type="button"
                                        aria-label={`Use ${c}`}
                                        aria-pressed={
                                            look.primary.toLowerCase() === c
                                        }
                                        onClick={() => set('primary', c)}
                                        className={`size-9 rounded-full ring-offset-2 ring-offset-background ${look.primary.toLowerCase() === c ? 'ring-2 ring-foreground' : ''}`}
                                        style={{ background: c }}
                                    />
                                ))}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <label className="flex h-10 items-center gap-2 rounded-md border px-3">
                                    <span
                                        className="size-4 rounded"
                                        style={{
                                            background: valid
                                                ? look.primary
                                                : 'transparent',
                                        }}
                                        aria-hidden="true"
                                    />
                                    <span className="sr-only">Color code</span>
                                    <input
                                        value={look.primary}
                                        onChange={(e) =>
                                            set(
                                                'primary',
                                                e.target.value.trim(),
                                            )
                                        }
                                        className="w-24 bg-transparent text-sm outline-none"
                                        maxLength={7}
                                    />
                                </label>
                                {kitColour && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            setLastGood(kitColour);
                                            setLook((l) => ({
                                                ...l,
                                                primary: kitColour,
                                                office:
                                                    l.office === 'off'
                                                        ? 'full'
                                                        : l.office,
                                            }));
                                        }}
                                    >
                                        <Pipette
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        Use my brand kit color
                                    </Button>
                                )}
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        // QA 19 and 21 Dec (Dinakar BUG-054, BUG-056): the default look switches the brand colour
                                        // off in the back office and puts back the saved colour, so an unsaved code typed before
                                        // never reaches the brand kit or the website.
                                        {
                                            setLastGood(start.primary);
                                            setLook((l) => ({
                                                ...l,
                                                primary: start.primary,
                                                office: 'off',
                                                menu: 'dark',
                                            }));
                                        }}
                                >
                                    <RotateCcw
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Go back to the RightAlly default
                                </Button>
                            </div>
                            {look.office === 'off' && valid ? (
                                <p className="text-sm text-muted-foreground">
                                    Your back office uses RightAlly&rsquo;s
                                    colors. {look.primary} stays your brand
                                    color for your website, emails and PDFs.
                                </p>
                            ) : valid ? (
                                readable ? (
                                    <p className="flex items-center gap-1.5 text-sm text-emerald-700 dark:text-emerald-400">
                                        <Check
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        Easy to read: white text on this color
                                        passes the readability check.
                                    </p>
                                ) : (
                                    <p className="flex items-center gap-1.5 text-sm text-amber-700 dark:text-amber-400">
                                        <TriangleAlert
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        This color is light. We darken it a
                                        little on buttons so text stays easy to
                                        read.
                                    </p>
                                )
                            ) : (
                                <p className="text-sm text-destructive">
                                    Type a color code like #1f4e8c.
                                </p>
                            )}
                        </div>
                    </div>
                    <Choice
                        label="Where the color goes"
                        hint="The whole back office, or buttons only."
                        value={look.office}
                        options={[
                            ['full', 'Everywhere'],
                            ['accent', 'Buttons only'],
                            ['off', "RightAlly's colors"],
                        ]}
                        onChange={(v) => set('office', v)}
                    />
                    <Choice
                        label="Menu style"
                        hint="How the left menu looks."
                        value={look.menu}
                        options={[
                            ['dark', 'Dark color'],
                            ['soft', 'Soft color'],
                            ['light', 'Light'],
                        ]}
                        onChange={(v) => set('menu', v)}
                    />
                    <Choice
                        label="Letter style"
                        hint="The typeface for headings."
                        value={look.letters}
                        options={[
                            ['modern', 'Modern'],
                            ['classic', 'Classic'],
                            ['friendly', 'Friendly'],
                        ]}
                        onChange={(v) => set('letters', v)}
                    />
                    <Choice
                        label="Text size"
                        hint="For everyone. Each person can still pick their own."
                        value={look.text}
                        options={[
                            ['normal', 'Normal'],
                            ['large', 'Large'],
                            ['xl', 'Extra large'],
                        ]}
                        onChange={(v) => set('text', v)}
                    />
                </div>
                <div className="grid content-start gap-2">
                    <p className="text-sm font-semibold text-muted-foreground">
                        Live preview
                    </p>
                    <Preview look={look} lastGood={lastGood} name={name} />
                    {typeof document !== 'undefined' &&
                        document.documentElement.classList.contains('dark') &&
                        look.menu !== 'dark' && (
                            // QA 19 Dec (Dinakar BUG-044): why the saved menu looks darker than this.
                            <p className="text-xs text-muted-foreground">
                                Your screen is in dark mode, so the menu shows
                                in a dark shade of your colour. People using
                                light mode see it as in this preview.
                            </p>
                        )}
                </div>
            </div>
        </section>
    );
}
