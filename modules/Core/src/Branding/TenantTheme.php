<?php

declare(strict_types=1);

namespace Modules\Core\Branding;

use Modules\Core\Tenancy\TenantContext;

/**
 * Per-tenant back-office colours injected into the page head: the brokerage's whole palette (BR2, "full"), or its
 * primary and focus colours only ("accent").
 * Returns null when there is no tenant or no brand colour, so the default theme applies.
 */
final class TenantTheme
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ThemeBuilder $themes,
        private readonly BrandColourSource $brandColours,
        private readonly OfficeBrandSource $officeBrands,
    ) {}

    /** UX2: RightAlly's own back office colour (a deep, calm blue), used until a brokerage picks its own. */
    public const DEFAULT_COLOUR = '#1f4e8c';

    /** The colour every new website started with; a brokerage that never changed it has not picked a colour. */
    private const STARTER_COLOUR = '#1d4ed8';

    public function css(): ?string
    {
        if (! $this->context->check() || $this->context->current()->isHq()) {
            return null;
        }

        // UX2 (owner's design, Dec 2026): every brokerage gets the new look (dark menu, grey page) in its own colour,
        // or in RightAlly's deep blue until it picks one. BR2: "accent" keeps RightAlly's menu with the brokerage's
        // colour on buttons and highlights; "off" is RightAlly's own colours.
        $office = $this->officeBrands->forCurrentTenant();
        $primary = $office?->primary;
        $picked = $primary !== null && strtolower($primary) !== self::STARTER_COLOUR ? $primary : null;
        $mode = $office->mode ?? 'full';
        $menu = $office->menu ?? 'dark';
        $accent = $mode === 'accent' ? $picked : ($office === null ? $this->brandColours->forCurrentTenant() : null);
        $base = $this->themes->backOffice($mode === 'full' && $picked !== null ? $picked : self::DEFAULT_COLOUR, $menu);
        if ($accent !== null) {
            $over = $this->themes->backOfficeAccent($accent);
            $base = new Theme(array_merge($base->light, $over->light), array_merge($base->dark, $over->dark), $base->adjustments);
        }

        return $base->css('html:root:root', 'html:root:root.dark').self::look($office->letters ?? 'modern', $office->text ?? 'normal');
    }

    /** UX2: the letters for headings and the brokerage's text size (a person's own text size, if they chose one, wins). */
    private static function look(string $letters, string $text): string
    {
        $font = match ($letters) {
            'classic' => "Georgia, 'Times New Roman', serif",
            'friendly' => "ui-rounded, 'SF Pro Rounded', 'Nunito', 'Instrument Sans', system-ui, sans-serif",
            default => null,
        };
        $size = match ($text) {
            'large' => '106.25%',
            'xl' => '112.5%',
            default => null,
        };

        return ($font !== null ? "\nhtml:root:root { --font-heading: {$font}; }\n" : '')
            .($size !== null ? "\nhtml:not([data-text='large']):not([data-text='largest']):not(.simple) { font-size: {$size}; }\n" : '');
    }
}
