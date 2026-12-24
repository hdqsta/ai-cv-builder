<?php

namespace App\Console\Commands;

use App\Enums\CvStatus;
use App\Models\Experience;
use App\Models\GeneratedCv;
use App\Services\ATSScoringEngine;
use App\Services\GeminiClient;
use App\Services\MasterProfileFormatter;
use App\Services\TailoringEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Runs the real tailoring flow (validation, correction retry, sanitizer, summary-claim check,
 * ops project cap) for each model x JD against a COPY of the database, and writes raw JSON,
 * a readable .txt CV and summary.md under storage/app/benchmark/<date>/.
 */
class BenchmarkModelsCommand extends Command
{
    protected $signature = 'cv:benchmark-models
        {--models=gemini-3.1-flash-lite,gemini-3.5-flash-lite,gemini-3.5-flash-lite@low,gemini-3.8-flash,gemini-4-hydrogen : Comma-separated model specs (model@thinkingLevel allowed)}
        {--jd=66,65 : Comma-separated generated_cv ids whose JD, track and language are reused}
        {--delay=13 : Seconds between Gemini calls (5 RPM models need >= 13)}
        {--with-ats : Also run ATS scoring on each tailored result (one extra call per run)}
        {--summary-only : Only rebuild summary.md from the JSON files already saved today}';

    protected $description = 'Benchmark Gemini models on the real tailoring flow (uses database/benchmark.sqlite, never the real DB)';

