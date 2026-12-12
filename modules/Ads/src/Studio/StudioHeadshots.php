<?php

declare(strict_types=1);

namespace Modules\Ads\Studio;

use App\Models\User;
use GdImage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;

/**
 * Owner's request (Dec 2026): "from one photo, several professional headshots without changing the face; the agent
 * picks one". The person is lifted from their photo (the headshot cut-out, remove.bg) and placed, untouched, on soft
 * studio backdrops: grey, white, warm, navy and the brokerage's own color, centered and framed head-and-shoulders. No
 * pixel of the person is generated or reshaped; only the background changes.
 *
 * The chosen one becomes the person's photo everywhere (designs, email signature, website). The original is kept so
 * they can switch back.
 */
final class StudioHeadshots
{
    /** @var array<string, array{0: string, 1: string}> backdrop => [center color, edge color] */
    public const BACKDROPS = ['grey' => ['#f4f5f7', '#c6cad1'], 'white' => ['#ffffff', '#e3e8ee'], 'warm' => ['#f6efe7', '#d5c4b0'], 'navy' => ['#3a4a68', '#151d2c']];

    public const SIZE = 1024;

    public function __construct(private readonly TenantContext $tenants, private readonly BrandKits $kits) {}

    /**
     * Makes the studio versions from the person's current cut-out. Returns their public URLs (empty when there is no
     * cut-out yet, e.g. the photo tool isn't switched on).
     *
     * @return list<array{key: string, url: string}>
     */
    public function make(User $user): array
    {
        $row = $this->row($user);
        $cutout = is_string($row->cutout_path ?? null) && $row->cutout_path !== '' ? (string) $row->cutout_path : null;
        if ($cutout === null || ! Storage::disk('public')->exists($cutout)) {
            return [];
        }
        $person = @imagecreatefromstring((string) Storage::disk('public')->get($cutout));
        if (! $person instanceof GdImage) {
            return [];
        }
        imagealphablending($person, false);
        imagesavealpha($person, true);
        $box = self::box($person);
        if ($box === null) {
            return [];
        }
        $brand = $this->kits->forUser($user)['colors']['primary'] ?? '#111111';
        $backdrops = self::BACKDROPS + ['brand' => [self::mix($brand, '#ffffff', 0.35), self::mix($brand, '#000000', 0.25)]];
        $dir = dirname($cutout);
        $stamp = now()->format('YmdHis');
        $options = [];
        foreach ($backdrops as $key => [$center, $edge]) {
            $canvas = self::backdrop($center, $edge);
            self::place($canvas, $person, $box);
            $path = "{$dir}/headshot-studio-{$key}-{$stamp}.jpg";
            ob_start();
            imagejpeg($canvas, null, 90);
            Storage::disk('public')->put($path, (string) ob_get_clean(), ['visibility' => 'public']);
            imagedestroy($canvas);
            $options[] = ['key' => $key, 'path' => $path];
        }
        imagedestroy($person);
        $this->table()->where('id', $row->id)->update(['headshot_options' => json_encode($options), 'headshot_original_path' => $row->headshot_original_path ?? $row->headshot_path,
            'updated_at' => now()]);

        return $this->options($user);
    }

    /**
     * The studio versions waiting to be picked, and which one is in use.
     *
     * @return list<array{key: string, url: string}>
     */
    public function options(User $user): array
    {
        $row = $this->row($user);
        $list = is_string($row->headshot_options ?? null) ? (array) json_decode((string) $row->headshot_options, true) : [];

        return array_values(array_map(fn (array $o): array => ['key' => (string) $o['key'], 'url' => Storage::disk('public')->url((string) $o['path'])],
            array_filter($list, fn ($o): bool => is_array($o) && isset($o['key'], $o['path']))));
    }

