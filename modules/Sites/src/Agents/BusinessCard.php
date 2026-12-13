<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use Illuminate\Support\Facades\Storage;
use Modules\Sites\AgentSites;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Models\Site;

/**
 * Dec 2026 (owner's request): the agent's digital business card. One short page made for a phone, at
 * /agents/{slug}/card: their photo, name, brokerage and license, one tap to call, text or email, "Save my contact"
 * (a vCard the phone adds to its contacts), a QR code to show across the table, and a way for the person to leave their
 * own details. It is built from the agent's profile, so it never needs editing separately.
 */
final class BusinessCard
{
    /**
     * The card file a phone saves to its contacts (vCard 3.0, which iPhone and Android both read). The photo is
     * embedded as a small JPEG when the agent has one, so the contact shows their face.
     *
     * @param  array{name: string, phone: string, email: string, tagline: string, licence: array{state: string|null, number: string}|null, social: array<string, string>}  $p
     */
    public static function vcard(array $p, string $brokerage, string $website, string $card, ?string $photoJpeg = null): string
    {
        $name = trim($p['name']);
        $parts = preg_split('/\s+/', $name) ?: [$name];
        $last = count($parts) > 1 ? (string) array_pop($parts) : '';
        $first = implode(' ', $parts);
        $lines = ['BEGIN:VCARD', 'VERSION:3.0', 'N:'.self::esc($last).';'.self::esc($first).';;;', 'FN:'.self::esc($name), 'ORG:'.self::esc($brokerage), 'TITLE:Real estate agent'];
        $tel = preg_replace('/[^0-9+]/', '', $p['phone']) ?? '';
        if ($tel !== '') {
            $lines[] = 'TEL;TYPE=CELL,VOICE:'.$tel;
        }
        if (filter_var($p['email'], FILTER_VALIDATE_EMAIL) !== false) {
            $lines[] = 'EMAIL;TYPE=INTERNET,WORK:'.self::esc($p['email']);
        }
        $lines[] = 'URL:'.self::esc($website);
        foreach ($p['social'] as $network => $url) {
            $lines[] = 'X-SOCIALPROFILE;TYPE='.preg_replace('/[^a-z]/', '', strtolower($network)).':'.self::esc($url);
        }
        $note = trim(($p['tagline'] !== '' ? $p['tagline'].'. ' : '')
            .($p['licence'] !== null ? trim(($p['licence']['state'] ?? '').' license '.$p['licence']['number']).'. ' : '').'Card: '.$card);
        $lines[] = 'NOTE:'.self::esc($note);
        if ($photoJpeg !== null && $photoJpeg !== '') {
            $lines[] = 'PHOTO;ENCODING=b;TYPE=JPEG:'.base64_encode($photoJpeg);
        }
        $lines[] = 'END:VCARD';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    /**
     * A small JPEG of the agent's photo for the vCard (phones don't read WebP there). Null when there's no photo, it's a
     * link to another website, or it can't be read: the card is still saved, just without a face.
     */
    public static function photoJpeg(Site $site): ?string
    {
        $value = $site->info['photo'] ?? null;
        if (! is_string($value) || $value === '' || str_starts_with($value, 'https://') || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        $media = app(MediaLibrary::class)->find($value);
        if ($media === null) {
            return null;
        }
        try {
            $bytes = Storage::disk(MediaLibrary::disk())->get($media->path.'-'.MediaLibrary::SIZES['thumb'].'.webp');
            $img = is_string($bytes) && $bytes !== '' ? @imagecreatefromstring($bytes) : false;
            if ($img === false) {
                return null;
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $side = min($w, $h);
            $out = imagecreatetruecolor(300, 300);
            imagecopyresampled($out, $img, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 300, 300, $side, $side);
            ob_start();
            imagejpeg($out, null, 82);

            return (string) ob_get_clean();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The card's file name: the agent's name, so it's recognisable in Downloads. */
    public static function filename(Site $site): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9 -]/', '', AgentSites::profile($site)['name']));

        return ($name !== '' ? str_replace(' ', '-', $name) : 'contact').'.vcf';
    }

    private static function esc(string $v): string
    {
        return str_replace(['\\', "\r\n", "\n", ',', ';'], ['\\\\', '\\n', '\\n', '\\,', '\\;'], trim($v));
    }

    /** vCard lines longer than 75 octets continue on the next line, which starts with a space. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = [];
        foreach (mb_str_split($line, 1) as $ch) {
            $i = count($out) - 1;
            if ($i < 0 || strlen($out[$i].$ch) > ($i === 0 ? 75 : 74)) {
                $out[] = $ch;
            } else {
                $out[$i] .= $ch;
            }
        }

        return implode("\r\n ", $out);
    }
}
