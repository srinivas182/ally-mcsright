<?php

declare(strict_types=1);

namespace Modules\Ads\Studio;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Connect\AppRegistry;
use Modules\Core\Access\Can;
use Modules\Core\Agents\AgentCredentials;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Branding\BrandGuideApproved;
use Modules\Core\Connect\AppCatalog;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Sites\Models\Site;
use Throwable;

/**
 * Brand kits (specs/grow/13, SA1a): the brokerage's (logo, colours, fonts, disclaimer, brand lock) and each agent's
 * (headshot with the background removed, name, title, licence line, phone, tagline, handles, languages). Every
 * design, video and caption uses the merged kit. Images are re-encoded on upload (no hidden data kept) and stored
 * publicly, because they appear in public posts.
 */
final class BrandKits
{
    /** @return array<string, string> the style library (specs/grow/13, SA1d): key => name */
    public static function collections(): array
    {
        return Styles::names();
    }

    public const FONTS = ['Playfair Display', 'Cormorant Garamond', 'Libre Baskerville', 'DM Serif Display', 'Inter', 'Montserrat', 'DM Sans', 'Lato'];

    public const LANGUAGES = ['en' => 'English', 'es' => 'Spanish'];

    public const DEFAULT_COLORS = ['primary' => '#111111', 'accent' => '#C9A227', 'ink' => '#111111', 'paper' => '#FFFFFF'];

    public const DETAILS = ['display_name' => 60, 'title' => 60, 'licence_line' => 120, 'phone' => 30, 'email' => 120, 'tagline' => 120, 'instagram' => 60, 'facebook' => 120,
        'linkedin' => 120, 'disclaimer' => 300, 'video_bumpers' => 3, 'booking_url' => 300, 'bio' => 1500, 'areas' => 200]; // MK3: "yes" = brand intro and outro on videos; Dec 2026: a meeting link for "Book a time"

    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * The kit a design uses for this person: the brokerage's, with the person's own on top (unless locked).
     *
     * @return array{collection: string, colors: array<string, string>, fonts: array{heading: string, body: string}, logo: string|null, logo_dark: string|null,
     *     headshot: string|null, cutout: string|null, details: array<string, string>, languages: list<string>, brokerage: string, locked: bool, finish: string|null,
     *     favorites: list<string>, allowed: list<string>}
     */
    public function forUser(User $user): array
    {
        $b = $this->row(null);
        $a = $this->row($user->id);
        $locked = (bool) ($b->brand_lock ?? false);
        $pick = fn (string $col) => $this->json($locked ? null : ($a->{$col} ?? null)) ?? $this->json($b->{$col} ?? null);
        // QA 28 Dec (N007): no phone of their own yet? Start with the office phone typed at sign-up, so it is typed once.
        $phone = (string) ($user->getAttribute('phone') ?? '');
        if ($phone === '') {
            $office = Site::query()->where('kind', 'brokerage')->first();
            $phone = (string) ($office?->info['phone'] ?? '');
        }
        $details = array_merge(['display_name' => trim($user->first_name.' '.$user->last_name), 'phone' => $phone,
            'email' => (string) $user->email, 'licence_line' => self::licenceLine($user)], array_filter($this->json($b->details ?? null) ?? []), array_filter($this->json($a->details ?? null) ?? []));

        // Locked: agents use the brokerage's style, or one of the styles the brokerage allows.
        $allowed = $locked ? array_values(array_filter(array_unique(array_map(fn (string $k): string => Styles::key($k), array_filter(array_map('strval', (array) ($this->json($b->styles ?? null) ?? [])), fn (string $k): bool => Styles::known($k)))))) : array_keys(Styles::ALL);
        $mine = $a->collection ?? null;
        $myFinish = $a->finish ?? null;
        $firmFinish = $b->finish ?? null;
        $style = $locked ? ($allowed !== [] && is_string($mine) && in_array(Styles::key($mine), $allowed, true) ? $mine : ($b->collection ?? null)) : ($mine ?? $b->collection ?? null);
        $favorites = array_values(array_unique(array_filter(array_map(fn (string $k): string => Styles::key($k), array_map('strval', (array) ($this->json($a->favorites ?? null) ?? []))),
            fn (string $k): bool => ! $locked || $allowed === [] || in_array($k, $allowed, true))));

        return [
            'collection' => Styles::key(is_string($style) ? $style : null),
            'finish' => ! $locked && is_string($myFinish) ? $myFinish : (is_string($firmFinish) ? $firmFinish : null),
            'favorites' => $favorites,
            'allowed' => $allowed === [] ? [Styles::key($b->collection ?? null)] : $allowed,
            'colors' => array_merge(self::DEFAULT_COLORS, (array) ($pick('colors') ?? [])),
            'fonts' => array_merge(['heading' => 'Playfair Display', 'body' => 'Inter'], (array) ($pick('fonts') ?? [])),
            'logo' => $this->url($b->logo_path ?? null), 'logo_dark' => $this->url($b->logo_dark_path ?? null),
            'headshot' => $this->url($a->headshot_path ?? null), 'cutout' => $this->url($a->cutout_path ?? null),
            'details' => array_map('strval', $details),
            'languages' => array_values((array) ($this->json($a->languages ?? null) ?? $this->json($b->languages ?? null) ?? ['en'])),
            'brokerage' => (string) $this->tenants->current()->name,
            'locked' => $locked,
        ];
    }

