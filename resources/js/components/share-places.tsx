import { Link } from '@inertiajs/react';

export type Place = {
    key: string;
    channel: string;
    name: string;
    brokerage: boolean;
};

const NETWORK: Record<string, string> = {
    facebook: 'Facebook',
    instagram: 'Instagram',
    linkedin: 'LinkedIn',
};

/**
 * CT4: "Share new posts to": the Facebook Pages, Instagram and LinkedIn pages connected under Apps. Each new post is
 * shared with its link, a short description, hashtags and a picture in your colours.
 */
export function SharePlaces({
    places,
    value,
    onChange,
}: {
    places: Place[];
    value: string[];
    onChange: (next: string[]) => void;
}) {
    return (
        <fieldset className="grid gap-2">
            <legend className="mb-1 font-medium">Share new posts to</legend>
            {places.length === 0 && (
                <p className="text-muted-foreground">
                    No pages connected yet.{' '}
                    <Link href="/apps" className="text-primary underline">
                        Connect Facebook, Instagram or LinkedIn under Apps
                    </Link>
                    .
                </p>
            )}
            {places.map((p) => (
                <label
                    key={p.key}
                    className="flex items-center gap-3 text-base"
                >
                    <input
                        type="checkbox"
                        className="size-5"
                        checked={value.includes(p.key)}
                        onChange={(e) =>
                            onChange(
                                e.target.checked
                                    ? [...value, p.key]
                                    : value.filter((k) => k !== p.key),
                            )
                        }
                    />
                    <span>
                        {NETWORK[p.channel] ?? p.channel}: {p.name}
                        {p.brokerage ? '' : ' (your own)'}
                    </span>
                </label>
            ))}
            {places.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    Each new post is shared once it is live, with its link, a
                    short description, hashtags and a picture in your colours.
                    Instagram shows the link as text.
                </p>
            )}
        </fieldset>
    );
}