    /** Uses one studio version (or "original") as the person's photo everywhere. */
    public function choose(User $user, string $key): void
    {
        $row = $this->row($user);
        $list = is_string($row->headshot_options ?? null) ? (array) json_decode((string) $row->headshot_options, true) : [];
        $original = $row->headshot_original_path ?? $row->headshot_path ?? null;
        $path = $key === 'original' ? $original : (collect($list)->firstWhere('key', $key)['path'] ?? null);
        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['choice' => 'Pick one of the photos shown.']);
        }
        $this->table()->where('id', $row->id)->update(['headshot_path' => $path, 'headshot_original_path' => $original, 'updated_at' => now()]);
        app(AuditLogger::class)->record('studio.headshot_chosen', metadata: ['choice' => $key]);
    }

    private function row(User $user): \stdClass
    {
        /** @var \stdClass|null $row */
        $row = $this->table()->where('user_id', $user->id)->first();

        return $row ?? throw ValidationException::withMessages(['photo' => 'Add your photo first.']);
    }

    private function table(): Builder
    {
        return DB::connection(Connections::cell())->table('studio_brand_kits')->where('tenant_id', $this->tenants->id());
    }

    /** @return array{x: int, y: int, w: int, h: int}|null the visible part of the cut-out */
    private static function box(GdImage $img): ?array
    {
        [$w, $h] = [imagesx($img), imagesy($img)];
        $step = max(1, intdiv(max($w, $h), 400));
        [$minX, $minY, $maxX, $maxY] = [$w, $h, -1, -1];
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) < 100) {
                    [$minX, $minY, $maxX, $maxY] = [min($minX, $x), min($minY, $y), max($maxX, $x), max($maxY, $y)];
                }
            }
        }

        return $maxX < 0 ? null : ['x' => $minX, 'y' => $minY, 'w' => $maxX - $minX + 1, 'h' => min($h, $maxY + $step) - $minY];
    }

    /** @return int<0, 255> */
    private static function byte(float|int $v): int
    {
        return max(0, min(255, (int) round($v)));
    }

    /** A soft studio backdrop: lighter in the middle, darker at the edges. */
    private static function backdrop(string $center, string $edge): GdImage
    {
        $s = self::SIZE;
        $img = imagecreatetruecolor($s, $s);
        [$c, $e] = [self::rgb($center), self::rgb($edge)];
        $max = sqrt(2) * $s / 2;
        for ($y = 0; $y < $s; $y += 2) {
            for ($x = 0; $x < $s; $x += 2) {
                $t = min(1.0, sqrt(($x - $s / 2) ** 2 + ($y - $s * 0.42) ** 2) / $max);
                $t = $t * $t;
                $col = imagecolorallocate($img, self::byte($c[0] + ($e[0] - $c[0]) * $t), self::byte($c[1] + ($e[1] - $c[1]) * $t), self::byte($c[2] + ($e[2] - $c[2]) * $t));
                imagefilledrectangle($img, $x, $y, $x + 1, $y + 1, (int) $col);
            }
        }

        return $img;
    }

    /**
     * Puts the person on the backdrop: head and shoulders filling about 88% of the height, centered, resting on the
     * bottom edge. Scaling keeps proportions; nothing else changes the person.
     *
     * @param  array{x: int, y: int, w: int, h: int}  $box
     */
    private static function place(GdImage $canvas, GdImage $person, array $box): void
    {
        $s = self::SIZE;
        $scale = min(($s * 0.88) / $box['h'], ($s * 0.96) / $box['w']);
        $w = (int) round($box['w'] * $scale);
        $h = (int) round($box['h'] * $scale);
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $person, intdiv($s - $w, 2), $s - $h, $box['x'], $box['y'], $w, $h, $box['w'], $box['h']);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim(preg_match('/^#?[0-9a-fA-F]{6}$/', $hex) === 1 ? $hex : '#888888', '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    private static function mix(string $a, string $b, float $t): string
    {
        [$x, $y] = [self::rgb($a), self::rgb($b)];

        return sprintf('#%02x%02x%02x', ...array_map(fn (int $i): int => (int) round($x[$i] + ($y[$i] - $x[$i]) * $t), [0, 1, 2]));
    }
}
