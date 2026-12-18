import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Camera, Check, Upload } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { SpeakButton } from '@/components/ai/speak-button';
import { Button } from '@/components/ui/button';
import { HelpTip } from '@/components/ui/help-tip';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Item = { key: string; label: string; done: boolean; optional?: boolean };
type Details = {
    title: string;
    phone: string;
    bio: string;
    areas: string;
    instagram: string;
    booking_url: string;
};

/**
 * Broker feedback (Dec 2026): a complete profile in about five minutes. Photo (upload or camera), a few details, and a
 * bio written by AI from three answers the person can speak or type. Each part saves on its own.
 */
export default function FinishProfile({
    percent,
    items,
    photo,
    details,
    name,
    studio,
    photoTool,
}: {
    percent: number;
    items: Item[];
    photo: string | null;
    details: Details;
    name: string;
    studio: { key: string; url: string }[];
    photoTool: boolean;
}) {
    const first = name.split(' ')[0] ?? name;
    const isOwner =
        (usePage().props as { auth?: { user?: { kind?: string } } }).auth?.user
            ?.kind === 'owner';

    return (
        <>
            <Head title="Finish your profile" />
            <div className="mx-auto grid w-full max-w-3xl gap-6 p-4 text-base md:p-6">
                <PageHeader
                    title="Finish your profile"
                    description="About five minutes. Your photo and details go on your designs, your email signature and your website, so clients see a professional you everywhere."
                />
                <div className="grid gap-2">
                    <div className="flex items-center justify-between text-sm">
                        <span className="font-medium">{percent}% done</span>
                        <span className="text-muted-foreground">
                            {items.filter((i) => !i.done && !i.optional).length}{' '}
                            left
                        </span>
                    </div>
                    <div
                        className="h-3 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        aria-valuenow={percent}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-label="Profile complete"
                    >
                        <div
                            className="h-full bg-emerald-600 transition-all"
                            style={{ width: `${percent}%` }}
                        />
                    </div>
                    <ul className="flex flex-wrap gap-2 text-sm">
                        {items.map((i) => (
                            <li
                                key={i.key}
                                className={`flex items-center gap-1 rounded-full border px-2 py-0.5 ${i.done ? 'border-emerald-300 text-emerald-800 dark:text-emerald-300' : 'text-muted-foreground'}`}
                            >
                                {i.done && (
                                    <Check
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                )}
                                {i.label}
                            </li>
                        ))}
                    </ul>
                </div>
                <PhotoStep
                    photo={photo}
                    studio={studio}
                    photoTool={photoTool}
                />
                <DetailsStep details={details} />
                <BioStep bio={details.bio} first={first} />
                {/* QA 16 Dec (Dinakar FB-5): the brokerage's logo and colours are part of getting set up. */}
                {isOwner && (
                    <section className="grid gap-2 rounded-lg border p-4 text-sm">
                        <h2 className="text-lg font-medium">
                            Your brokerage's logo and colors
                        </h2>
                        <p className="text-muted-foreground">
                            Set once in the brand kit and used on your website,
                            sign-in page, emails, business cards and designs.
                        </p>
                        <div>
                            <Button asChild variant="outline">
                                <a href="/studio/brand">Open the brand kit</a>
                            </Button>
                        </div>
                    </section>
                )}
                {percent >= 100 && (
                    <p className="rounded-md bg-emerald-50 p-3 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100">
                        All done, {first}. Your profile is complete. Change
                        anything above at any time: it updates your email
                        signature
                        {isOwner ? '' : ', your page on the website'} and your
                        business card. You can always come back here from
                        Settings › Profile.
                    </p>
                )}
            </div>
        </>
    );
}

function Step({
    n,
    title,
    help,
    children,
}: {
    n: number;
    title: string;
    help: string;
    children: React.ReactNode;
}) {
    return (
        <section className="grid gap-3 rounded-lg border p-4">
            <h2 className="flex items-center gap-2 text-lg font-medium">
                <span className="flex size-7 items-center justify-center rounded-full bg-muted text-sm">
                    {n}
                </span>
                {title}
                <HelpTip label={title}>{help}</HelpTip>
            </h2>
            {children}
        </section>
    );
}

const BACKDROP: Record<string, string> = {
    grey: 'Soft grey',
    white: 'Bright white',
    warm: 'Warm studio',
    navy: 'Navy studio',
    brand: 'Your brand color',
};

