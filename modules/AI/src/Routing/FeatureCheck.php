<?php

declare(strict_types=1);

namespace Modules\AI\Routing;

use Illuminate\Support\Facades\Cache;
use Modules\AI\Contracts\TranscriptionAdapter;
use Modules\AI\Data\ProviderRequest;
use Modules\AI\FeatureCatalog;
use Modules\AI\Models\AiFeatureRoute;
use Modules\AI\Models\AiModel;
use Modules\AI\Providers\ProviderRegistry;
use Throwable;

/**
 * HQ's "Test all AI features": one tiny request per route, straight to its main model (a short "OK" for writing
 * features, a second of silence for speech to text), so HQ sees green or red with the provider's own reason. No
 * brokerage data, no credits; each model is asked once, however many features use it.
 */
final class FeatureCheck
{
    public const CACHE_KEY = 'ai-feature-check';

    public function __construct(private readonly ProviderRegistry $providers, private readonly FeatureCatalog $catalog) {}

    /** @return array{at: string, results: list<array{feature: string, description: string, model: string|null, ok: bool, reason: string|null}>} */
    public function run(): array
    {
        $routes = AiFeatureRoute::query()->get()->keyBy('feature_key');
        $byModel = [];
        $results = [];
        foreach ($this->catalog->all() as $key => $feature) {
            $route = $routes->get($key);
            $model = $route instanceof AiFeatureRoute ? ($route->modelChain()[0] ?? null) : null;
            if (! $model instanceof AiModel) {
                $results[] = ['feature' => $key, 'description' => $feature['description'], 'model' => null, 'ok' => false, 'reason' => 'No model chosen for this feature (Routes: create the missing routes).'];

                continue;
            }
            $byModel[$model->id] ??= $this->ask($model, $feature['capability']);
            $results[] = ['feature' => $key, 'description' => $feature['description'], 'model' => $model->display_name] + $byModel[$model->id];
        }
        usort($results, fn (array $a, array $b): int => [$a['ok'], $a['feature']] <=> [$b['ok'], $b['feature']]);
        $out = ['at' => now()->toIso8601String(), 'results' => $results];
        Cache::put(self::CACHE_KEY, $out, now()->addDays(7));

        return $out;
    }

    /** @return array{ok: bool, reason: string|null} */
    private function ask(AiModel $model, string $capability): array
    {
        $provider = $model->provider;
        if (! $provider->isUsable()) {
            return ['ok' => false, 'reason' => $provider->name.' is not in use (Providers: key, retention and no-training must be set).'];
        }
        try {
            $adapter = $this->providers->adapterFor($provider);
            if ($capability === 'transcribe') {
                if (! $adapter instanceof TranscriptionAdapter) {
                    return ['ok' => false, 'reason' => $provider->name.' cannot turn speech into text.'];
                }
                $adapter->transcribe($provider, $model->model_id, self::silence(), 'audio/wav', 'en', 20);

                return ['ok' => true, 'reason' => null];
            }
            $adapter->send($provider, new ProviderRequest($model->model_id, 'Reply with the single word OK.', 'Are you there?', 32, '0', 30));

            return ['ok' => true, 'reason' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'reason' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 255)];
        }
    }

    /** One second of silence as a 16 kHz mono WAV: enough for a speech-to-text model to answer. */
    public static function silence(): string
    {
        $samples = 16000;
        $data = str_repeat("\0\0", $samples);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($data)).$data;
    }
}
