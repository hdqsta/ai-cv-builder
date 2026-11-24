<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\GeneratedCv;
use App\Services\GeminiClient;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class GeminiRetryTest extends TestCase
{
    use RefreshDatabase;

    private function ok(string $text = '{"ok":true}'): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 10]];
    }

    private function busy()
    {
        return Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503);
    }

    private function client(array $fallbacks = []): GeminiClient
    {
        config(['services.gemini.keys' => ['k1', 'k2', 'k3'], 'services.gemini.fallback_models' => $fallbacks]);

        return app(GeminiClient::class);
    }

    public function test_overload_503_is_retried_with_long_backoff_then_succeeds(): void
    {
        Sleep::fake();
        Http::fakeSequence('generativelanguage.googleapis.com/*')
            ->pushResponse($this->busy())->pushResponse($this->busy())->pushResponse($this->busy())
            ->push($this->ok());

        $result = $this->client()->generate('prompt', 'gemini-test');

        $this->assertSame('{"ok":true}', $result['text']);
        $this->assertSame('gemini-test', $result['model_used']);
        $this->assertNull($result['fallback_from']);
        Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(15)->seconds(), Sleep::for(30)->seconds()]);
        Http::assertSentCount(4);
    }

    public function test_persistent_503_gives_up_after_four_attempts(): void
    {
        Sleep::fake();
        Http::fake(['generativelanguage.googleapis.com/*' => $this->busy()]);

        $result = $this->client()->generate('prompt', 'gemini-test');

        $this->assertNull($result['text']);
        $this->assertStringContainsString('HTTP 503) setelah 4 percobaan', $result['error']);
        Http::assertSentCount(4);
    }

    public function test_503_on_primary_falls_back_to_the_next_model(): void
    {
        Sleep::fake();
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-primary:*' => $this->busy(),
            'generativelanguage.googleapis.com/v1beta/models/gemini-backup:*' => Http::response($this->ok()),
        ]);

        $result = $this->client(['gemini-backup'])->generate('prompt', 'gemini-primary');

        $this->assertSame('gemini-backup', $result['model_used']);
        $this->assertSame('gemini-primary', $result['fallback_from']);
        $this->assertSame('503', $result['fallback_reason']);
        Http::assertSentCount(5); // 4 attempts on the primary + 1 on the backup
    }

    public function test_fallback_model_is_stored_in_meta_and_shown_on_review(): void
    {
        Sleep::fake();
        $payload = ['headline' => 'Dev', 'gaps' => [], 'suggestions' => [], 'tailored_cv' => [
            'summary' => 'Lulusan D3 yang membangun aplikasi Laravel.', 'experiences' => [], 'education' => [],
            'skills_highlighted' => [], 'projects' => [],
        ], 'meta' => ['model_used' => 'gemini-model']];
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-primary:*' => $this->busy(),
            'generativelanguage.googleapis.com/v1beta/models/gemini-backup:*' => Http::response($this->ok(json_encode($payload))),
        ]);
        $this->client(['gemini-backup']);
        config(['services.gemini.key' => 'real-key']);

        $cv = GeneratedCv::create(['job_description' => 'JD', 'target_position' => 'Dev', 'ai_model' => 'gemini-primary', 'status' => CvStatus::Pending]);
        app(TailoringEngine::class)->generate($cv);

        $meta = $cv->refresh()->tailored_cv_raw['meta'];
        $this->assertSame('gemini-backup', $meta['model_used']); // not the placeholder echoed by the AI
        $this->assertSame(['from' => 'gemini-primary', 'reason' => '503'], $meta['model_fallback']);
        $this->assertSame('gemini-primary', $cv->ai_model); // the user's choice is kept for the next run

        $this->get(route('tailoring.review', $cv))->assertOk()
            ->assertSee('gemini-backup')
            ->assertSee('(fallback dari gemini-primary karena 503)');
    }

    public function test_400_does_not_fall_back(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 400]], 400)]);

        $result = $this->client(['gemini-backup'])->generate('prompt', 'gemini-primary');

        $this->assertNull($result['text']);
        $this->assertStringContainsString('HTTP 400', $result['error']);
        $this->assertSame(['gemini-primary'], $result['models_tried']);
        Http::assertSentCount(1);
    }

    public function test_all_models_failing_marks_tailoring_failed_naming_every_model(): void
    {
        Sleep::fake();
        Http::fake(['generativelanguage.googleapis.com/*' => $this->busy()]);
        $this->client(['gemini-b', 'gemini-c']);
        config(['services.gemini.key' => 'real-key']);

        $cv = GeneratedCv::create(['job_description' => 'JD', 'target_position' => 'Dev', 'ai_model' => 'gemini-a', 'status' => CvStatus::Pending]);
        app(TailoringEngine::class)->generate($cv);

        $cv->refresh();
        $this->assertSame(CvStatus::Failed, $cv->status);
        $message = json_encode($cv->tailored_cv_raw);
        foreach (['gemini-a', 'gemini-b', 'gemini-c'] as $model) {
            $this->assertStringContainsString($model, $message);
        }
    }

    public function test_only_supported_generation_config_is_sent(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->ok())]);
        $client = $this->client();

        $client->generate('prompt', 'gemini-3.8-flash');
        $client->generate('prompt', 'gemini-3.5-flash-lite@low');

        $configs = [];
        Http::assertSent(function (Request $request) use (&$configs) {
            $configs[] = [explode(':', basename(parse_url($request->url(), PHP_URL_PATH)))[0], $request['generationConfig']];

            return true;
        });

        $this->assertSame([
            ['gemini-3.8-flash', ['responseMimeType' => 'application/json']],
            ['gemini-3.5-flash-lite', ['responseMimeType' => 'application/json', 'thinkingConfig' => ['thinkingLevel' => 'low']]],
        ], $configs);
    }
}