function PhotoStep({
    photo,
    studio,
    photoTool,
}: {
    photo: string | null;
    studio: { key: string; url: string }[];
    photoTool: boolean;
}) {
    const form = useForm<{ photo: File | null }>({ photo: null });
    const [preview, setPreview] = useState<string | null>(null);
    const [camera, setCamera] = useState(false);
    const [cameraError, setCameraError] = useState<string | null>(null);
    const video = useRef<HTMLVideoElement>(null);
    const stream = useRef<MediaStream | null>(null);

    const stop = () => {
        stream.current?.getTracks().forEach((t) => t.stop());
        stream.current = null;
        setCamera(false);
    };
    useEffect(() => stop, []);

    const pick = (file: File | null) => {
        form.setData('photo', file);
        setPreview(file ? URL.createObjectURL(file) : null);
    };
    const openCamera = async () => {
        setCameraError(null);
        try {
            stream.current = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: 1280, height: 1280 },
            });
            setCamera(true);
            requestAnimationFrame(() => {
                if (video.current && stream.current) {
                    video.current.srcObject = stream.current;
                    void video.current.play();
                }
            });
        } catch {
            setCameraError(
                'Allow the camera for this site, or upload a photo instead.',
            );
        }
    };
    const snap = () => {
        const v = video.current;
        if (!v) {
            return;
        }
        const size = Math.min(v.videoWidth, v.videoHeight);
        const canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        canvas
            .getContext('2d')
            ?.drawImage(
                v,
                (v.videoWidth - size) / 2,
                (v.videoHeight - size) / 2,
                size,
                size,
                0,
                0,
                size,
                size,
            );
        canvas.toBlob(
            (b) => {
                if (b) {
                    pick(new File([b], 'photo.jpg', { type: 'image/jpeg' }));
                }
                stop();
            },
            'image/jpeg',
            0.92,
        );
    };

    return (
        <Step
            n={1}
            title="Your photo"
            help="A clear photo of you, looking at the camera, with your face and shoulders. It goes on your designs, email signature and website. Where the photo tool is set up, we clean up the background for you."
        >
            <div className="flex flex-wrap items-start gap-4">
                <div className="flex size-32 items-center justify-center overflow-hidden rounded-full border bg-muted">
                    {camera ? (
                        <video
                            ref={video}
                            className="size-full object-cover"
                            playsInline
                            muted
                        />
                    ) : preview || photo ? (
                        <img
                            src={preview ?? photo ?? ''}
                            alt="You, as clients will see you"
                            className="size-full object-cover"
                        />
                    ) : (
                        <Camera
                            className="size-8 text-muted-foreground"
                            aria-hidden="true"
                        />
                    )}
                </div>
                <div className="grid gap-2">
                    <div className="flex flex-wrap gap-2">
                        {camera ? (
                            <>
                                <Button type="button" onClick={snap}>
                                    Take the photo
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={stop}
                                >
                                    Cancel
                                </Button>
                            </>
                        ) : (
                            <>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => void openCamera()}
                                >
                                    <Camera aria-hidden="true" /> Take one now
                                </Button>
                                <label className="inline-flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted">
                                    <Upload
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Upload a photo
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        className="sr-only"
                                        onChange={(e) =>
                                            pick(e.target.files?.[0] ?? null)
                                        }
                                    />
                                </label>
                            </>
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Tip: face a window for soft light, plain wall behind
                        you, and smile.
                    </p>
                    {(cameraError || form.errors.photo) && (
                        <p className="text-sm text-destructive" role="alert">
                            {cameraError ?? form.errors.photo}
                        </p>
                    )}
                    {photo && !form.data.photo && !photoTool && (
                        <p className="text-sm text-muted-foreground">
                            Your photo is saved. Studio versions of it appear
                            here once RightAlly switches on the photo tool.
                        </p>
                    )}
                    {form.data.photo && (
                        <div>
                            <Button
                                type="button"
                                disabled={form.processing}
                                onClick={() =>
                                    form.post('/profile/finish', {
                                        forceFormData: true,
                                        preserveScroll: true,
                                        onSuccess: () => pick(null),
                                    })
                                }
                            >
                                Use this photo
                            </Button>
                        </div>
                    )}
                </div>
            </div>
            {studio.length > 0 && !form.data.photo && (
                <div className="grid gap-2">
                    <h3 className="font-medium">
                        Pick your professional photo
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        The same photo of you on studio backgrounds. Only the
                        background changes, never your face. Tap one to use it
                        everywhere.
                    </p>
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        {studio.map((o) => (
                            <button
                                key={o.key}
                                type="button"
                                className={`grid gap-1 rounded-lg border p-2 text-sm hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none ${photo === o.url ? 'border-emerald-600 ring-2 ring-emerald-600' : ''}`}
                                aria-pressed={photo === o.url}
                                onClick={() =>
                                    router.post(
                                        '/profile/finish/headshot',
                                        { choice: o.key },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <img
                                    src={o.url}
                                    alt={`On a ${BACKDROP[o.key] ?? o.key} background`}
                                    className="aspect-square w-full rounded object-cover"
                                />
                                <span>
                                    {photo === o.url ? '✓ ' : ''}
                                    {BACKDROP[o.key] ?? o.key}
                                </span>
                            </button>
                        ))}
                    </div>
                    <div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                router.post(
                                    '/profile/finish/headshot',
                                    { choice: 'original' },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Keep my original photo
                        </Button>
                    </div>
                </div>
            )}
        </Step>
    );
}

function DetailsStep({ details }: { details: Details }) {
    const form = useForm({
        title: details.title,
        phone: details.phone,
        areas: details.areas,
        instagram: details.instagram,
        booking_url: details.booking_url,
    });
    const fields: [keyof typeof form.data, string, string, string][] = [
        [
            'title',
            'Your title',
            'Buyer and Seller Specialist',
            'A few words under your name on designs and your signature.',
        ],
        [
            'phone',
            'Your phone',
            '(713) 555-0142',
            'Your own number, for your page, email signature and business card. The office phone on the brokerage website is set in Website builder.',
        ],
        [
            'areas',
            'The areas you serve',
            'Katy, Cypress, West Houston',
            'Towns or neighborhoods, separated by commas. They go on your website and help the AI write about you.',
        ],
        [
            'instagram',
            'Your Instagram',
            '@janesells',
            'We add it to your Instagram posts so people can find and tag you.',
        ],
        [
            'booking_url',
            'Meeting link (optional)',
            'https://calendly.com/jane',
            'Your Calendly or Google booking page. Adds a "Book a time" button to your email signature.',
        ],
    ];

    return (
        <Step
            n={2}
            title="A few details"
            help="These go on your designs, your email signature and your website."
        >
            <form
                className="grid gap-3 sm:grid-cols-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/profile/finish', { preserveScroll: true });
                }}
            >
                {fields.map(([k, label, placeholder, help]) => (
                    <label key={k} className="grid gap-1">
                        <span className="flex items-center gap-1">
                            {label}
                            <HelpTip label={label}>{help}</HelpTip>
                        </span>
                        <Input
                            value={form.data[k]}
                            placeholder={placeholder}
                            onChange={(e) => form.setData(k, e.target.value)}
                        />
                    </label>
                ))}
                {Object.entries(form.errors).map(([k, m]) => (
                    <p
                        key={k}
                        className="text-sm text-destructive sm:col-span-2"
                        role="alert"
                    >
                        {m}
                    </p>
                ))}
                <div className="sm:col-span-2">
                    <Button disabled={form.processing}>Save details</Button>
                </div>
            </form>
        </Step>
    );
}

function BioStep({ bio, first }: { bio: string; first: string }) {
    const [answers, setAnswers] = useState({
        years: '',
        areas: '',
        different: '',
    });
    const [draft, setDraft] = useState(bio);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const questions: [keyof typeof answers, string, string][] = [
        ['years', 'How long have you been in real estate?', 'Since 2015'],
        [
            'areas',
            'Where do you help people buy and sell?',
            'Katy and West Houston',
        ],
        [
            'different',
            'What do clients love about working with you?',
            'I answer fast and I negotiate hard for first-time buyers',
        ],
    ];
    const write = async () => {
        setBusy(true);
        setError(null);
        try {
            const token = decodeURIComponent(
                document.cookie
                    .split('; ')
                    .find((c) => c.startsWith('XSRF-TOKEN='))
                    ?.split('=')[1] ?? '',
            );
            const r = await fetch('/profile/finish/bio', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': token,
                },
                body: JSON.stringify(answers),
            });
            const j = (await r.json()) as {
                bio?: string;
                message?: string;
            };
            if (r.ok && j.bio) {
                setDraft(j.bio);
            } else {
                setError(j.message ?? 'Answer at least one question first.');
            }
        } catch {
            setError('That did not work. Try again, or write it yourself.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <Step
            n={3}
            title="Your bio"
            help="A short introduction for your website and Ally Studio designs. Answer three questions by tapping the mic or typing, and we write it for you. You can change any word before you keep it."
        >
            <div className="grid gap-3">
                {questions.map(([k, q, placeholder]) => (
                    <label key={k} className="grid gap-1">
                        {q}
                        <div className="flex flex-wrap items-center gap-2">
                            <Input
                                className="min-w-0 flex-1"
                                value={answers[k]}
                                placeholder={placeholder}
                                onChange={(e) =>
                                    setAnswers({
                                        ...answers,
                                        [k]: e.target.value,
                                    })
                                }
                            />
                            <SpeakButton
                                label="Speak"
                                onText={(t) =>
                                    setAnswers((a) => ({
                                        ...a,
                                        [k]: (a[k] + ' ' + t).trim(),
                                    }))
                                }
                            />
                        </div>
                    </label>
                ))}
                <div>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        onClick={() => void write()}
                    >
                        {busy ? 'Writing…' : `Write my bio, ${first}`}
                    </Button>
                </div>
                {error && (
                    <p className="text-sm text-destructive" role="alert">
                        {error}
                    </p>
                )}
                <label className="grid gap-1">
                    Your bio (change anything you like)
                    <textarea
                        rows={6}
                        className="w-full rounded-md border bg-background p-3 text-base"
                        value={draft}
                        onChange={(e) => setDraft(e.target.value)}
                    />
                </label>
                <div>
                    <Button
                        type="button"
                        disabled={draft.trim() === ''}
                        onClick={() =>
                            router.post(
                                '/profile/finish',
                                { bio: draft },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Keep this bio
                    </Button>
                </div>
            </div>
        </Step>
    );
}
