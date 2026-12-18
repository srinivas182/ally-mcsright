import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { type DesignCard, DesignPicker } from '@/components/design-picker';
import { confirmCredits } from '@/components/credit-consent';
import { MediaPicker, type MediaItem } from '@/components/sites/media-picker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { DomainGuide } from '@/components/domain-guide';
import { PageHeader } from '@/components/ui/page-header';
import { SocialLinksFields } from '@/components/social-links-fields';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { postJson } from '@/lib/http';

type Rules = {
    enabled: boolean;
    template: boolean;
    colours: boolean;
    sections: boolean;
    domain: boolean;
    referrals: boolean;
    approval: boolean;
};
type Site = {
    ulid: string;
    status: 'draft' | 'live' | 'review';
    referral: string | null;
    template: string;
    brand: Record<string, string | null>;
    info: Record<string, string | null> & { specialties?: string[] | null };
    url: string | null;
    pages: { ulid: string; path: string; title: string; has_draft: boolean }[];
    library: {
        type: string;
        label: string;
        hint: string;
        path: string;
        on: boolean;
    }[];
    domains: { host: string; verified: boolean }[];
    credentials: {
        licence: { state: string | null; number: string } | null;
        mls_ids: string[];
    };
    ailly: {
        name: string;
        photo: string | null;
        default_name: string;
        enabled: boolean;
    };
};
type Props = {
    available: boolean;
    brokerage_live: boolean;
    rules: Rules;
    site: Site | null;
    templates: DesignCard[];
    media: MediaItem[];
    cname_target: string;
    specialties?: { key: string; label: string }[];
};

const opts = { preserveScroll: true };
const str = (v: unknown) => (typeof v === 'string' ? v : '');

/** Settings → My website: the agent's own website on the brokerage's address, within the broker's brand kit. */
export default function MyWebsite({
    available,
    brokerage_live,
    rules,
    site,
    templates,
    media,
    cname_target,
    specialties = [],
    mls_boards = [],
}: Props & {
    mls_boards?: { name: string; status: string; status_label: string }[];
}) {
    return (
        <>
            <Head title="My website" />
            <div className="mx-auto grid w-full max-w-4xl gap-6 p-4 md:p-6">
                <PageHeader
                    title="My website"
                    description="Your own page on the brokerage website, with your listings, your story and a contact form. Leads from it come straight to you, with what they looked at."
                />
                {!available ? (
                    <p className="text-sm text-muted-foreground">
                        Your brokerage has not turned on agent websites yet.
                    </p>
                ) : site === null ? (
                    <div className="grid gap-3 rounded-lg border p-4 text-sm">
                        <p>
                            Create your website from your profile. You can
                            change everything before it goes live.
                        </p>
                        <div>
                            <Button
                                onClick={() =>
                                    router.post(
                                        '/settings/my-website',
                                        {},
                                        opts,
                                    )
                                }
                            >
                                Create my website
                            </Button>
                        </div>
                    </div>
                ) : (
                    <>
                        <MlsBoards boards={mls_boards} />
                        <Manage
                            site={site}
                            rules={rules}
                            templates={templates}
                            media={media}
                            brokerageLive={brokerage_live}
                            cnameTarget={cname_target}
                            specialties={specialties}
                        />
                    </>
                )}
            </div>
        </>
    );
}

