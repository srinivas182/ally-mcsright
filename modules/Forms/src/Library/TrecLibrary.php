<?php

declare(strict_types=1);

namespace Modules\Forms\Library;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * TREC's promulgated forms (owner's decision, Dec 2026: TREC forms only, free and public). The catalog is read from
 * TREC's own website: its contracts page links to one page per form, and each form page shows its Form ID, effective
 * date and the current PDF ("… Download Form"). Drafts and redlines are skipped. A new edition shows up as a new
 * effective date, so the daily library check tells brokers when TREC publishes one.
 *
 * Only TREC's own website is ever fetched, and what it returns is read as data (titles, dates, PDF links) and checked:
 * a PDF must start like a PDF and stay under 20 MB.
 */
final class TrecLibrary implements FormLibrary
{
    private const HOSTS = ['www.trec.texas.gov', 'trec.texas.gov'];

    private const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * The forms the contract assistant needs, by their page on TREC's site, so they are found even if the contracts
     * page changes its layout. Other forms come from the contracts page.
     */
    public const CORE_PAGES = [
        'one-four-family-residential-contract-resale',
        'third-party-financing-addendum-0',
        'addendum-regarding-residential-leases-0',
    ];

    public function key(): string
    {
        return 'trec';
    }

    public function name(): string
    {
        return 'TREC forms (Texas Real Estate Commission)';
    }

    public function needsMembership(): bool
    {
        return false;
    }

    public function verifyMember(string $memberId, string $lastName): bool
    {
        return true;
    }

    /** @return list<array{id: string, name: string, edition: string, category: ?string}> */
    public function catalog(): array
    {
        /** @var list<array{id: string, name: string, edition: string, category: ?string}> */
        return Cache::remember('forms:trec:catalog:v2', now()->addHours(12), function (): array {
            $slugs = self::CORE_PAGES;
            foreach ((array) config('forms.trec.index', []) as $index) {
                $slugs = [...$slugs, ...self::formLinks(self::fetch((string) $index))];
            }
            $out = [];
            foreach (array_slice(array_values(array_unique($slugs)), 0, 120) as $slug) {
                try {
                    $page = self::page($slug);
                } catch (RuntimeException) {
                    continue; // a page that moved or has no PDF: skipped, the rest still load
                }
                $out[] = ['id' => $slug, 'name' => mb_substr(($page['number'] !== '' ? 'TREC '.$page['number'].' ' : 'TREC ').$page['title'], 0, 160),
                    'edition' => $page['edition'], 'category' => self::category($page['title'])];
            }
            if ($out === []) {
                throw new RuntimeException('No forms could be read from TREC\'s website.');
            }

            return $out;
        });
    }

    /** @return array{pdf: string, edition: string, fields: list<array<string, mixed>>} */
    public function download(string $id): array
    {
        $page = self::page($id);
        $pdf = self::fetch($page['pdf'], true);
        if (! str_starts_with($pdf, '%PDF')) {
            throw new RuntimeException('TREC sent something that is not a PDF.');
        }

        // TREC's PDFs are fillable; their signature boxes have no names, so they are placed by TREC's layout
        // (buyers on the left, sellers on the right).
        return ['pdf' => $pdf, 'edition' => $page['edition'], 'fields' => FieldMapper::map(FillableFields::read($pdf), Libraries::sizes($pdf), buyerLeft: true)];
    }

