<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Single place for every generateContent call (tailoring, ATS scoring, CV parser):
 * key rotation, overload backoff, and model fallback (GEMINI_FALLBACK_MODELS).
 *
 * A model spec is a model id, optionally with a thinking level: "gemini-3.5-flash-lite@low".
 * Only `responseMimeType` (+ `thinkingConfig` when a level is given) is sent, so no sampling
 * or penalty parameters ever reach models that reject them.
 */
class GeminiClient
{
    /** Seconds to wait between overload (429/5xx) retries on one model; attempts = count + 1. */
    public array $overloadBackoff = [5, 15, 30];

    /** A timeout can take 120s, so connection errors keep a short budget. */
    public int $maxExceptionAttempts = 3;

    /** No new attempt or model starts after this many seconds (the request limit is 180s). */
    public int $budgetSeconds = 150;

    /** Every HTTP attempt since the last resetLog() (read by cv:benchmark-models). */
    public array $log = [];

    public function resetLog(): void
    {
        $this->log = [];
    }

    /**
     * @return array{text: ?string, error: ?string, model_used: ?string, fallback_from: ?string,
     *               fallback_reason: ?string, models_tried: array<int, string>, usage: array}
     */
    public function generate(string $prompt, string $model, bool $json = true): array
    {
        $chain = $this->modelChain($model);
        $started = microtime(true);
        $tried = [];
        $lastError = null;
        $fallbackReason = null;

        foreach ($chain as $i => $spec) {
            if ($i > 0 && $this->elapsed($started) >= $this->budgetSeconds) {
                break;
            }

            $tried[] = $spec;
            $result = $this->callModel($prompt, $spec, $json, $started);

            if ($result['text'] !== null) {
                return [
                    'text' => $result['text'],
                    'error' => null,
                    'model_used' => $spec,
                    'fallback_from' => $i > 0 ? $chain[0] : null,
                    'fallback_reason' => $i > 0 ? $fallbackReason : null,
                    'models_tried' => $tried,
                    'usage' => $result['usage'],
                ];
            }

            $lastError = $result['error'];
            if (!$result['fallback']) {
                break; // 400/401/403/404: the request itself is wrong, another model will not help
            }
            $fallbackReason ??= $result['reason'];
        }

        return [
            'text' => null,
            'error' => count($tried) > 1
                ? 'Semua model Gemini gagal (dicoba: ' . implode(', ', $tried) . '). Error terakhir: ' . $lastError
                : $lastError,
            'model_used' => null,
            'fallback_from' => null,
            'fallback_reason' => null,
            'models_tried' => $tried,
            'usage' => [],
        ];
    }

    /**
     * Primary model first, then GEMINI_FALLBACK_MODELS (deduplicated).
     *
     * @return array<int, string>
     */
    public function modelChain(string $model): array
    {
        $fallbacks = (array) config('services.gemini.fallback_models', []);

        return array_values(array_unique(array_filter(array_map('trim', array_merge([$model], $fallbacks)))));
    }

    /**
     * @return array{model: string, generationConfig: array}
     */
    public function requestFor(string $spec, bool $json = true): array
    {
        [$model, $thinkingLevel] = array_pad(explode('@', $spec, 2), 2, null);

        $config = $json ? ['responseMimeType' => 'application/json'] : [];
        if ($thinkingLevel !== null && $thinkingLevel !== '') {
            $config['thinkingConfig'] = ['thinkingLevel' => $thinkingLevel];
        }

        return ['model' => $model, 'generationConfig' => $config];
    }

    /**
     * @return array{text: ?string, error: ?string, fallback: bool, reason: ?string, usage: array}
     */
    protected function callModel(string $prompt, string $spec, bool $json, float $started): array
    {
        $request = $this->requestFor($spec, $json);
        $keys = config('services.gemini.keys') ?: [config('services.gemini.key')];
        $maxAttempts = count($this->overloadBackoff) + 1;
        $delay = 1;

        for ($attempt = 1; ; $attempt++) {
            $keyIndex = ($attempt - 1) % count($keys);
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$request['model']}:generateContent?key={$keys[$keyIndex]}";
            $t0 = microtime(true);

            $body = ['contents' => [['parts' => [['text' => $prompt]]]]];
            if ($request['generationConfig'] !== []) {
                $body['generationConfig'] = $request['generationConfig'];
            }

            try {
                $response = Http::timeout(120)->withHeaders(['Content-Type' => 'application/json'])->post($url, $body);
            } catch (Exception $e) {
                $this->record($spec, $attempt, $keyIndex, 'exception', $t0);
                $wait = $delay;
                $delay *= 2;
                if ($attempt >= $this->maxExceptionAttempts || $this->elapsed($started) + $wait >= $this->budgetSeconds) {
                    return $this->failure("Koneksi ke AI Gemini gagal atau timeout (60s): " . $e->getMessage(), true, 'timeout');
                }
                Sleep::sleep($wait);
                continue;
            }

            $status = $response->status();
            $usage = (array) ($response->json('usageMetadata') ?? []);
            $this->record($spec, $attempt, $keyIndex, $status, $t0, $usage);

            if (in_array($status, [429, 500, 502, 503, 504], true)) {
                $wait = $this->overloadBackoff[$attempt - 1] ?? null;
                if ($attempt >= $maxAttempts || $wait === null || $this->elapsed($started) + $wait >= $this->budgetSeconds) {
                    return $this->failure("Gemini sementara tidak tersedia (HTTP {$status}) setelah {$attempt} percobaan: " . $response->body(), true, (string) $status);
                }
                Sleep::sleep($wait);
                continue;
            }

            if ($response->failed()) {
                return $this->failure("Gemini API error: HTTP {$status} - " . $response->body(), false, (string) $status);
            }

            return [
                'text' => (string) ($response->json('candidates.0.content.parts.0.text') ?? ''),
                'error' => null,
                'fallback' => false,
                'reason' => null,
                'usage' => $usage,
            ];
        }
    }

    protected function failure(string $error, bool $fallback, ?string $reason): array
    {
        return ['text' => null, 'error' => $error, 'fallback' => $fallback, 'reason' => $reason, 'usage' => []];
    }

    protected function record(string $spec, int $attempt, int $keyIndex, int|string $status, float $t0, array $usage = []): void
    {
        $this->log[] = [
            'model' => $spec,
            'attempt' => $attempt,
            'key' => $keyIndex + 1, // index only, never the key itself
            'status' => $status,
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'usage' => $usage,
        ];
    }

    protected function elapsed(float $started): float
    {
        return microtime(true) - $started;
    }
}
