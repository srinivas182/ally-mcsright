<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\AI\Data\ProviderRequest;
use Modules\AI\Embeddings\GeminiEmbeddings;
use Modules\AI\Embeddings\OpenAiCompatibleEmbeddings;
use Modules\AI\Exceptions\ProviderRejected;
use Modules\AI\Exceptions\ProviderUnavailable;
use Modules\AI\Models\AiProvider;
use Modules\AI\Providers\AnthropicAdapter;
use Modules\AI\Providers\GeminiAdapter;
use Modules\AI\Providers\OpenAiCompatibleAdapter;

function providerRequest(): ProviderRequest
{
    return new ProviderRequest('model-x', 'System rules', 'User message', 512, '0.2', 30);
}

it('calls the Anthropic Messages API and maps the response', function (): void {
    config(['services.anthropic.key' => 'test-key']);
    Http::fake(['https://api.anthropic.test/v1/messages' => Http::response([
        'content' => [['type' => 'text', 'text' => 'Hello'], ['type' => 'text', 'text' => ' there']],
        'usage' => ['input_tokens' => 12, 'output_tokens' => 3, 'cache_read_input_tokens' => 5],
    ])]);
    $provider = AiProvider::factory()->make(['adapter' => 'anthropic', 'base_url' => 'https://api.anthropic.test', 'credential_config_key' => 'services.anthropic.key']);

    $response = app(AnthropicAdapter::class)->send($provider, providerRequest());

    expect($response->text)->toBe('Hello there')
        ->and($response->tokensIn)->toBe(12)
        ->and($response->tokensOut)->toBe(3)
        ->and($response->cacheReadTokens)->toBe(5);

    Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'test-key')
        && $r->hasHeader('anthropic-version', AnthropicAdapter::API_VERSION)
        && $r['model'] === 'model-x'
        && $r['system'] === 'System rules'
        && $r['messages'][0]['content'] === 'User message');
});

it('sends newer Claude models no temperature, low effort and room to think, and older ones their temperature', function (): void {
    Http::fake(['https://api.anthropic.test/v1/messages' => Http::response([
        'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => 'Hi']],
        'usage' => ['input_tokens' => 5, 'output_tokens' => 2],
    ])]);
    // HQ may paste the address with "/v1": it is not doubled.
    $provider = AiProvider::factory()->make(['adapter' => 'anthropic', 'base_url' => 'https://api.anthropic.test/v1/']);

    $new = new ProviderRequest('claude-sonnet-5-5', 'System rules', 'User message', 1024, '0.2', 30);
    expect(app(AnthropicAdapter::class)->send($provider, $new)->text)->toBe('Hi'); // thinking blocks are skipped
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.anthropic.test/v1/messages' && $r['model'] === 'claude-sonnet-5-5'
        && ! isset($r['temperature']) && $r['output_config'] === ['effort' => 'low'] && $r['max_tokens'] === AnthropicAdapter::THINKING_ROOM);

    foreach (['claude-sonnet-4-5', 'claude-sonnet-4-5-20250929', 'claude-opus-4-1', 'claude-haiku-4-5', 'claude-3-7-sonnet-20250219', 'claude-sonnet-4-20250514'] as $old) {
        expect(AnthropicAdapter::params(new ProviderRequest($old, 's', 'u', 512, '0.2', 30)))->toMatchArray(['temperature' => 0.2, 'max_tokens' => 512])->not->toHaveKey('output_config');
    }
    foreach (['claude-sonnet-4-6', 'claude-opus-4-7', 'claude-sonnet-5', 'claude-opus-5-5', 'claude-haiku-5-5', 'claude-fable-5-2'] as $newer) {
        expect(AnthropicAdapter::params(new ProviderRequest($newer, 's', 'u', 512, '0.2', 30)))->not->toHaveKey('temperature');
    }
});

it('says why Anthropic refused a request, and asks again without an effort level when a model takes none', function (): void {
    $provider = AiProvider::factory()->make(['adapter' => 'anthropic', 'base_url' => 'https://api.anthropic.test']);
    Http::fake(['https://api.anthropic.test/v1/messages' => Http::sequence()
        ->push(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'output_config.effort: not supported for this model']], 400)
        ->push(['content' => [['type' => 'text', 'text' => 'Fine']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])
        ->push(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'temperature: not supported']], 400)]);

    expect(app(AnthropicAdapter::class)->send($provider, new ProviderRequest('claude-haiku-5-5', 's', 'u', 512, '0.2', 30))->text)->toBe('Fine');
    Http::assertSent(fn (Request $r) => ! isset($r['output_config']));

    expect(fn () => app(AnthropicAdapter::class)->send($provider, new ProviderRequest('claude-sonnet-5-5', 's', 'u', 512, '0.2', 30)))
        ->toThrow(ProviderRejected::class, 'Anthropic rejected the request (HTTP 400). temperature: not supported');
});

it('still says why when Anthropic\'s refusal has no message (Dec 2026: the weekly report showed only "HTTP 400")', function (): void {
    $provider = AiProvider::factory()->make(['adapter' => 'anthropic', 'base_url' => 'https://api.anthropic.test']);
    Http::fake(['https://api.anthropic.test/v1/messages' => Http::sequence()
        ->push(['type' => 'error', 'error' => ['type' => 'invalid_request_error']], 400)
        ->push('<html><body><h1>400 Bad Request</h1> request header too large</body></html>', 400)]);

    expect(fn () => app(AnthropicAdapter::class)->send($provider, providerRequest()))->toThrow(ProviderRejected::class, '(HTTP 400). invalid_request_error')
        ->and(fn () => app(AnthropicAdapter::class)->send($provider, providerRequest()))->toThrow(ProviderRejected::class, '400 Bad Request request header too large');
});

