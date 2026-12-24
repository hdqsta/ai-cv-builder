<?php

namespace Tests\Feature;

use Tests\TestCase;

class BenchmarkModelsCommandTest extends TestCase
{
    public function test_summary_only_builds_a_markdown_table_from_saved_results(): void
    {
        $storage = sys_get_temp_dir() . '/cvb-bench-' . uniqid();
        $dir = $storage . '/app/benchmark/' . now()->toDateString();
        mkdir($dir, 0777, true);
        $this->app->useStoragePath($storage);

        file_put_contents($dir . '/gemini-x_jd66.json', json_encode([
            'model' => 'gemini-x', 'jd' => 66, 'track' => 'ops',
            'metrics' => [
                'status' => 'review', 'first_pass_valid' => true, 'faithfulness_retry' => 'none', 'hard_constraint_error' => false,
                'overclaim' => 1, 'numbers_verbs' => 0, 'generic' => 0, 'summary_claim' => 1, 'warnings' => 2,
                'projects' => 2, 'projects_capped' => 1, 'ops_leak' => null, 'seconds' => 9.5,
                'http' => ['503' => 1, '200' => 1], 'tokens' => ['input' => 100, 'output' => 50, 'thinking' => 0], 'ats_score' => 72,
            ],
        ]));

        $this->artisan('cv:benchmark-models', ['--summary-only' => true])->assertSuccessful();

        $md = file_get_contents($dir . '/summary.md');
        $this->assertStringContainsString('| gemini-x | #66 ops | review | ya | none | - | 1 | 0 | 0 | 1 | 2 | 2 (-1) | - | 9.5 | 503×1 200×1 | 100/50/0 | 72 |', $md);

        array_map('unlink', glob($dir . '/*'));
    }
}
