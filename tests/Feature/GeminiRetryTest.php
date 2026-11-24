<?php

namespace Tests\Feature;

use App\Services\TailoringEngine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class GeminiRetryTest extends TestCase
{
    private function callGemini(): array
    {
        config(['services.gemini.keys' => ['k1', 'k2', 'k3']]);
        $engine = app(TailoringEngine::class);

        return (new \ReflectionMethod($engine, 'callGemini'))->invoke($engine, 'prompt', 'gemini-test', 'k1');
    }

    public function test_overload_503_is_retried_with_long_backoff_then_succeeds(): void
    {
        Sleep::fake();
        $busy = Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503);
        Http::fakeSequence('generativelanguage.googleapis.com/*')
            ->pushResponse($busy)->pushResponse($busy)->pushResponse($busy)
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]]]]]);

        $this->assertSame(['text' => '{"ok":true}', 'error' => null], $this->callGemini());
        Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(15)->seconds(), Sleep::for(30)->seconds()]);
        Http::assertSentCount(4);
    }

    public function test_persistent_503_gives_up_after_four_attempts(): void
    {
        Sleep::fake();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 503]], 503)]);

        $result = $this->callGemini();

        $this->assertNull($result['text']);
        $this->assertStringContainsString('HTTP 503) setelah 4 percobaan', $result['error']);
        Http::assertSentCount(4);
    }
}