    public function handle(GeminiClient $client): int
    {
        $dir = storage_path('app/benchmark/' . now()->toDateString());
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        if ($this->option('summary-only')) {
            return $this->writeSummary($dir);
        }

        if (!$this->useDatabaseCopy()) {
            return self::FAILURE;
        }

        // Benchmark each model alone: no fallback, and at most one overload retry (no forced hammering).
        config(['services.gemini.fallback_models' => []]);
        $client->overloadBackoff = [10];

        $models = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('models')))));
        $jdIds = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('jd')))));
        $delay = max(0, (int) $this->option('delay'));
        $first = true;

        foreach ($jdIds as $jdId) {
            $source = GeneratedCv::find($jdId);
            if (!$source) {
                $this->error("generated_cv #{$jdId} tidak ada.");
                continue;
            }

            foreach ($models as $model) {
                if (!$first) {
                    Sleep::sleep($delay);
                }
                $first = false;

                $this->line("→ {$model} × JD #{$jdId} ({$source->track}) ...");
                $result = $this->runOne($client, $source, $model, $delay);
                $base = $dir . '/' . str_replace(['@', '/'], ['_', '_'], $model) . "_jd{$jdId}";
                file_put_contents("{$base}.json", json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                file_put_contents("{$base}.txt", $this->cvText($result));
                $this->line('  ' . $result['metrics']['status'] . ' · ' . $result['metrics']['seconds'] . 's · HTTP ' . json_encode($result['metrics']['http']));
            }
        }

        return $this->writeSummary($dir);
    }

    /** Point the default sqlite connection at a fresh copy so the real data is never written. */
    protected function useDatabaseCopy(): bool
    {
        $source = database_path('database.sqlite');
        $copy = database_path('benchmark.sqlite');

        if (config('database.default') !== 'sqlite' || !is_file($source)) {
            $this->error('Benchmark hanya mendukung koneksi sqlite dengan database/database.sqlite.');

            return false;
        }

        copy($source, $copy);
        config(['database.connections.sqlite.database' => $copy]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        if (realpath(DB::connection()->getDatabaseName()) !== realpath($copy)) {
            $this->error('Gagal pindah ke database salinan; benchmark dibatalkan.');

            return false;
        }
        $this->info('Memakai salinan database: database/benchmark.sqlite');

        return true;
    }

    protected function runOne(GeminiClient $client, GeneratedCv $source, string $model, int $delay): array
    {
        $cv = GeneratedCv::create([
            'job_description' => $source->job_description,
            'target_position' => $source->target_position,
            'output_language' => $source->output_language ?? 'id',
            'track' => $source->track,
            'ai_model' => $model,
            'status' => CvStatus::Pending,
        ]);

        $client->resetLog();
        $t0 = microtime(true);
        app(TailoringEngine::class)->generate($cv);
        $seconds = round(microtime(true) - $t0, 1);
        $cv->refresh();
        $tailorLog = $client->log;

        $ats = null;
        if ($this->option('with-ats') && $cv->status === CvStatus::Review) {
            $cv->tailored_cv_final = ['tailored_cv' => $cv->tailored_cv_raw['tailored_cv']];
            $cv->save();
            Sleep::sleep($delay);
            $client->resetLog();
            app(ATSScoringEngine::class)->score($cv);
            $cv->refresh();
            $ats = ['score' => $cv->ats_score, 'log' => $client->log];
        }

        return [
            'model' => $model,
            'jd' => $source->id,
            'track' => $source->track,
            'target_position' => $source->target_position,
            'benchmark_cv_id' => $cv->id,
            'metrics' => $this->metrics($cv, $tailorLog, $seconds, $ats),
            'http_log' => $tailorLog,
            'tailored_cv_raw' => $cv->tailored_cv_raw,
            'ats' => $ats,
        ];
    }

    protected function metrics(GeneratedCv $cv, array $log, float $seconds, ?array $ats): array
    {
        $raw = $cv->tailored_cv_raw ?? [];
        $tailored = $raw['tailored_cv'] ?? [];
        $meta = $raw['meta'] ?? [];
        $error = (string) ($raw['error'] ?? '');
        $ok = $cv->status === CvStatus::Review;

        $issues = [];
        if ($ok) {
            $engine = app(TailoringEngine::class);
            $master = app(MasterProfileFormatter::class)->toTailoringPayload($cv->track)['master_profile'];
            $collect = new \ReflectionMethod($engine, 'collectFaithfulnessIssues');
            foreach ($collect->invoke($engine, $master, $raw, $cv->output_language) as $issue) {
                $issues[$issue['type']] = ($issues[$issue['type']] ?? 0) + 1;
            }
        }

        $opsIds = Experience::where('track', 'ops')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $kaiLeak = $cv->track === 'dev'
            ? count(array_filter($tailored['experiences'] ?? [], fn ($e) => in_array((string) ($e['source_id'] ?? ''), $opsIds, true) || stripos((string) ($e['company'] ?? ''), 'KAI') !== false))
            : null;

        $http = [];
        $tokens = ['input' => 0, 'output' => 0, 'thinking' => 0];
        foreach ($log as $entry) {
            $http[(string) $entry['status']] = ($http[(string) $entry['status']] ?? 0) + 1;
            $tokens['input'] += (int) ($entry['usage']['promptTokenCount'] ?? 0);
            $tokens['output'] += (int) ($entry['usage']['candidatesTokenCount'] ?? 0);
            $tokens['thinking'] += (int) ($entry['usage']['thoughtsTokenCount'] ?? 0);
        }

        return [
            'status' => $cv->status->value,
            'first_pass_valid' => $ok && empty($meta['faithfulness_retry']['attempted']),
            'faithfulness_retry' => !empty($meta['faithfulness_retry']['attempted']) ? (($meta['faithfulness_retry']['applied'] ?? false) ? 'applied' : ($meta['faithfulness_retry']['reason'] ?? 'rejected')) : 'none',
            'hard_constraint_error' => str_contains($error, 'ID Fabrikasi'),
            'error' => $error !== '' ? mb_substr($error, 0, 300) : null,
            'issues' => $issues,
            'overclaim' => ($issues['overclaim'] ?? 0) + ($issues['tech'] ?? 0) + ($issues['skill'] ?? 0),
            'numbers_verbs' => ($issues['number_ungrounded'] ?? 0) + ($issues['number_drift'] ?? 0) + ($issues['verb_drift'] ?? 0),
            'generic' => $issues['generic'] ?? 0,
            'summary_claim' => $issues['summary_claim'] ?? 0,
            'warnings' => count($raw['warnings'] ?? []),
            'projects' => count($tailored['projects'] ?? []),
            'projects_capped' => count($meta['projects_capped'] ?? []),
            'kai_leak' => $kaiLeak,
            'seconds' => $seconds,
            'http' => $http,
            'tokens' => $tokens,
            'ats_score' => $ats['score']['score']['match_percentage'] ?? null,
        ];
    }

    protected function cvText(array $result): string
    {
        $raw = $result['tailored_cv_raw'] ?? [];
        $cv = $raw['tailored_cv'] ?? null;
        $out = ["MODEL: {$result['model']}  JD #{$result['jd']} ({$result['track']}) {$result['target_position']}", ''];

        if ($cv === null) {
            return implode("\n", array_merge($out, ['GAGAL: ' . ($raw['error'] ?? '?')])) . "\n";
        }

        $out[] = 'HEADLINE: ' . ($raw['headline'] ?? '');
        $out[] = '';
        $out[] = 'RINGKASAN:';
        $out[] = (string) ($cv['summary'] ?? '');
        foreach (['experiences' => 'PENGALAMAN', 'projects' => 'PROYEK'] as $key => $label) {
            $out[] = '';
            $out[] = "{$label}:";
            foreach ($cv[$key] ?? [] as $entry) {
                $out[] = '* ' . trim(($entry['position'] ?? $entry['name'] ?? '') . ' | ' . ($entry['company'] ?? implode(', ', (array) ($entry['tech_stack'] ?? []))), ' |');
                foreach ($entry['bullet_points'] ?? [] as $b) {
                    $out[] = '  - ' . (is_array($b) ? ($b['content'] ?? '') : $b);
                }
            }
        }
        $out[] = '';
        $out[] = 'KEAHLIAN:';
        foreach ($cv['skills_highlighted'] ?? [] as $group) {
            $out[] = '* ' . ($group['category'] ?? '') . ': ' . implode(', ', (array) ($group['skills'] ?? []));
        }
        foreach (['gaps' => 'GAPS', 'warnings' => 'WARNINGS'] as $key => $label) {
            $out[] = '';
            $out[] = "{$label}:";
            foreach ($raw[$key] ?? [] as $line) {
                $out[] = '- ' . $line;
            }
        }

        return implode("\n", $out) . "\n";
    }

    protected function writeSummary(string $dir): int
    {
        $rows = [];
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $r = json_decode((string) file_get_contents($file), true);
            if (!isset($r['metrics'])) {
                continue;
            }
            $m = $r['metrics'];
            $rows[] = [
                $r['model'], "#{$r['jd']} {$r['track']}", $m['status'],
                $m['first_pass_valid'] ? 'ya' : 'tidak', $m['faithfulness_retry'], $m['hard_constraint_error'] ? 'ya' : '-',
                $m['overclaim'], $m['numbers_verbs'], $m['generic'], $m['summary_claim'], $m['warnings'],
                $m['projects'] . ($m['projects_capped'] ? " (-{$m['projects_capped']})" : ''),
                $m['kai_leak'] ?? '-', $m['seconds'],
                implode(' ', array_map(fn ($k, $v) => "{$k}×{$v}", array_keys($m['http']), $m['http'])),
                "{$m['tokens']['input']}/{$m['tokens']['output']}/{$m['tokens']['thinking']}",
                $m['ats_score'] ?? '-',
            ];
        }

        $headers = ['model', 'JD', 'status', 'lolos 1x', 'retry', 'hard err', 'overclaim', 'angka/verb', 'generik', 'klaim summary', 'warning', 'proyek (dipangkas)', 'KAI bocor', 'detik', 'HTTP', 'token in/out/think', 'ATS'];
        $md = '# Benchmark model — ' . basename($dir) . "\n\n| " . implode(' | ', $headers) . " |\n|" . str_repeat(' --- |', count($headers)) . "\n";
        foreach ($rows as $row) {
            $md .= '| ' . implode(' | ', array_map(fn ($v) => str_replace('|', '/', (string) $v), $row)) . " |\n";
        }
        file_put_contents($dir . '/summary.md', $md);

        $this->table($headers, $rows);
        $this->info("Ringkasan: {$dir}/summary.md");

        return self::SUCCESS;
    }
}