/** IDX8: the listings on an agent's website come from the brokerage's MLS boards; nothing for the agent to set up. */
function MlsBoards({
    boards,
}: {
    boards: { name: string; status: string; status_label: string }[];
}) {
    if (boards.length === 0) {
        return null;
    }
    const live = boards.filter((b) => b.status === 'live');

    return (
        <section className="grid gap-2 rounded-lg border p-4 text-sm">
            <h2 className="text-base font-semibold">Homes on your website</h2>
            <p className="text-muted-foreground">
                {live.length > 0
                    ? 'Your website shows homes from your brokerage’s MLS boards, with the notices each MLS asks for. There is nothing for you to sign up for.'
                    : 'Your brokerage is setting up its MLS boards. Until the first one is approved, your website shows sample homes, each marked “Sample listing”.'}
            </p>
            <ul className="grid gap-1">
                {boards.map((b) => (
                    <li key={b.name} className="flex justify-between gap-3">
                        <span>{b.name}</span>
                        <span className="text-muted-foreground">
                            {b.status_label}
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Manage({
    site,
    rules,
    templates,
    media: initialMedia,
    brokerageLive,
    cnameTarget,
    specialties,
}: {
    site: Site;
    rules: Rules;
    templates: Props['templates'];
    media: MediaItem[];
    brokerageLive: boolean;
    cnameTarget: string;
    specialties: { key: string; label: string }[];
}) {
    const [media, setMedia] = useState(initialMedia);
    const form = useForm({
        name: str(site.info.name),
        tagline: str(site.info.tagline),
        bio: str(site.info.bio),
        phone: str(site.info.phone),
        email: str(site.info.email),
        areas: str(site.info.areas),
        languages: str(site.info.languages),
        photo: (site.info.photo as string | null) ?? null,
        social: (site.info.social ?? {}) as Record<string, string>,
        video: str(site.info.video),
        specialties: (site.info.specialties ?? []) as string[],
        ailly_name: site.ailly.name,
        ailly_photo: site.ailly.photo,
        template: site.template,
        brand: {
            primary: str(site.brand.primary) || '#1d4ed8',
            accent: str(site.brand.accent) || '#0f172a',
        },
    });
    const domain = useForm({ host: '' });
    const [bioBusy, setBioBusy] = useState(false);
    const [bioError, setBioError] = useState<string | null>(null);
    const writeBio = async () => {
        if (!(await confirmCredits('ai.site_assist'))) {
            return;
        }
        setBioBusy(true);
        setBioError(null);
        try {
            const res = await postJson<{ result: string; warnings: string[] }>(
                '/settings/website/ai/assist',
                {
                    action: 'bio',
                    site: site.ulid,
                    profile: {
                        name: form.data.name,
                        tagline: form.data.tagline,
                        areas: form.data.areas,
                        languages: form.data.languages,
                        bio: form.data.bio,
                    },
                },
            );
            if (res.result) {
                form.setData('bio', res.result);
            }
        } catch (e) {
            setBioError(
                e instanceof Error
                    ? e.message
                    : 'AI help is not available right now.',
            );
        } finally {
            setBioBusy(false);
        }
    };

    return (
        <>
            <section className="flex flex-wrap items-center gap-3 rounded-lg border p-4 text-sm">
                <Badge
                    variant={site.status === 'live' ? 'default' : 'secondary'}
                >
                    {site.status === 'live'
                        ? 'Live'
                        : site.status === 'review'
                          ? 'Waiting for approval'
                          : 'Draft'}
                </Badge>
                {site.url && (
                    <a
                        className="font-medium underline"
                        href={site.url}
                        target="_blank"
                        rel="noreferrer"
                    >
                        {site.url.replace('https://', '')}
                    </a>
                )}
                {!brokerageLive && (
                    <span className="text-muted-foreground">
                        Visitors see it once the brokerage website is live.
                    </span>
                )}
                <Button
                    className="ml-auto"
                    variant={site.status === 'live' ? 'outline' : 'default'}
                    onClick={() =>
                        router.post(
                            '/settings/my-website/publish',
                            { live: site.status !== 'live' },
                            opts,
                        )
                    }
                >
                    {site.status === 'live'
                        ? 'Take offline'
                        : site.status === 'review'
                          ? 'Ask again'
                          : 'Publish'}
                </Button>
            </section>

            {site.referral && <ReferralLink url={site.referral} />}
            {site.url && site.status === 'live' && (
                <BusinessCardLink url={`${site.url}/card`} />
            )}

            <form
                className="grid gap-3 rounded-lg border p-4 text-sm"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.patch('/settings/my-website', opts);
                }}
            >
                <h2 className="font-semibold">About you</h2>
                <MediaPicker
                    label="Your photo"
                    ownOnly
                    value={form.data.photo}
                    media={media}
                    site={site.ulid}
                    onChange={(v) => form.setData('photo', v)}
                    onUploaded={(m) => setMedia([m, ...media])}
                />
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input
                        aria-label="Name"
                        placeholder="Name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                    />
                    <Input
                        aria-label="Tagline"
                        placeholder="Tagline, e.g. Helping first-time buyers in South Austin"
                        value={form.data.tagline}
                        onChange={(e) =>
                            form.setData('tagline', e.target.value)
                        }
                    />
                    <Input
                        aria-label="Phone"
                        placeholder="Phone"
                        value={form.data.phone}
                        onChange={(e) => form.setData('phone', e.target.value)}
                    />
                    <Input
                        aria-label="Email"
                        type="email"
                        placeholder="Email"
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                    />
                    <Input
                        aria-label="Areas you serve"
                        placeholder="Areas you serve, separated by commas"
                        value={form.data.areas}
                        onChange={(e) => form.setData('areas', e.target.value)}
                    />
                    <Input
                        aria-label="Languages"
                        placeholder="Languages, separated by commas"
                        value={form.data.languages}
                        onChange={(e) =>
                            form.setData('languages', e.target.value)
                        }
                    />
                </div>
                <p className="text-muted-foreground">
                    Leave phone or email empty and your page shows the office's
                    instead.
                </p>
                <Textarea
                    aria-label="Your story"
                    rows={5}
                    placeholder="Your story: who you help, where, and how"
                    value={form.data.bio}
                    onChange={(e) => form.setData('bio', e.target.value)}
                />
                <div className="flex items-center gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={bioBusy}
                        onClick={writeBio}
                    >
                        {bioBusy ? 'Writing…' : 'Write my story with AI'}
                    </Button>
                    <span className="text-xs text-muted-foreground">
                        Uses AI credits; from your profile above.
                    </span>
                </div>
                {bioError && (
                    <p className="text-xs text-destructive">{bioError}</p>
                )}
                {rules.template && (
                    <div className="grid gap-2">
                        <span className="font-medium">Design</span>
                        <DesignPicker
                            designs={templates}
                            value={form.data.template}
                            onChange={(k) => form.setData('template', k)}
                        />
                    </div>
                )}
                {rules.colours && (
                    <div className="flex flex-wrap items-end gap-3">
                        {rules.colours && (
                            <>
                                <label className="grid gap-1">
                                    Color
                                    <Input
                                        type="color"
                                        value={form.data.brand.primary}
                                        onChange={(e) =>
                                            form.setData('brand', {
                                                ...form.data.brand,
                                                primary: e.target.value,
                                            })
                                        }
                                    />
                                </label>
                                <label className="grid gap-1">
                                    Accent
                                    <Input
                                        type="color"
                                        value={form.data.brand.accent}
                                        onChange={(e) =>
                                            form.setData('brand', {
                                                ...form.data.brand,
                                                accent: e.target.value,
                                            })
                                        }
                                    />
                                </label>
                            </>
                        )}
                    </div>
                )}
                <p className="text-xs text-muted-foreground">
                    Your brokerage&apos;s name, license and required notices
                    always appear on your website.
                    {site.credentials.licence
                        ? ` Your license (${site.credentials.licence.state ?? ''} ${site.credentials.licence.number}) is shown from your roster profile.`
                        : ' Add your license in your roster profile to show it.'}
                    {site.credentials.mls_ids.length > 0
                        ? ' Your listings come from MLS ID ' +
                          site.credentials.mls_ids.join(', ') +
                          '.'
                        : ' Add your MLS ID in your roster profile to show your listings.'}
                </p>
                {site.ailly.enabled && (
                    <fieldset className="grid gap-3 rounded-md border p-3">
                        <legend className="px-1 font-medium">
                            Your website assistant
                        </legend>
                        <p className="text-muted-foreground">
                            The chat on your website. Give it your own name and
                            photo (for example "Ask Jane"), or leave them empty
                            to use the brokerage's ({site.ailly.default_name}).
                        </p>
                        <Input
                            aria-label="Assistant name"
                            maxLength={30}
                            placeholder={site.ailly.default_name}
                            value={form.data.ailly_name}
                            onChange={(e) =>
                                form.setData('ailly_name', e.target.value)
                            }
                        />
                        <MediaPicker
                            label="Assistant photo"
                            ownOnly
                            value={form.data.ailly_photo}
                            media={media}
                            site={site.ulid}
                            onChange={(v) => form.setData('ailly_photo', v)}
                            onUploaded={(m) => setMedia([m, ...media])}
                        />
                    </fieldset>
                )}
                <fieldset className="grid gap-2">
                    <legend className="font-semibold">
                        What you help with
                    </legend>
                    <p className="text-muted-foreground">
                        Pick up to 6, the things you are best at. They show on
                        your page, and people can find you by them in Our
                        agents.
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {specialties.map((sp) => {
                            const on = form.data.specialties.includes(sp.key);
                            const full =
                                !on && form.data.specialties.length >= 6;

                            return (
                                <label
                                    key={sp.key}
                                    className={`cursor-pointer rounded-full border px-3 py-1.5 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring ${on ? 'border-primary bg-primary text-primary-foreground' : ''} ${full ? 'cursor-not-allowed opacity-50' : ''}`}
                                >
                                    <input
                                        type="checkbox"
                                        className="sr-only"
                                        checked={on}
                                        disabled={full}
                                        onChange={() =>
                                            form.setData(
                                                'specialties',
                                                on
                                                    ? form.data.specialties.filter(
                                                          (k) => k !== sp.key,
                                                      )
                                                    : [
                                                          ...form.data
                                                              .specialties,
                                                          sp.key,
                                                      ],
                                            )
                                        }
                                    />
                                    {sp.label}
                                </label>
                            );
                        })}
                    </div>
                </fieldset>
                <div className="grid gap-2">
                    <label htmlFor="my-video" className="font-semibold">
                        Intro video
                    </label>
                    <p className="text-muted-foreground">
                        A short hello helps people choose you. Film 30 to 60
                        seconds on your phone, put it on YouTube (it can be
                        "Unlisted") or Vimeo, and paste the link here. It plays
                        at the top of your page.
                    </p>
                    <Input
                        id="my-video"
                        inputMode="url"
                        placeholder="https://www.youtube.com/watch?v=…"
                        value={form.data.video}
                        onChange={(e) => form.setData('video', e.target.value)}
                    />
                </div>
                {Object.values(form.errors).map((m) => (
                    <p key={m} className="text-destructive">
                        {m}
                    </p>
                ))}
                <SocialLinksFields
                    value={form.data.social}
                    onChange={(social) => form.setData('social', social)}
                    hint="Shown as icons on your page. Leave them all empty and your page shows the brokerage's instead."
                    idPrefix="my-social"
                />
                <div>
                    <Button disabled={form.processing}>Save</Button>
                </div>
            </form>

            <section className="grid gap-3 rounded-lg border p-4 text-sm">
                <div>
                    <h2 className="font-semibold">Add pages to your website</h2>
                    <p className="text-muted-foreground">
                        Each page fills itself in from your profile, your MLS
                        sales and your reviews, and appears in your menu.
                        Visitors stay on your website when they search homes or
                        ask for a home value.
                    </p>
                </div>
                <ul className="grid gap-2">
                    {site.library.map((p) => (
                        <li
                            key={p.type}
                            className="flex items-start gap-3 rounded-md border p-3"
                        >
                            <Switch
                                id={`page-${p.type}`}
                                checked={p.on}
                                onCheckedChange={(on) =>
                                    router.post(
                                        '/settings/my-website/pages',
                                        { type: p.type, on },
                                        { preserveScroll: true },
                                    )
                                }
                            />
                            <label
                                htmlFor={`page-${p.type}`}
                                className="grid flex-1 gap-0.5"
                            >
                                <span className="font-medium">{p.label}</span>
                                <span className="text-muted-foreground">
                                    {p.hint}
                                </span>
                            </label>
                            {p.on && site.url && site.status === 'live' && (
                                <a
                                    className="text-primary underline"
                                    href={`${site.url}${p.path}`}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    View
                                </a>
                            )}
                        </li>
                    ))}
                </ul>
            </section>

            <section className="grid gap-2 rounded-lg border p-4 text-sm">
                <h2 className="font-semibold">Pages</h2>
                {site.pages.map((p) => (
                    <div
                        key={p.ulid}
                        className="flex flex-wrap items-center gap-2"
                    >
                        <span>{p.title}</span>
                        <code className="text-xs text-muted-foreground">
                            {p.path}
                        </code>
                        {p.has_draft && (
                            <Badge variant="outline">Unpublished changes</Badge>
                        )}
                        {rules.sections && (
                            <Button
                                asChild
                                size="sm"
                                variant="outline"
                                className="ml-auto"
                            >
                                <Link
                                    href={`/settings/website/pages/${p.ulid}/edit`}
                                >
                                    Edit page
                                </Link>
                            </Button>
                        )}
                    </div>
                ))}
                {!rules.sections && (
                    <p className="text-xs text-muted-foreground">
                        Your brokerage manages the layout of agent pages; your
                        profile above fills them in.
                    </p>
                )}
            </section>

            {rules.domain && (
                <section className="grid gap-2 rounded-lg border p-4 text-sm">
                    <h2 className="font-semibold">Your own domain</h2>
                    <DomainGuide
                        cnameTarget={cnameTarget}
                        example="www.yourname.com"
                        connected={site.domains.some((d) => d.verified)}
                    />
                    {site.domains.map((d) => (
                        <p key={d.host}>
                            <span className="font-medium">{d.host}</span>{' '}
                            <Badge
                                variant={d.verified ? 'secondary' : 'outline'}
                            >
                                {d.verified ? 'Connected' : 'Waiting for DNS'}
                            </Badge>{' '}
                            {!d.verified && (
                                <span className="text-muted-foreground">
                                    Add a CNAME record for <code>{d.host}</code>{' '}
                                    pointing to <code>{cnameTarget}</code>.
                                </span>
                            )}
                        </p>
                    ))}
                    <form
                        className="flex flex-wrap gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            domain.post('/settings/my-website/domains', {
                                ...opts,
                                onSuccess: () => domain.reset(),
                            });
                        }}
                    >
                        <Input
                            aria-label="Your domain"
                            className="max-w-xs"
                            placeholder="www.janedoehomes.com"
                            value={domain.data.host}
                            onChange={(e) =>
                                domain.setData('host', e.target.value)
                            }
                        />
                        <Button variant="outline" disabled={domain.processing}>
                            Connect domain
                        </Button>
                        {domain.errors.host && (
                            <p className="w-full text-destructive">
                                {domain.errors.host}
                            </p>
                        )}
                    </form>
                </section>
            )}
        </>
    );
}