    /**
     * One form's page: its number, title, edition (effective date) and current PDF.
     *
     * @return array{number: string, title: string, edition: string, pdf: string}
     */
    public static function page(string $slug): array
    {
        if (preg_match('/^[a-z0-9-]{3,120}$/', $slug) !== 1) {
            throw new RuntimeException('Not a TREC form page.');
        }
        $html = self::fetch(self::base().'/forms/'.$slug);
        // Tags become spaces, so "Form ID: 20-18</div><div>Effective…" doesn't run together.
        $text = html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', (string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html)), ENT_QUOTES | ENT_HTML5);
        $number = preg_match('/Form\s*ID:\s*([A-Z0-9][A-Z0-9.\-]{0,15})/i', $text, $m) === 1 ? strtoupper($m[1]) : '';
        $date = preg_match('/Effective\s*Date:\s*(\d{1,2}\/\d{1,2}\/\d{4})/i', $text, $d) === 1 ? $d[1] : '';
        // The form's name: "Form Name: … (Form ID: 20-19)" on TREC's page; else the page title before "|"; else a heading
        // that isn't the site's own name (the live server showed every form as "Texas Real Estate Commission").
        $title = '';
        if (preg_match('/Form\s*Name:\s*(.+?)\s*(?:\(Form\s*ID:|Effective\s*Date:|Description:|$)/is', $text, $n) === 1) {
            $title = trim($n[1]);
        }
        if ($title === '' && preg_match('#<title[^>]*>(.*?)</title>#is', $html, $t) === 1) {
            $title = trim(explode('|', html_entity_decode(strip_tags($t[1]), ENT_QUOTES | ENT_HTML5))[0]);
        }
        if ($title === '' || self::isSiteName($title)) {
            $title = '';
            preg_match_all('#<h1[^>]*>(.*?)</h1>#is', $html, $hs);
            foreach ($hs[1] as $h) {
                $h = trim(html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5));
                if ($h !== '' && ! self::isSiteName($h)) {
                    $title = $h;
                    break;
                }
            }
        }
        $pdf = null;
        if (preg_match_all('#href="([^"]+\.pdf)"#i', $html, $links) > 0) {
            foreach ($links[1] as $href) {
                $file = mb_strtolower(rawurldecode(basename(parse_url($href, PHP_URL_PATH) ?: '')));
                $isForm = str_contains($href, '/pdf-forms/') && ! preg_match('/draft|redline|accessible/', $file);
                if ($isForm && ($number === '' || str_starts_with($file, mb_strtolower($number)))) {
                    $pdf = self::absolute($href);
                    break;
                }
            }
        }
        if ($title === '' || $pdf === null) {
            throw new RuntimeException("TREC's page for {$slug} has no form to download.");
        }

        return ['number' => $number, 'title' => mb_substr(preg_replace('/\s+/', ' ', $title) ?? $title, 0, 140),
            'edition' => trim(($number !== '' ? $number : 'TREC').($date !== '' ? ' ('.$date.')' : '')), 'pdf' => $pdf];
    }

    /**
     * The form pages a listing page links to (/forms/…).
     *
     * @return list<string>
     */
    public static function formLinks(string $html): array
    {
        preg_match_all('#href="(?:https?://(?:www\.)?trec\.texas\.gov)?/forms/([a-z0-9-]{3,120})"#i', $html, $m);

        return array_values(array_unique(array_map('strtolower', $m[1])));
    }

    private static function isSiteName(string $text): bool
    {
        return mb_strtolower(trim($text)) === 'texas real estate commission';
    }

    private static function category(string $title): string
    {
        $t = mb_strtolower($title);

        return match (true) {
            str_contains($t, 'lease') => 'Leases',
            str_contains($t, 'addendum') => 'Addenda',
            str_contains($t, 'contract') => 'Contracts',
            str_contains($t, 'notice') => 'Notices',
            default => 'Other',
        };
    }

    private static function base(): string
    {
        return rtrim((string) config('forms.trec.base', 'https://www.trec.texas.gov'), '/');
    }

    private static function absolute(string $href): string
    {
        $url = str_starts_with($href, '/') ? self::base().$href : $href;

        return str_replace(' ', '%20', $url);
    }

    /** Fetches a page or file from TREC's own website only. */
    private static function fetch(string $url, bool $binary = false): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! in_array(strtolower($host), self::HOSTS, true)) {
            throw new RuntimeException('Only TREC\'s own website is read.');
        }
        $res = Http::timeout(30)->withHeaders(['User-Agent' => 'RightAlly forms library (+https://rightally.io)'])->withOptions(['allow_redirects' => ['max' => 3]])->get($url);
        if (! $res->successful()) {
            throw new RuntimeException("TREC's website answered {$res->status()} for {$url}.");
        }
        $body = $res->body();
        if (strlen($body) > ($binary ? self::MAX_BYTES : 2 * 1024 * 1024)) {
            throw new RuntimeException('TREC sent more than expected.');
        }

        return $body;
    }
}