    /**
     * QA 16 Dec (Deeksha B022, B024): the website builder's brand and accent colours are the brokerage brand kit's too,
     * so the website, designs, email signature and business card use one set.
     *
     * @param  array<string, string>  $colors  primary and/or accent, "#rrggbb"
     */
    public function useWebsiteColors(array $colors): void
    {
        $colors = array_filter(array_intersect_key($colors, ['primary' => 1, 'accent' => 1]), fn (string $c): bool => preg_match('/^#[0-9a-fA-F]{6}$/', $c) === 1);
        if ($colors === []) {
            return;
        }
        $row = $this->row(null);
        $merged = array_merge($this->json($row->colors ?? null) ?? self::DEFAULT_COLORS, $colors);
        $db = DB::connection(Connections::cell())->table('studio_brand_kits');
        $row !== null ? (clone $db)->where('tenant_id', $this->tenants->id())->whereNull('user_id')->update(['colors' => json_encode($merged), 'updated_at' => now()])
            : $db->insert(['tenant_id' => $this->tenants->id(), 'user_id' => null, 'colors' => json_encode($merged), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A title that suggests running the brokerage (not allowed for sales agents in advertising). */
    public static function titleImpliesBrokerage(string $title): bool
    {
        return preg_match('/\b(owner|co-?owner|ceo|coo|cfo|president|vice president|founder|principal|managing broker|designated broker|broker of record|broker\/owner|partner)\b/i', $title) === 1;
    }

    /**
     * Owner feedback (Dec 2026, "why ask again?"): the license line filled in from the license we already have: the
     * agent's own, or for the owner the brokerage's broker license. "TX License #0654321".
     */
    public static function licenceLine(User $user): string
    {
        try {
            $lic = app(AgentCredentials::class)->licence((int) $user->id);
            if ($lic === null && $user->isKind(UserKind::Owner) && class_exists(BrokerageLicences::class)) {
                $all = app(BrokerageLicences::class)->all();
                $lic = $all === [] ? null : ['state' => (string) $all[0]['state'], 'number' => (string) $all[0]['number']];
            }
        } catch (Throwable) {
            return '';
        }

        return $lic === null ? '' : trim(($lic['state'] ?? '').' License #'.$lic['number']);
    }

    /**
     * The brokerage's own kit, as saved (for the owner's form).
     *
     * @return array{collection: string|null, finish: string|null, styles: list<string>, colors: array<string, string>, fonts: array<string, string>, details: array<string, string>, logo: string|null, logo_dark: string|null, brand_lock: bool}
     */
    public function brokerage(): array
    {
        $b = $this->row(null);

        return ['collection' => $b->collection ?? null, 'finish' => $b->finish ?? null, 'styles' => array_values(array_map('strval', (array) ($this->json($b->styles ?? null) ?? []))),
            'colors' => (array) ($this->json($b->colors ?? null) ?? []), 'fonts' => (array) ($this->json($b->fonts ?? null) ?? []),
            'details' => array_map('strval', (array) ($this->json($b->details ?? null) ?? [])), 'logo' => $this->url($b->logo_path ?? null),
            'logo_dark' => $this->url($b->logo_dark_path ?? null), 'brand_lock' => (bool) ($b->brand_lock ?? false)];
    }

    /**
     * What is still missing for great designs (shown as a checklist).
     *
     * @return list<string>
     */
    public function missing(User $user): array
    {
        $k = $this->forUser($user);

        return array_values(array_filter([
            $k['headshot'] === null ? 'Your headshot' : null,
            $k['logo'] === null ? 'The brokerage logo'.(Can::manage($user, 'marketing.manage') ? '' : ' (your broker adds it)') : null,
            ($k['details']['licence_line'] ?? '') === '' ? 'Your license line' : null,
            ($k['details']['phone'] ?? '') === '' ? 'Your phone number' : null,
        ]));
    }

    /**
     * Saves a kit: the person's own ($for = them), or the brokerage's ($for = null, owners only).
     *
     * @param  array<string, mixed>  $in  collection, colors[], fonts[], details[], languages[], brand_lock
     * @param  array<string, UploadedFile|null>  $files  headshot, logo, logo_dark
     */
    public function save(User $by, ?User $for, array $in, array $files): void
    {
        if ($for === null) {
            abort_unless($by->kind === UserKind::Owner, 403);
        } else {
            abort_unless($for->id === $by->id, 403);
        }
        // Advertising rules (Dec 2026; Texas Rule 535.155(d)(4) and similar elsewhere): a sales agent's title can't suggest
        // they run the brokerage. Their designs and email signature are advertising.
        if ($for !== null && $for->isKind(UserKind::Agent) && self::titleImpliesBrokerage((string) ($in['details']['title'] ?? ''))) {
            throw ValidationException::withMessages(['details.title' => 'An agent\'s title can\'t suggest they run the brokerage (owner, CEO, president, managing broker and the like). State advertising rules count your designs and email signature as ads.']);
        }
        $booking = trim((string) ($in['details']['booking_url'] ?? ''));
        if ($booking !== '' && preg_match('#^https://[^\s]+$#i', $booking) !== 1) {
            throw ValidationException::withMessages(['details.booking_url' => 'Paste the full meeting link, starting with https://']);
        }
        $row = $this->row($for?->id);
        $locked = $for !== null && (bool) ($this->row(null)->brand_lock ?? false);
        // QA 19 Dec (Lakshmi B087, B104): a form saves only the details it shows. The brand kit has no bio or areas
        // boxes, so saving it kept wiping them; details a form did not send now stay as they were.
        $sent = (array) ($in['details'] ?? []);
        $details = array_diff_key((array) json_decode((string) ($row->details ?? ''), true), $sent) + $this->details($sent);
        $values = ['details' => json_encode(array_intersect_key($details, self::DETAILS)), 'languages' => json_encode(array_values(array_intersect(array_keys(self::LANGUAGES),
            array_map('strval', (array) ($in['languages'] ?? ['en'])))) ?: ['en'])];
        if (! $locked) {
            $chosen = (string) ($in['collection'] ?? '');
            $values += ['collection' => Styles::known($chosen) ? Styles::key($chosen) : null,
                'finish' => isset(Styles::FINISHES[$in['finish'] ?? '']) ? (string) $in['finish'] : null,
                'colors' => json_encode($this->colors((array) ($in['colors'] ?? []))) ?: null, 'fonts' => json_encode($this->fonts((array) ($in['fonts'] ?? []))) ?: null];
        }
        if ($for === null) {
            $values['brand_lock'] = (bool) ($in['brand_lock'] ?? false);
            $values['styles'] = json_encode(array_values(array_intersect(array_keys(Styles::ALL), array_map(fn (string $k): string => Styles::key($k), array_filter(array_map('strval', (array) ($in['styles'] ?? [])), fn (string $k): bool => Styles::known($k))))));
        } elseif (array_key_exists('favorites', $in)) {
            $values['favorites'] = json_encode(array_slice(array_values(array_intersect(array_keys(Styles::ALL), array_map(fn (string $k): string => Styles::key($k), array_filter(array_map('strval', (array) $in['favorites']), fn (string $k): bool => Styles::known($k))))), 0, 6));
        } elseif ($locked && Styles::known((string) ($in['collection'] ?? ''))) {
            $values['collection'] = Styles::key((string) $in['collection']); // checked against the allowed styles when used
        }
        foreach (['headshot' => $for !== null, 'logo' => $for === null, 'logo_dark' => $for === null] as $field => $allowed) {
            $file = $files[$field] ?? null;
            if ($allowed && $file instanceof UploadedFile) {
                $path = $this->store($file, $for?->id, $field);
                $values[$field.'_path'] = $path;
                if ($field === 'headshot') {
                    $values['cutout_path'] = $this->cutout($path);
                    // Dec 2026: a new photo starts fresh; studio versions are made from it (StudioHeadshots).
                    $values['headshot_original_path'] = null;
                    $values['headshot_options'] = null;
                }
            }
        }
        $db = DB::connection(Connections::cell())->table('studio_brand_kits');
        $key = ['tenant_id' => $this->tenants->id(), 'user_id' => $for?->id];
        $row !== null ? (clone $db)->where('tenant_id', $key['tenant_id'])->where(fn ($q) => $for === null ? $q->whereNull('user_id') : $q->where('user_id', $for->id))
            ->update($values + ['updated_at' => now()]) : $db->insert($key + $values + ['created_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record('studio.brand_kit_saved', metadata: ['for' => $for === null ? 'brokerage' : 'agent', 'images' => array_keys(array_filter($files))]);
        // UX1: one logo for the brokerage. A new logo here also becomes the website's logo (and so the back office's).
        // QA 15 Dec (Lakshmi B006): a main or accent colour the owner changed here becomes the website's too (buttons,
        // links). Colours left as they were don't touch the website, so its design keeps its own until the owner picks.
        // QA 16 Dec (Lakshmi B006 retest): every colour the owner chose (not RightAlly's starting one) is the website's,
        // on every save, so a colour picked before this sync existed still reaches the website.
        $after = isset($values['colors']) ? (array) (json_decode((string) $values['colors'], true) ?: []) : [];
        $changed = $for === null ? array_filter(['primary' => $after['primary'] ?? null, 'accent' => $after['accent'] ?? null],
            fn (?string $c, string $k): bool => $c !== null && strtoupper($c) !== strtoupper(self::DEFAULT_COLORS[$k]), ARRAY_FILTER_USE_BOTH) : [];
        if ($for === null && (isset($values['logo_path']) || isset($values['logo_dark_path']) || $changed !== [])) {
            $site = Site::query()->where('kind', 'brokerage')->first();
            if ($site !== null) {
                // QA 17 Dec (Lakshmi B056): the logo for dark backgrounds goes to the website too, for headers over a photo.
                $site->brand = (isset($values['logo_path']) ? ['logo_url' => $this->url((string) $values['logo_path'])] : [])
                    + (isset($values['logo_dark_path']) ? ['logo_dark_url' => $this->url((string) $values['logo_dark_path'])] : [])
                    + array_map('strtolower', $changed) + (array) $site->brand;
                $site->save();
            }
        }
    }

    /**
     * BV1 (specs/core/08): the owner approved the brand guide and asked to use its colours and fonts. The brokerage
     * kit takes the first two colours (primary, accent), fonts from the curated list only, and the disclaimer.
     */
    public function fromBrandGuide(BrandGuideApproved $e): void
    {
        $row = $this->row(null);
        $colors = array_merge(self::DEFAULT_COLORS, $this->json($row->colors ?? null) ?? []);
        if (isset($e->colors[0])) {
            $colors['primary'] = strtoupper($e->colors[0]);
        }
        if (isset($e->colors[1])) {
            $colors['accent'] = strtoupper($e->colors[1]);
        }
        $fonts = array_merge(['heading' => 'Playfair Display', 'body' => 'Inter'], $this->json($row->fonts ?? null) ?? []);
        $known = array_values(array_filter($e->fonts, fn (string $f): bool => in_array($f, self::FONTS, true)));
        if (isset($known[0])) {
            $fonts['heading'] = $known[0];
        }
        if (isset($known[1])) {
            $fonts['body'] = $known[1];
        }
        $details = $this->json($row->details ?? null) ?? [];
        if ($e->disclaimer !== null && trim($e->disclaimer) !== '') {
            $details['disclaimer'] = mb_substr(trim($e->disclaimer), 0, self::DETAILS['disclaimer']);
        }
        $values = ['colors' => json_encode($colors), 'fonts' => json_encode($fonts), 'details' => json_encode($details), 'updated_at' => now()];
        $db = DB::connection(Connections::cell())->table('studio_brand_kits');
        $row !== null ? (clone $db)->where('tenant_id', $this->tenants->id())->whereNull('user_id')->update($values)
            : $db->insert(['tenant_id' => $this->tenants->id(), 'user_id' => null, 'created_at' => now()] + $values);
        app(AuditLogger::class)->record('ads.brand_kit.from_guide', metadata: ['colors' => count($e->colors), 'fonts' => count($known)]);
    }

    /**
     * Saves the person's style choices without touching the rest of their kit: their style and finish (unless the
     * brokerage locks the brand to styles that exclude it) and the favourites Autopilot rotates through.
     *
     * @param  list<string>  $favorites
     */
    public function saveStyle(User $user, string $style, ?string $finish, array $favorites): void
    {
        $kit = $this->forUser($user);
        $style = Styles::key($style);
        if (! in_array($style, $kit['allowed'], true)) {
            throw ValidationException::withMessages(['collection' => 'Your brokerage uses its own styles. Choose one of them.']);
        }
        $values = ['collection' => $style, 'finish' => isset(Styles::FINISHES[$finish ?? '']) ? $finish : null,
            'favorites' => json_encode(array_slice(array_values(array_unique(array_intersect(array_map(fn (string $k): string => Styles::key($k), array_filter($favorites, fn (string $k): bool => Styles::known($k))), $kit['allowed']))), 0, 6)),
            'updated_at' => now()];
        $db = DB::connection(Connections::cell())->table('studio_brand_kits');
        $this->row($user->id) !== null ? (clone $db)->where('tenant_id', $this->tenants->id())->where('user_id', $user->id)->update($values)
            : $db->insert(['tenant_id' => $this->tenants->id(), 'user_id' => $user->id, 'created_at' => now()] + $values);
        app(AuditLogger::class)->record('studio.style_saved', metadata: ['style' => $style, 'finish' => $values['finish']]);
    }

    /** Whether a background-removal service is switched on by HQ. */
    public function cutoutReady(): bool
    {
        $app = app(AppCatalog::class)->find('studio_cutout');

        return $app !== null && app(AppRegistry::class)->ready($app) && (app(AppRegistry::class)->secrets($app)['api_key'] ?? '') !== '';
    }

    /** @return array{logo: string|null, headshot: string|null} the brokerage logo and the person's headshot, as stored (public disk) */
    public function paths(User $user): array
    {
        $b = $this->row(null);
        $a = $this->row($user->id);
        $logo = $b->logo_path ?? null;
        $headshot = $a->headshot_path ?? null;

        return ['logo' => is_string($logo) && $logo !== '' ? $logo : null, 'headshot' => is_string($headshot) && $headshot !== '' ? $headshot : null];
    }

    /**
     * A square PNG (1200x1200) for ads that need one (YouTube ads, specs/ads/05): the brokerage logo, or the agent's
     * headshot when there is no logo, contained on white with a margin. Null when there is neither.
     */
    public function squareLogo(User $user): ?string
    {
        $disk = Storage::disk('public');
        $b = $this->row(null);
        $a = $this->row($user->id);
        $logoPath = $b->logo_path ?? null;
        $headshotPath = $a->headshot_path ?? null;
        $logo = is_string($logoPath) && $logoPath !== '' && $disk->exists($logoPath) ? $logoPath : null;
        $headshot = is_string($headshotPath) && $headshotPath !== '' && $disk->exists($headshotPath) ? $headshotPath : null;
        $path = $logo ?? $headshot;
        $src = $path !== null ? @imagecreatefromstring((string) $disk->get($path)) : false;
        if ($src === false) {
            return null;
        }
        $size = 1200;
        $canvas = imagecreatetruecolor($size, $size);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        [$w, $h] = [imagesx($src), imagesy($src)];
        if ($logo === null) {
            $side = min($w, $h); // a headshot fills the square, cropped from the top third
            imagecopyresampled($canvas, $src, 0, 0, (int) (($w - $side) / 2), (int) max(0, ($h - $side) * 0.2), $size, $size, $side, $side);
        } else {
            $scale = min(($size * 0.8) / max(1, $w), ($size * 0.8) / max(1, $h));
            [$dw, $dh] = [(int) round($w * $scale), (int) round($h * $scale)];
            imagecopyresampled($canvas, $src, (int) (($size - $dw) / 2), (int) (($size - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
        }
        ob_start();
        imagepng($canvas);

        return (string) ob_get_clean();
    }

    private function row(?int $userId): ?object
    {
        return DB::connection(Connections::cell())->table('studio_brand_kits')->where('tenant_id', $this->tenants->id())
            ->where(fn ($q) => $userId === null ? $q->whereNull('user_id') : $q->where('user_id', $userId))->first();
    }

    /** @return array<string, mixed>|null */
    private function json(mixed $raw): ?array
    {
        $v = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($v) && $v !== [] ? $v : null;
    }

    private function url(?string $path): ?string
    {
        return $path !== null && $path !== '' ? Storage::disk('public')->url($path) : null;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<string, string>
     */
    private function details(array $in): array
    {
        $out = [];
        foreach (self::DETAILS as $k => $max) {
            $v = trim(strip_tags((string) ($in[$k] ?? '')));
            if ($v !== '') {
                $out[$k] = mb_substr($v, 0, $max);
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<string, string>
     */
    private function colors(array $in): array
    {
        $out = [];
        foreach (array_keys(self::DEFAULT_COLORS) as $k) {
            if (is_string($in[$k] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $in[$k]) === 1) {
                $out[$k] = strtoupper($in[$k]);
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<string, string>
     */
    private function fonts(array $in): array
    {
        return array_filter(['heading' => in_array($in['heading'] ?? null, self::FONTS, true) ? (string) $in['heading'] : null,
            'body' => in_array($in['body'] ?? null, self::FONTS, true) ? (string) $in['body'] : null]);
    }

    /** Re-encodes the image (no hidden data, at most 2,000 px) and stores it. */
    private function store(UploadedFile $file, ?int $userId, string $kind): string
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $img = in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true) && strlen($raw) <= 10 * 1024 * 1024 ? @imagecreatefromstring($raw) : false;
        if ($img === false) {
            throw ValidationException::withMessages([$kind => 'Use a JPG, PNG or WebP image under 10 MB.']);
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        if ($kind === 'headshot' && min($w, $h) < 400) {
            throw ValidationException::withMessages([$kind => 'Use a headshot at least 400 pixels wide, so it stays sharp in posts.']);
        }
        if (in_array($kind, ['logo', 'logo_dark'], true)) {
            if ($w < 200) {
                throw ValidationException::withMessages([$kind => 'Use a logo at least 200 pixels wide (about 600 × 200 works best), so it stays sharp.']);
            }
            // UX1: empty margins around a logo are trimmed, so it fits its space everywhere it is shown.
            imagesavealpha($img, true);
            $trimmed = @imagecropauto($img, IMG_CROP_SIDES);
            if ($trimmed !== false && imagesx($trimmed) >= 40 && imagesy($trimmed) >= 20) {
                $img = $trimmed;
                [$w, $h] = [imagesx($img), imagesy($img)];
            }
        }
        $scale = min(1, 2000 / max($w, $h));
        if ($scale < 1) {
            $img = imagescale($img, (int) round($w * $scale), (int) round($h * $scale)) ?: $img;
        }
        imagesavealpha($img, true);
        ob_start();
        imagepng($img, null, 6);
        $path = 'studio/'.strtolower($this->tenants->current()->ulid).'/'.($userId ?? 'brokerage').'/'.$kind.'-'.Str::lower(Str::random(12)).'.png';
        Storage::disk('public')->put($path, (string) ob_get_clean(), ['visibility' => 'public']);

        return $path;
    }

    /** The headshot with its background removed (transparent PNG), or null when the service is off or fails. */
    private function cutout(string $path): ?string
    {
        if (! $this->cutoutReady()) {
            return null;
        }
        $key = (string) app(AppRegistry::class)->secrets(app(AppCatalog::class)->find('studio_cutout') ?? abort(500))['api_key'];
        try {
            $r = Http::withHeaders(['X-Api-Key' => $key])->timeout(60)->attach('image_file', (string) Storage::disk('public')->get($path), 'headshot.png')
                ->post('https://api.remove.bg/v1.0/removebg', ['size' => 'auto', 'format' => 'png']);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! $r->successful() || ! str_starts_with((string) $r->header('Content-Type'), 'image/')) {
            return null;
        }
        $out = preg_replace('/\.png$/', '-cutout.png', $path) ?? $path.'-cutout.png';
        Storage::disk('public')->put($out, $r->body(), ['visibility' => 'public']);

        return $out;
    }
}
