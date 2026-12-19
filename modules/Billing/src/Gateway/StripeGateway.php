<?php

declare(strict_types=1);

namespace Modules\Billing\Gateway;

use Illuminate\Http\Client\Factory as Http;
use Modules\Billing\PaymentSettings;
use RuntimeException;

/**
 * Stripe over its REST API (form-encoded), with the keys of the current mode from HQ settings.
 */
final class StripeGateway implements PaymentGateway
{
    private const API = 'https://api.stripe.com/v1/';

    private const TOLERANCE_SECONDS = 300;

    public function __construct(private readonly Http $http, private readonly PaymentSettings $settings) {}

    public function ready(): bool
    {
        return $this->settings->keys() !== null;
    }

    public function subscriptionCheckout(string $email, string $productName, int $unitCents, string $interval, string $successUrl, string $cancelUrl, array $metadata, bool $automaticTax): string
    {
        $session = $this->post('checkout/sessions', [
            'mode' => 'subscription', 'customer_email' => $email, 'success_url' => $successUrl, 'cancel_url' => $cancelUrl,
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => $unitCents,
                'recurring' => ['interval' => $interval], 'product_data' => ['name' => $productName]]]],
            'metadata' => $metadata, 'subscription_data' => ['metadata' => $metadata],
            'automatic_tax' => ['enabled' => $automaticTax ? 'true' : 'false'],
            // QA 15 Dec (Lakshmi B004): always in US dollars, as on the summary, never converted to the payer's own currency.
            'adaptive_pricing' => ['enabled' => 'false'],
        ]);

        return (string) $session['url'];
    }

    public function createConnectAccount(string $email, string $businessName): string
    {
        return (string) $this->post('accounts', ['type' => 'express', 'country' => 'US', 'email' => $email,
            'business_profile' => ['name' => $businessName], 'capabilities' => ['transfers' => ['requested' => 'true']]])['id'];
    }

    public function connectOnboarding(string $account, string $refreshUrl, string $returnUrl): string
    {
        return (string) $this->post('account_links', ['account' => $account, 'refresh_url' => $refreshUrl, 'return_url' => $returnUrl, 'type' => 'account_onboarding'])['url'];
    }

    public function transfer(string $account, int $cents, string $description, string $idempotencyKey): string
    {
        return (string) $this->post('transfers', ['amount' => $cents, 'currency' => 'usd', 'destination' => $account, 'description' => $description], $idempotencyKey)['id'];
    }

    public function addInvoiceItem(string $customerRef, int $cents, string $description): void
    {
        $this->post('invoiceitems', ['customer' => $customerRef, 'amount' => $cents, 'currency' => 'usd', 'description' => $description]);
    }

    public function changeAmount(string $subscriptionRef, int $unitCents, string $productName, string $interval): void
    {
        $sub = $this->get('subscriptions/'.urlencode($subscriptionRef));
        $itemId = (string) ($sub['items']['data'][0]['id'] ?? '');
        $this->post('subscriptions/'.urlencode($subscriptionRef), [
            'proration_behavior' => 'none',
            'items' => [['id' => $itemId, 'price_data' => ['currency' => 'usd', 'unit_amount' => $unitCents, 'recurring' => ['interval' => $interval], 'product_data' => ['name' => $productName]]]],
        ]);
    }

    public function paymentCheckout(string $connectedAccount, string $email, string $description, int $cents, string $successUrl, string $cancelUrl, array $metadata): string
    {
        $secret = $this->settings->keys()['secret'] ?? throw new RuntimeException('Payments are not set up yet.');
        $response = $this->http->asForm()->withToken($secret)->withHeaders(['Stripe-Account' => $connectedAccount])->timeout(20)->post(self::API.'checkout/sessions', [
            'mode' => 'payment', 'customer_email' => $email, 'success_url' => $successUrl, 'cancel_url' => $cancelUrl, 'metadata' => $metadata,
            'payment_method_types' => ['card', 'us_bank_account'], 'payment_intent_data' => ['metadata' => $metadata],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => $cents, 'product_data' => ['name' => $description]]]],
            'adaptive_pricing' => ['enabled' => 'false'], // US dollars only (QA 15 Dec, Lakshmi B004)
        ]);
        if ($response->failed()) {
            throw new RuntimeException('The payment provider refused the request ('.$response->status().').');
        }

        return (string) $response->json('url');
    }

    public function oneTimeCheckout(string $email, string $description, int $cents, string $successUrl, string $cancelUrl, array $metadata, bool $automaticTax,
        ?string $customerRef = null, bool $saveCard = false): string
    {
        $session = $this->post('checkout/sessions', array_filter([
            'mode' => 'payment', 'success_url' => $successUrl, 'cancel_url' => $cancelUrl, 'metadata' => $metadata,
            'customer' => $customerRef, 'customer_email' => $customerRef === null ? $email : null, 'customer_creation' => $customerRef === null ? 'always' : null,
            'payment_intent_data' => array_filter(['metadata' => $metadata, 'receipt_email' => $email, 'description' => $description,
                'setup_future_usage' => $saveCard ? 'off_session' : null]),
            'invoice_creation' => ['enabled' => 'true', 'invoice_data' => ['metadata' => $metadata, 'description' => $description]],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => $cents, 'product_data' => ['name' => $description]]]],
            'automatic_tax' => ['enabled' => $automaticTax ? 'true' : 'false'],
            'adaptive_pricing' => ['enabled' => 'false'], // US dollars only (QA 15 Dec, Lakshmi B004)
        ], fn ($v): bool => $v !== null));

        return (string) $session['url'];
    }

    public function savedCard(string $customerRef): ?array
    {
        $card = $this->get('payment_methods?type=card&limit=1&customer='.urlencode($customerRef))['data'][0]['card'] ?? null;

        return is_array($card) ? ['brand' => (string) ($card['brand'] ?? 'card'), 'last4' => (string) ($card['last4'] ?? '')] : null;
    }

    public function chargeSavedCard(string $customerRef, int $cents, string $description, array $metadata, string $idempotencyKey): array
    {
        $method = (string) ($this->get('payment_methods?type=card&limit=1&customer='.urlencode($customerRef))['data'][0]['id'] ?? '');
        if ($method === '') {
            return ['status' => 'failed', 'payment' => '', 'error' => 'No saved card.'];
        }
        try {
            $intent = $this->post('payment_intents', ['amount' => $cents, 'currency' => 'usd', 'customer' => $customerRef, 'payment_method' => $method,
                'off_session' => 'true', 'confirm' => 'true', 'description' => $description, 'metadata' => $metadata], $idempotencyKey);
        } catch (RuntimeException $e) {
            return ['status' => 'failed', 'payment' => '', 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $status = (string) ($intent['status'] ?? 'failed');

        return ['status' => match ($status) {
            'succeeded' => 'succeeded', 'processing' => 'processing', 'requires_action', 'requires_payment_method' => 'requires_action', default => 'failed',
        }, 'payment' => (string) ($intent['id'] ?? ''), 'error' => $status === 'succeeded' ? null : ($intent['last_payment_error']['message'] ?? null)];
    }

    public function portal(string $customerRef, string $returnUrl): string
    {
        return (string) $this->post('billing_portal/sessions', ['customer' => $customerRef, 'return_url' => $returnUrl])['url'];
    }

    public function cancelAtPeriodEnd(string $subscriptionRef): void
    {
        $this->post('subscriptions/'.urlencode($subscriptionRef), ['cancel_at_period_end' => 'true']);
    }

    public function resume(string $subscriptionRef): void
    {
        $this->post('subscriptions/'.urlencode($subscriptionRef), ['cancel_at_period_end' => 'false']);
    }

    public function endUnpaid(string $subscriptionRef): void
    {
        $open = $this->get('invoices?'.http_build_query(['subscription' => $subscriptionRef, 'status' => 'open', 'limit' => 20]));
        foreach ((array) ($open['data'] ?? []) as $invoice) {
            $this->post('invoices/'.urlencode((string) ($invoice['id'] ?? '')).'/void', []);
        }
        $secret = $this->settings->keys()['secret'] ?? null;
        if ($secret === null) {
            throw new RuntimeException('Payments are not set up yet.');
        }
        $response = $this->http->withToken($secret)->timeout(20)->delete(self::API.'subscriptions/'.urlencode($subscriptionRef));
        if ($response->failed() && $response->status() !== 404) { // already gone is fine
            throw new RuntimeException('The payment provider refused the request ('.$response->status().').');
        }
    }

    public function refundLatest(string $subscriptionRef, string $idempotencyKey): int
    {
        $paid = $this->get('invoices?'.http_build_query(['subscription' => $subscriptionRef, 'status' => 'paid', 'limit' => 1]));
        $invoice = (array) ($paid['data'][0] ?? []);
        $cents = (int) ($invoice['amount_paid'] ?? 0);
        $intent = is_string($invoice['payment_intent'] ?? null) ? $invoice['payment_intent'] : null;
        $charge = is_string($invoice['charge'] ?? null) ? $invoice['charge'] : null;
        if ($cents <= 0 || ($intent === null && $charge === null)) {
            return 0;
        }
        $this->post('refunds', $intent !== null ? ['payment_intent' => $intent] : ['charge' => $charge], $idempotencyKey);

        return $cents;
    }

    public function verifyEvent(string $payload, string $signature): array
    {
        $secret = $this->settings->keys()['webhook_secret'] ?? null;
        $parts = [];
        foreach (explode(',', $signature) as $item) {
            [$k, $v] = array_pad(explode('=', $item, 2), 2, '');
            $parts[$k][] = $v;
        }
        $time = (int) ($parts['t'][0] ?? 0);
        $expected = $secret !== null ? hash_hmac('sha256', $time.'.'.$payload, $secret) : null;
        $valid = $expected !== null && abs(time() - $time) <= self::TOLERANCE_SECONDS
            && collect($parts['v1'] ?? [])->contains(fn (string $v): bool => hash_equals($expected, $v));
        if (! $valid) {
            throw new RuntimeException('Invalid payment event signature.');
        }

        return (array) json_decode($payload, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        $secret = $this->settings->keys()['secret'] ?? null;
        if ($secret === null) {
            throw new RuntimeException('Payments are not set up yet.');
        }
        $response = $this->http->withToken($secret)->timeout(20)->get(self::API.$path);
        if ($response->failed()) {
            throw new RuntimeException('The payment provider refused the request ('.$response->status().').');
        }

        return (array) $response->json();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function post(string $path, array $data, ?string $idempotencyKey = null): array
    {
        $secret = $this->settings->keys()['secret'] ?? null;
        if ($secret === null) {
            throw new RuntimeException('Payments are not set up yet.');
        }
        $client = $this->http->asForm()->withToken($secret)->timeout(20);
        if ($idempotencyKey !== null) {
            $client = $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }
        $response = $client->post(self::API.$path, $data);
        if ($response->failed()) {
            throw new RuntimeException('The payment provider refused the request ('.$response->status().').');
        }

        return (array) $response->json();
    }
}
