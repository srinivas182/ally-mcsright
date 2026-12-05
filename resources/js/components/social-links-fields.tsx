import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** The networks, in the order the icons show on the website (Modules\Sites\Content\SocialLinks::NETWORKS). */
const NETWORKS: { key: string; label: string; example: string }[] = [
    { key: 'facebook', label: 'Facebook', example: 'facebook.com/yourpage' },
    { key: 'instagram', label: 'Instagram', example: '@yourname' },
    { key: 'linkedin', label: 'LinkedIn', example: 'linkedin.com/in/yourname' },
    { key: 'youtube', label: 'YouTube', example: 'youtube.com/@yourchannel' },
    { key: 'tiktok', label: 'TikTok', example: '@yourname' },
    { key: 'x', label: 'X (Twitter)', example: '@yourname' },
    {
        key: 'zillow',
        label: 'Zillow profile',
        example: 'zillow.com/profile/yourname',
    },
    {
        key: 'realtor',
        label: 'Realtor.com profile',
        example: 'realtor.com/realestateagents/…',
    },
    { key: 'google', label: 'Google reviews', example: 'g.page/yourbusiness' },
];

/**
 * Social media links (owner's request, Dec 2026): one box per network, shown as icons on the website. A link, a link
 * without "https://", or an @name all work; anything that isn't that network's own site is left off.
 */
export function SocialLinksFields({
    value,
    onChange,
    hint,
    idPrefix = 'social',
}: {
    value: Record<string, string>;
    onChange: (next: Record<string, string>) => void;
    hint: string;
    idPrefix?: string;
}) {
    return (
        <fieldset className="grid gap-3">
            <legend className="font-semibold">Social media</legend>
            <p className="text-muted-foreground">{hint}</p>
            <div className="grid gap-3 sm:grid-cols-2">
                {NETWORKS.map((n) => (
                    <div key={n.key} className="grid gap-1">
                        <Label htmlFor={`${idPrefix}-${n.key}`}>
                            {n.label}
                        </Label>
                        <Input
                            id={`${idPrefix}-${n.key}`}
                            placeholder={n.example}
                            value={value[n.key] ?? ''}
                            autoComplete="off"
                            onChange={(e) =>
                                onChange({ ...value, [n.key]: e.target.value })
                            }
                        />
                    </div>
                ))}
            </div>
        </fieldset>
    );
}