/**
 * Dec 2026: the agent's digital business card, to show across a table (it has its own QR code), text after a showing,
 * or put in an email signature. Built from this profile, so it's always up to date.
 */
function BusinessCardLink({ url }: { url: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <section className="grid gap-2 rounded-lg border p-4 text-sm">
            <h2 className="font-semibold">Your digital business card</h2>
            <p className="text-muted-foreground">
                One page for your phone: people can call, text or email you,
                save you to their contacts, or leave their details. Show its QR
                code when you meet someone, or text the link after a showing.
            </p>
            <div className="flex flex-wrap items-center gap-2">
                <code className="rounded bg-muted px-2 py-1 text-base">
                    {url.replace('https://', '')}
                </code>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => {
                        void navigator.clipboard
                            ?.writeText(url)
                            .then(() => setCopied(true));
                    }}
                >
                    {copied ? 'Copied' : 'Copy link'}
                </Button>
                <Button size="sm" asChild>
                    <a href={url} target="_blank" rel="noreferrer">
                        Open my card
                    </a>
                </Button>
            </div>
        </section>
    );
}

/** AW1: the agent's referral link and QR code; leads from it come to them for 30 days. */
function ReferralLink({ url }: { url: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <section className="grid gap-3 rounded-lg border p-4 text-sm sm:grid-cols-[1fr_auto]">
            <div className="grid gap-2">
                <h2 className="font-semibold">Your referral link</h2>
                <p className="text-muted-foreground">
                    Share this link or QR code on your cards, signs, emails and
                    social posts. For 30 days, anyone who comes in through it
                    and gets in touch anywhere on the website comes to you.
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <code className="rounded bg-muted px-2 py-1 text-base">
                        {url}
                    </code>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            void navigator.clipboard
                                ?.writeText(url)
                                .then(() => setCopied(true));
                        }}
                    >
                        {copied ? 'Copied' : 'Copy link'}
                    </Button>
                </div>
                <p className="text-muted-foreground">
                    To send people to a particular page, add it at the end, for
                    example {url}?to=/homes
                </p>
            </div>
            <a
                href="/settings/my-website/qr.png"
                download="my-website-qr.png"
                className="grid justify-items-center gap-1"
            >
                <img
                    src="/settings/my-website/qr.png"
                    alt="QR code for your referral link"
                    width={140}
                    height={140}
                    className="rounded border bg-white p-1"
                />
                <span className="underline">Download QR code</span>
            </a>
        </section>
    );
}
