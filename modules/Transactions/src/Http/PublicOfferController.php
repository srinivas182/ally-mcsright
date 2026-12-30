<?php

declare(strict_types=1);

namespace Modules\Transactions\Http;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Core\Tenancy\TenantContext;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Offers\Compare;
use Modules\Transactions\Offers\OfferReader;
use Modules\Transactions\Offers\Offers;
use Symfony\Component\HttpFoundation\Response;

/**
 * Buyers' agents send and revise offers here (specs/ai/02, §16): no account, the listing's link is the key, and a
 * private link (sent by email) revises their own offer while offers are being taken. Never indexed.
 */
final class PublicOfferController
{
    /** QA 28 Dec: plain messages for buyers' agents, not the framework's defaults. */
    private const MESSAGES = [
        'agent_name.required' => 'Type your name.', 'agent_email.required' => 'Type your email address.',
        'agent_email.email' => 'Check the email address, for example name@example.com.',
        'price.required' => 'Type the offer price.', 'price.numeric' => 'The offer price: numbers only, for example 455000.',
        'price.min' => 'The offer price must be more than $0.', 'file.max' => 'The file is too big. The most is 25 MB.',
    ];

    public function show(Request $request, string $token, Offers $offers): Response
    {
        $deal = $offers->dealForLink($token);

        return $this->page($request, $deal, null, $request->boolean('sent'));
    }

    public function store(Request $request, string $token, Offers $offers, OfferReader $reader): RedirectResponse
    {
        $deal = $offers->dealForLink($token) ?? abort(404);
        $request->validate(['file' => ['nullable', 'file', 'max:25600'], 'agent_name' => ['required', 'string'], 'agent_email' => ['required', 'email'], 'price' => ['required', 'numeric', 'min:1']], self::MESSAGES);
        $result = $offers->submit($deal, OffersController::terms($request), $request->file('file'), 'link');
        if ($result['offer']->file_path !== null) {
            $reader->read($result['offer'], null);
        }

        return redirect('/offer/'.$token.'?sent=1');
    }

    public function revisePage(Request $request, string $token, Offers $offers): Response
    {
        $offer = $offers->forUpdate($token);
        $deal = $offer !== null ? Deal::query()->whereKey((int) $offer->deal_id)->first() : null;

        return $this->page($request, $deal, $offer, $request->boolean('sent'));
    }

    public function revise(Request $request, string $token, Offers $offers): RedirectResponse
    {
        $offer = $offers->forUpdate($token) ?? abort(404);
        $request->validate(['file' => ['nullable', 'file', 'max:25600'], 'price' => ['required', 'numeric', 'min:1']], self::MESSAGES);
        $offers->revise($offer, OffersController::terms($request), $request->file('file'));

        return redirect('/offer/revise/'.$token.'?sent=1');
    }

    private function page(Request $request, ?Deal $deal, ?\stdClass $offer, bool $sent): Response
    {
        $response = Inertia::render('public/offer', [
            'valid' => $deal !== null,
            'sent' => $sent,
            'listing' => $deal !== null ? ['street' => $deal->street, 'city' => $deal->city, 'state' => $deal->state_code, 'brokerage' => app(TenantContext::class)->current()->name] : null,
            'deadline' => $deal !== null ? app(Offers::class)->openDeadline($deal->id)?->toIso8601String() : null,
            // QA 30 Dec (B220): in the brokerage's time zone with the zone named, as the email says.
            'deadline_label' => $deal !== null ? app(Offers::class)->openDeadline($deal->id)?->setTimezone(Compare::timezone())->format('l, F j \\a\\t g:i A T') : null,
            // Contingencies first: "+" keeps the left value, and the stored column is JSON text, which the form would post back as text.
            'offer' => $offer !== null ? ['contingencies' => array_values(array_filter((array) json_decode((string) ($offer->contingencies ?? '[]'), true), 'is_string'))]
                + ['expires_at' => $offer->expires_at !== null ? CarbonImmutable::parse((string) $offer->expires_at, 'UTC')->setTimezone(Compare::timezone())->format('Y-m-d\\TH:i') : null]
                + array_intersect_key((array) $offer, array_flip([...Offers::TERMS, 'label'])) : null,
            'options' => ['financing' => Compare::FINANCING, 'proof' => Compare::PROOF, 'contingencies' => Compare::CONTINGENCIES],
        ])->toResponse($request);
        $response->headers->add(['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'private, no-store']);

        return $response;
    }
}
