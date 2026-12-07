<?php

declare(strict_types=1);

namespace Modules\AI\Providers;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Modules\AI\Contracts\BatchProviderAdapter;
use Modules\AI\Contracts\ProviderAdapter;
use Modules\AI\Contracts\StreamingProviderAdapter;
use Modules\AI\Data\ProviderRequest;
use Modules\AI\Data\ProviderResponse;
use Modules\AI\Exceptions\ProviderRejected;
use Modules\AI\Exceptions\ProviderUnavailable;
use Modules\AI\Models\AiProvider;
use Modules\AI\Support\SseReader;

/**
 * Anthropic Messages API (Claude).
 *
 * Newer Claude models (Sonnet and Opus 4.6 and later, the 5 family, Fable and Mythos) refuse "temperature" with a
 * 400 error and think before answering by default, with the thinking counted in max_tokens. For them this sends no
 * sampling settings, asks for low thinking effort (these are short, single answers) and leaves room for the thinking.
 * Older models keep the route's temperature.
 */
final class AnthropicAdapter implements BatchProviderAdapter, ProviderAdapter, StreamingProviderAdapter
{
    public const API_VERSION = '2023-06-01';

    public function __construct(private readonly Http $http) {}

    public function send(AiProvider $provider, ProviderRequest $request): ProviderResponse
    {
        try {
            $response = $this->http
                ->timeout($request->timeoutSeconds)
                ->withHeaders([
                    'x-api-key' => (string) $provider->apiKey(),
                    'anthropic-version' => self::API_VERSION,
                ])
                ->acceptJson()
                ->post($provider->apiBase().'/v1/messages', $params = self::params($request));
            if ($response->status() === 400 && isset($params['output_config']) && preg_match('/output_config|effort/i', self::why($response)) === 1) {
                // A model that does not take an effort level: ask again without one.
                unset($params['output_config']);
                $response = $this->client($provider)->timeout($request->timeoutSeconds)->post($provider->apiBase().'/v1/messages', $params);
            }
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("Anthropic connection failed: {$e->getMessage()}", previous: $e);
        }

        $this->guard($response);

        $text = '';
        foreach ((array) $response->json('content', []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        return new ProviderResponse(
            $text,
            (int) $response->json('usage.input_tokens', 0) + self::cacheWrite((int) $response->json('usage.cache_creation_input_tokens', 0)),
            (int) $response->json('usage.output_tokens', 0),
            (int) $response->json('usage.cache_read_input_tokens', 0),
        );
    }

    public function stream(AiProvider $provider, ProviderRequest $request, Closure $onDelta): ProviderResponse
    {
        try {
            $response = $this->http
                ->timeout($request->timeoutSeconds)
                ->withOptions(['stream' => true])
                ->withHeaders(['x-api-key' => (string) $provider->apiKey(), 'anthropic-version' => self::API_VERSION])
                ->accept('text/event-stream')
                ->post($provider->apiBase().'/v1/messages', [...self::params($request), 'stream' => true]);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("Anthropic connection failed: {$e->getMessage()}", previous: $e);
        }

        $this->guard($response);

        $text = '';
        $in = $out = $cached = 0;
        foreach (SseReader::events($response->toPsrResponse()->getBody()) as $event) {
            $data = json_decode($event['data'], true);
            if (! is_array($data)) {
                continue;
            }

            switch ($data['type'] ?? null) {
                case 'message_start':
                    $in = (int) ($data['message']['usage']['input_tokens'] ?? 0) + self::cacheWrite((int) ($data['message']['usage']['cache_creation_input_tokens'] ?? 0));
                    $cached = (int) ($data['message']['usage']['cache_read_input_tokens'] ?? 0);
                    break;
                case 'content_block_delta':
                    $delta = (string) ($data['delta']['text'] ?? '');
                    if ($delta !== '') {
                        $text .= $delta;
                        $onDelta($delta);
                    }
                    break;
                case 'message_delta':
                    $out = (int) ($data['usage']['output_tokens'] ?? $out);
                    break;
                case 'error':
                    throw new ProviderUnavailable('Anthropic stream error: '.(string) ($data['error']['type'] ?? 'unknown'));
            }
        }

        return new ProviderResponse($text, $in, $out, $cached);
    }

    public function submitBatch(AiProvider $provider, array $requests): string
    {
        $payload = [];
        foreach ($requests as $customId => $request) {
            $payload[] = ['custom_id' => (string) $customId, 'params' => self::params($request)];
        }

        try {
            $response = $this->client($provider)->post($provider->apiBase().'/v1/messages/batches', ['requests' => $payload]);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("Anthropic connection failed: {$e->getMessage()}", previous: $e);
        }
        $this->guard($response);

        return (string) $response->json('id');
    }

    public function fetchBatch(AiProvider $provider, string $batchId): ?array
    {
        try {
            $status = $this->client($provider)->get($provider->apiBase().'/v1/messages/batches/'.rawurlencode($batchId));
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("Anthropic connection failed: {$e->getMessage()}", previous: $e);
        }
        $this->guard($status);

        if ($status->json('processing_status') !== 'ended') {
            return null;
        }

        $results = $this->client($provider)->get((string) $status->json('results_url'));
        $this->guard($results);

        $out = [];
        foreach (preg_split('/\R/', trim($results->body())) ?: [] as $line) {
            $row = json_decode($line, true);
            if (! is_array($row) || ! isset($row['custom_id'])) {
                continue;
            }
            $result = (array) ($row['result'] ?? []);
            if (($result['type'] ?? null) !== 'succeeded') {
                $out[(string) $row['custom_id']] = (string) ($result['type'] ?? 'errored');

                continue;
            }
            $message = (array) ($result['message'] ?? []);
            $text = '';
            foreach ((array) ($message['content'] ?? []) as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'text') {
                    $text .= (string) ($block['text'] ?? '');
                }
            }
            $usage = (array) ($message['usage'] ?? []);
            $out[(string) $row['custom_id']] = new ProviderResponse($text, (int) ($usage['input_tokens'] ?? 0) + self::cacheWrite((int) ($usage['cache_creation_input_tokens'] ?? 0)), (int) ($usage['output_tokens'] ?? 0), (int) ($usage['cache_read_input_tokens'] ?? 0));
        }

        return $out;
    }

    private function client(AiProvider $provider): PendingRequest
    {
        return $this->http->timeout(60)->acceptJson()->withHeaders([
            'x-api-key' => (string) $provider->apiKey(),
            'anthropic-version' => self::API_VERSION,
        ]);
    }

    private function guard(Response $response): void
    {
        $status = $response->status();

        if ($status === 429 || $status === 529 || $status >= 500) {
            throw new ProviderUnavailable("Anthropic returned HTTP {$status}.".self::why($response));
        }

        if ($response->failed()) {
            throw new ProviderRejected("Anthropic rejected the request (HTTP {$status}).".self::why($response));
        }
    }

    /** Anthropic's own short explanation (never the request or the key), so HQ can see why a call failed. */
    private static function why(Response $response): string
    {
        $message = trim((string) $response->json('error.message', ''));
        if ($message === '') {
            // No JSON explanation (a proxy page, or a stream): the error type, else the start of the body, so the
            // reason still reaches HQ's alerts.
            $message = trim((string) ($response->json('error.type') ?? strip_tags(mb_substr($response->body(), 0, 400))));
        }

        return $message === '' ? '' : ' '.mb_substr(preg_replace('/\s+/', ' ', $message) ?? '', 0, 160);
    }

    /** Thinking counts toward max_tokens on newer models; this much room keeps a short answer from being cut off. */
    public const THINKING_ROOM = 4096;

    /**
     * The Messages API body for one request.
     *
     * @return array<string, mixed>
     */
    public static function params(ProviderRequest $request): array
    {
        $body = ['model' => $request->modelId, 'max_tokens' => $request->maxOutputTokens, 'system' => self::system($request->system),
            'messages' => [['role' => 'user', 'content' => $request->userMessage]]];
        if (self::takesSampling($request->modelId)) {
            return [...$body, 'temperature' => (float) $request->temperature];
        }

        return [...$body, 'max_tokens' => max($request->maxOutputTokens, self::THINKING_ROOM), 'output_config' => ['effort' => 'low']];
    }

    /**
     * Models that accept "temperature": Claude 2 and 3, and the 4 family up to 4.5 (claude-sonnet-4-5, claude-opus-4-1,
     * claude-haiku-4-5 and their dated versions). Everything newer refuses it.
     */
    public static function takesSampling(string $modelId): bool
    {
        return preg_match('/^claude-(2|instant|3)/', $modelId) === 1
            || preg_match('/^claude-(opus|sonnet|haiku)-4(-[015])?(-\d{8})?$/', $modelId) === 1;
    }

    /** Instructions long enough to cache (about 1,000 tokens) are marked for Anthropic's prompt cache (AQ2). */
    public const CACHE_FROM_CHARS = 4000;

    /** @return string|list<array{type: string, text: string, cache_control: array{type: string}}> */
    public static function system(string $system): string|array
    {
        return mb_strlen($system) >= self::CACHE_FROM_CHARS ? [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]] : $system;
    }

    /** Writing to the cache costs 1.25 times normal input; counted as input tokens. */
    private static function cacheWrite(int $tokens): int
    {
        return (int) ceil($tokens * 1.25);
    }
}