it('maps Anthropic overload and errors to the right exceptions', function (int $status, string $exception): void {
    Http::fake(['*' => Http::response(['error' => 'x'], $status)]);
    $provider = AiProvider::factory()->make(['adapter' => 'anthropic', 'base_url' => 'https://api.anthropic.test']);

    app(AnthropicAdapter::class)->send($provider, providerRequest());
})->throws(Exception::class)->with([
    'overloaded' => [529, ProviderUnavailable::class],
    'rate limited' => [429, ProviderUnavailable::class],
    'server error' => [500, ProviderUnavailable::class],
    'bad request' => [400, ProviderRejected::class],
]);

it('throws the precise exception per status', function (): void {
    $provider = AiProvider::factory()->make(['adapter' => 'anthropic', 'base_url' => 'https://api.anthropic.test']);

    Http::fake(['*' => Http::sequence()->push([], 529)->push([], 401)]);

    expect(fn () => app(AnthropicAdapter::class)->send($provider, providerRequest()))->toThrow(ProviderUnavailable::class)
        ->and(fn () => app(AnthropicAdapter::class)->send($provider, providerRequest()))->toThrow(ProviderRejected::class);
});

it('calls OpenAI-compatible chat completions and maps the response', function (): void {
    Http::fake(['https://llm.internal.test/v1/chat/completions' => Http::response([
        'choices' => [['message' => ['content' => 'Classified']]],
        'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 2],
    ])]);
    $provider = AiProvider::factory()->make(['adapter' => 'openai_compatible', 'base_url' => 'https://llm.internal.test', 'name' => 'Self-hosted']);

    $response = app(OpenAiCompatibleAdapter::class)->send($provider, providerRequest());

    expect($response->text)->toBe('Classified')
        ->and($response->tokensIn)->toBe(40)
        ->and($response->tokensOut)->toBe(2);

    Http::assertSent(fn (Request $r) => $r['messages'][0]['role'] === 'system' && $r['messages'][1]['content'] === 'User message');
});

it('treats connection failures as unavailable', function (): void {
    Http::fake(fn () => throw new ConnectionException('timed out'));
    $provider = AiProvider::factory()->make(['adapter' => 'openai_compatible', 'base_url' => 'https://llm.internal.test']);

    app(OpenAiCompatibleAdapter::class)->send($provider, providerRequest());
})->throws(ProviderUnavailable::class);

it('calls Gemini generateContent and maps the response', function (): void {
    Http::fake(['https://gemini.test/v1beta/models/gemini-x:generateContent' => Http::response([
        'candidates' => [['content' => ['parts' => [['text' => 'Hi'], ['text' => ' there']]]]],
        'usageMetadata' => ['promptTokenCount' => 9, 'candidatesTokenCount' => 2, 'cachedContentTokenCount' => 4],
    ])]);
    config(['services.gemini.key' => 'g-key']);
    $provider = AiProvider::factory()->make(['adapter' => 'gemini', 'base_url' => 'https://gemini.test', 'credential_config_key' => 'services.gemini.key']);

    $response = app(GeminiAdapter::class)->send($provider, new ProviderRequest('gemini-x', 'Rules', 'Question', 100, '0.1', 30));

    expect($response->text)->toBe('Hi there')->and($response->tokensIn)->toBe(9)->and($response->cacheReadTokens)->toBe(4);
    Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', 'g-key')
        && $r['systemInstruction']['parts'][0]['text'] === 'Rules'
        && $r['contents'][0]['parts'][0]['text'] === 'Question');
});

it('maps Gemini errors', function (): void {
    Http::fake(['*' => Http::sequence()->push([], 503)->push([], 400)]);
    $provider = AiProvider::factory()->make(['adapter' => 'gemini', 'base_url' => 'https://gemini.test']);
    $adapter = app(GeminiAdapter::class);

    expect(fn () => $adapter->send($provider, providerRequest()))->toThrow(ProviderUnavailable::class)
        ->and(fn () => $adapter->send($provider, providerRequest()))->toThrow(ProviderRejected::class);
});

it('maps OpenAI-style embeddings in input order, with either usage field', function (): void {
    Http::fake(['https://embed.test/v1/embeddings' => Http::response([
        'data' => [['index' => 1, 'embedding' => [0.3, 0.4]], ['index' => 0, 'embedding' => [0.1, 0.2]]],
        'usage' => ['total_tokens' => 7],
    ])]);
    $provider = AiProvider::factory()->make(['adapter' => 'openai_compatible', 'base_url' => 'https://embed.test']);

    $response = app(OpenAiCompatibleEmbeddings::class)->embed($provider, 'voyage-x', ['a', 'b'], 30);

    expect($response->vectors)->toBe([[0.1, 0.2], [0.3, 0.4]])->and($response->tokens)->toBe(7);
});

it('maps Gemini batch embeddings', function (): void {
    Http::fake(['https://gemini.test/v1beta/models/text-embed:batchEmbedContents' => Http::response([
        'embeddings' => [['values' => [1, 0]], ['values' => [0, 1]]],
    ])]);
    $provider = AiProvider::factory()->make(['adapter' => 'gemini', 'base_url' => 'https://gemini.test']);

    $response = app(GeminiEmbeddings::class)->embed($provider, 'text-embed', ['abcd', 'efgh'], 30);

    expect($response->vectors)->toBe([[1.0, 0.0], [0.0, 1.0]])->and($response->tokens)->toBe(2);
    Http::assertSent(fn (Request $r) => $r['requests'][1]['content']['parts'][0]['text'] === 'efgh');
});
