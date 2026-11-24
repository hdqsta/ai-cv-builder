<?php

namespace App\Services;

use App\Enums\CvStatus;
use App\Models\GeneratedCv;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class TailoringEngine
{
    public const OPS_MAX_PROJECTS = 2;

    public function __construct(
        protected MasterProfileFormatter $formatter
    ) {}

    /**
     * Generate a tailored CV using Gemini AI and validate hard constraints.
     *
     * @param GeneratedCv $generatedCv
     * @return void
     */
    public function generate(GeneratedCv $generatedCv): void
    {
        set_time_limit(180);
        ini_set('max_execution_time', '180');

        // 1. Mark status as Tailoring before making API request
        $generatedCv->status = CvStatus::Tailoring;
        $generatedCv->save();

        $payload = $this->formatter->toTailoringPayload($generatedCv->track);
        $masterProfile = $payload['master_profile'];
        $jobDescription = $generatedCv->job_description;

        $apiKey = config('services.gemini.key');
        $model = $generatedCv->ai_model
            ?? config('services.gemini.tailoring_model')
            ?? config('services.gemini.model', 'gemini-3.1-flash-lite');

        // Handle local/test mock mode when credentials are missing or mock
        if (empty($apiKey) || $apiKey === 'mock') {
            $this->handleMockGeneration($generatedCv, $masterProfile);
            return;
        }

        $generatedCv->is_mock = false;

        $outputLanguage = $generatedCv->output_language ?? 'id';
        $customInstructions = trim((string) ($generatedCv->custom_instructions ?? ''));
        $prompt = $this->buildSystemPrompt($masterProfile, $jobDescription, $outputLanguage, $customInstructions, (string) $generatedCv->track);

        $call = $this->callGemini($prompt, $model, (string) $apiKey);
        if ($call['error'] !== null) {
            $this->markAsFailed($generatedCv, $call['error']);
            return;
        }
        $textResult = $call['text'];

        if (empty($textResult)) {
            $this->markAsFailed($generatedCv, "AI Gemini mengembalikan respon kosong.");
            return;
        }

        // 2. Response Handling & Markdown Code Block Stripping
        [$decoded, $textResult, $jsonError] = $this->parseAiJson($textResult);
        if ($decoded === null) {
            $this->markAsFailed($generatedCv, "Respon AI Gemini bukan JSON yang valid: " . $jsonError, [
                'raw_response' => substr($textResult, 0, 2000),
            ]);
            return;
        }

        // 3. Hard Constraint ID Validation
        $validationResult = $this->validateHardConstraints($masterProfile, $decoded);
        if (!$validationResult['valid']) {
            $this->markAsFailed($generatedCv, "Terdeteksi ID Fabrikasi/Halusinasi dari AI: " . implode(', ', $validationResult['errors']), [
                'ai_output' => $decoded,
                'invalid_ids' => $validationResult['invalid_ids'],
            ]);
            return;
        }

        // 3.5. Deterministic Faithfulness Validation (generic filler, overclaims, verb drift, number context).
        //      If retryable issues are found, ONE automatic correction retry is made (never a loop).
        $retryMeta = null;
        $retryable = $this->retryableIssues($this->collectFaithfulnessIssues($masterProfile, $decoded, $outputLanguage));
        if ($retryable !== []) {
            $scoreBefore = $this->issueScore($retryable);
            $retryMeta = [
                'attempted' => true,
                'applied' => false,
                'issues_before' => count($retryable),
                'skor_before' => $scoreBefore,
            ];

            $retried = $this->retryTailoring($prompt, $decoded, $retryable, $model, (string) $apiKey, $masterProfile, $outputLanguage);

            if (isset($retried['reason'])) {
                // api_error | invalid_json | invalid_ids: the first output is kept.
                $retryMeta['reason'] = $retried['reason'];
                $retryMeta['issues_after'] = count($retryable);
                $retryMeta['skor_after'] = $scoreBefore;
            } else {
                $scoreAfter = $this->issueScore($retried['issues']);
                $retryMeta['skor_after'] = $scoreAfter;
                $retryMeta['issues_after'] = count($retried['issues']);

                // Accept when the weighted score is not worse AND generic filler did not increase.
                if ($scoreAfter <= $scoreBefore
                    && $this->countIssuesOfType($retried['issues'], 'generic') <= $this->countIssuesOfType($retryable, 'generic')) {
                    $decoded = $retried['decoded'];
                    $retryMeta['applied'] = true;
                } else {
                    $retryMeta['reason'] = 'not_better';
                    $retryMeta['issues_after'] = count($retryable);
                    $retryMeta['skor_after_rejected'] = $scoreAfter;
                    $retryMeta['skor_after'] = $scoreBefore;
                }
            }
        }

        // 3.6. Deterministic clean-up of generic filler that survived (summary only).
        $sanitized = $this->sanitizeGenericSummary($masterProfile, $decoded);
        $decoded = $sanitized['decoded'];

        // 3.7. Finished projects/experiences: base-form opening verbs => past tense (safe list only).
        $tense = $this->normalizeBulletTense($decoded);
        $decoded = $tense['decoded'];

        // 3.8. Ops track: keep at most OPS_MAX_PROJECTS projects, in the AI's relevance order.
        $capped = $this->capProjectsForTrack($generatedCv->track, $decoded);
        $decoded = $capped['decoded'];

        $warnings = $this->checkFaithfulness($masterProfile, $decoded, $outputLanguage);
        $decoded['warnings'] = $warnings;

        // Extract headline if provided and update target_position if currently blank or generic
        if (!empty($decoded['headline']) && (empty($generatedCv->target_position) || $generatedCv->target_position === 'IT Generalist')) {
            $generatedCv->target_position = $decoded['headline'];
        }

        // Add metadata
        if (!isset($decoded['meta'])) {
            $decoded['meta'] = [
                'model_used' => $model,
                'generated_at' => now()->toIso8601String(),
            ];
        }
        $decoded['meta']['custom_instructions'] = $customInstructions !== '' ? $customInstructions : null;
        if ($retryMeta !== null) {
            $decoded['meta']['faithfulness_retry'] = $retryMeta;
        }
        if ($sanitized['changes'] !== []) {
            $decoded['meta']['sanitized'] = $sanitized['changes'];
        }
        if ($tense['changes'] !== []) {
            $decoded['meta']['tense_normalized'] = $tense['changes'];
        }
        if ($capped['dropped'] !== []) {
            $decoded['meta']['projects_capped'] = $capped['dropped'];
            $decoded['warnings'] = array_values(array_unique(array_merge(
                $decoded['warnings'],
                $this->projectsMetaWarnings($decoded['meta'], $decoded['tailored_cv'] ?? [])
            )));
        }

        // 4. Save successful tailored CV raw output
        $generatedCv->tailored_cv_raw = $decoded;
        $generatedCv->status = CvStatus::Review;
        $generatedCv->save();
    }

    /**
     * Tailor (translate + reframe) specific Master Profile projects for one session.
     *
     * Used when the user reselects projects in the review form or asks to re-tailor the
     * existing ones, so added projects follow the CV output language and target JD
     * instead of being pasted verbatim from the Master Profile.
     *
     * Never fails silently: a project the AI could not tailor is returned with its Master Profile
     * text (so nothing is lost) AND listed in `failed`, recorded in meta.projects_untranslated and
     * surfaced as a visible warning on the review page.
     *
     * @param  array<int, array<string, mixed>>  $masterProjects  Master profile project payloads.
     * @return array{projects: array<int, array<string, mixed>>, failed: array<string, array{name: string, reason: string}>}
     */
    public function tailorProjects(GeneratedCv $generatedCv, array $masterProjects): array
    {
        set_time_limit(180);

        $masterProjects = array_values(array_filter($masterProjects));

        if ($masterProjects === []) {
            return ['projects' => [], 'failed' => []];
        }

        $outputLanguage = $generatedCv->output_language ?? 'id';
        $apiKey = config('services.gemini.key');

        if (empty($apiKey) || $apiKey === 'mock') {
            // Mock bullets must never reach an exported CV: flag the whole session.
            $generatedCv->is_mock = true;
            $generatedCv->save();

            return ['projects' => $this->mockTailoredProjects($masterProjects, $outputLanguage), 'failed' => []];
        }

        $model = $generatedCv->ai_model
            ?? config('services.gemini.tailoring_model')
            ?? config('services.gemini.model', 'gemini-3.1-flash-lite');

        $prompt = $this->buildProjectTailoringPrompt($masterProjects, (string) $generatedCv->job_description, $outputLanguage);
        $masterProfile = $this->formatter->toTailoringPayload($generatedCv->track)['master_profile'];

        $call = $this->callGemini($prompt, $model, (string) $apiKey);
        if ($call['error'] !== null || empty($call['text'])) {
            return $this->failAllProjects($generatedCv, $masterProjects, 'api_error');
        }

        [$decoded] = $this->parseAiJson($call['text']);
        if ($decoded === null || !is_array($decoded['projects'] ?? null)) {
            return $this->failAllProjects($generatedCv, $masterProjects, 'invalid_json');
        }

        $masterById = [];
        foreach ($masterProjects as $master) {
            $masterById[(string) ($master['id'] ?? '')] = $master;
        }

        $firstById = $this->indexProjectsBySourceId($decoded['projects']);

        // Same checks as generate(): generic filler, overclaims, verb/number drift, unsupported tech.
        $before = [];
        foreach ($masterById as $id => $master) {
            if (isset($firstById[$id])) {
                $before[$id] = $this->retryableIssues($this->projectIssues($masterProfile, $master, $firstById[$id], $outputLanguage));
            }
        }

        $chosen = $firstById;
        $meta = [];
        foreach ($before as $id => $issues) {
            $score = $this->issueScore($issues);
            $meta[$id] = ['attempted' => false, 'applied' => false, 'skor_before' => $score, 'skor_after' => $score];
        }

        $flagged = array_filter($before, fn (array $issues) => $issues !== []);

        if ($flagged !== []) {
            // ONE correction retry for the whole batch (never a loop); accepted per project.
            $retryProjects = $this->retryProjects($prompt, $firstById, $flagged, $model, (string) $apiKey);

            foreach ($flagged as $id => $issuesBefore) {
                $meta[$id]['attempted'] = true;
                $meta[$id]['issues_before'] = count($issuesBefore);
                $meta[$id]['issues_after'] = count($issuesBefore);

                if (isset($retryProjects['reason'])) {
                    $meta[$id]['reason'] = $retryProjects['reason'];
                    continue;
                }

                if (!isset($retryProjects['projects'][$id])) {
                    $meta[$id]['reason'] = 'invalid_ids'; // project missing from the retry output
                    continue;
                }

                $issuesAfter = $this->retryableIssues(
                    $this->projectIssues($masterProfile, $masterById[$id], $retryProjects['projects'][$id], $outputLanguage)
                );
                $scoreAfter = $this->issueScore($issuesAfter);

                if ($scoreAfter <= $meta[$id]['skor_before']
                    && $this->countIssuesOfType($issuesAfter, 'generic') <= $this->countIssuesOfType($issuesBefore, 'generic')) {
                    $chosen[$id] = $retryProjects['projects'][$id];
                    $meta[$id]['applied'] = true;
                    $meta[$id]['skor_after'] = $scoreAfter;
                    $meta[$id]['issues_after'] = count($issuesAfter);
                } else {
                    $meta[$id]['reason'] = 'not_better';
                    $meta[$id]['skor_after_rejected'] = $scoreAfter;
                }
            }
        }

        $normalized = [];
        foreach ($this->normalizeTailoredProjects($masterProjects, array_values($chosen)) as $project) {
            $normalized[(string) $project['source_id']] = $project;
        }

        $projects = [];
        $failed = [];
        $sanitized = [];

        foreach ($masterProjects as $master) {
            $id = (string) ($master['id'] ?? '');

            if (!isset($normalized[$id])) {
                // Missing from the AI output or no usable bullet: keep source text, but say so.
                $failed[$id] = [
                    'name' => (string) ($master['name'] ?? ''),
                    'reason' => isset($firstById[$id]) ? 'no_valid_bullets' : 'missing_in_output',
                ];
                $projects[] = $this->verbatimProject($master);
                continue;
            }

            [$project, $log] = $this->sanitizeProjectBullets($master, $normalized[$id]);

            // Projects are finished work: base-form opening verbs become past tense (safe list only).
            foreach ($project['bullet_points'] as $b => $bullet) {
                [$content, $changed] = $this->toPastTenseBullet((string) $bullet['content']);
                if ($changed) {
                    $log[] = [
                        'source_id' => $id,
                        'source_bullet_id' => (string) $bullet['source_bullet_id'],
                        'action' => 'tense_fixed',
                        'before' => (string) $bullet['content'],
                        'after' => $content,
                    ];
                    $project['bullet_points'][$b]['content'] = $content;
                }
            }

            $projects[] = $project;
            array_push($sanitized, ...$log);
        }

        $this->recordProjectsMeta($generatedCv, [
            'retry' => $meta,
            'failed' => $failed,
            'sanitized' => $sanitized,
            'project_ids' => array_keys($masterById),
        ]);

        return ['projects' => $projects, 'failed' => $failed];
    }

    /**
     * AI call failed for the whole batch: return source text for every project, flagged as untranslated.
     */
    protected function failAllProjects(GeneratedCv $generatedCv, array $masterProjects, string $reason): array
    {
        $failed = [];
        $meta = [];
        foreach ($masterProjects as $master) {
            $id = (string) ($master['id'] ?? '');
            $failed[$id] = ['name' => (string) ($master['name'] ?? ''), 'reason' => $reason];
            $meta[$id] = ['attempted' => false, 'applied' => false, 'reason' => $reason, 'skor_before' => null, 'skor_after' => null];
        }

        $this->recordProjectsMeta($generatedCv, [
            'retry' => $meta,
            'failed' => $failed,
            'sanitized' => [],
            'project_ids' => array_keys($failed),
        ]);

        return [
            'projects' => array_map(fn (array $master) => $this->verbatimProject($master), $masterProjects),
            'failed' => $failed,
        ];
    }

    /**
     * Master Profile project in the tailored shape, untouched (last-resort fallback).
     */
    protected function verbatimProject(array $master): array
    {
        return [
            'source_id' => (string) ($master['id'] ?? ''),
            'name' => (string) ($master['name'] ?? ''),
            'tech_stack' => array_values(array_map('strval', (array) ($master['tech_stack'] ?? []))),
            'bullet_points' => $this->verbatimProjectBullets($master),
        ];
    }

    /**
     * Remove generic filler from project bullets. A bullet whose cleaned form would read unnaturally
     * (fragment / imperative) falls back to its source bullet text instead of being guessed.
     *
     * @return array{0: array, 1: array<int, array<string, string>>}
     */
    protected function sanitizeProjectBullets(array $master, array $project): array
    {
        $sources = [];
        foreach ($master['bullet_points'] ?? [] as $bullet) {
            $sources[(string) ($bullet['id'] ?? '')] = (string) ($bullet['content'] ?? '');
        }

        $log = [];
        foreach ($project['bullet_points'] as $i => $bullet) {
            $content = (string) $bullet['content'];
            $lower = mb_strtolower($content);
            $found = array_values(array_filter(
                array_keys($this->genericPhrases()),
                fn (string $phrase) => str_contains($lower, $phrase)
            ));

            if ($found === []) {
                continue;
            }

            $cleaned = $this->cleanGenericSentence($content);
            $entry = [
                'source_id' => (string) $project['source_id'],
                'source_bullet_id' => (string) $bullet['source_bullet_id'],
                'phrase' => implode(', ', $found),
                'before' => $content,
            ];

            if ($cleaned === null || mb_strlen($cleaned) < 6) {
                $project['bullet_points'][$i]['content'] = $sources[(string) $bullet['source_bullet_id']] ?? $content;
                $log[] = $entry + ['action' => 'bullet_fallback', 'after' => $project['bullet_points'][$i]['content']];
            } else {
                $project['bullet_points'][$i]['content'] = $cleaned;
                $log[] = $entry + ['action' => 'removed_phrase', 'after' => $cleaned];
            }
        }

        return [$project, $log];
    }

    /**
     * Index AI project entries by source_id (first occurrence wins).
     *
     * @return array<string, array>
     */
    protected function indexProjectsBySourceId(array $projects): array
    {
        $indexed = [];
        foreach ($projects as $project) {
            if (is_array($project)) {
                $indexed[(string) ($project['source_id'] ?? '')] ??= $project;
            }
        }

        return $indexed;
    }

    /**
     * Retryable faithfulness findings for ONE tailored project (same checks as generate()).
     */
    protected function projectIssues(array $masterProfile, array $masterProject, array $tailoredProject, ?string $outputLanguage): array
    {
        $issues = $this->projectStructureIssues($masterProject, $tailoredProject);

        return array_merge($issues, $this->collectFaithfulnessIssues(
            $masterProfile,
            ['tailored_cv' => ['summary' => '', 'experiences' => [], 'skills_highlighted' => [], 'projects' => [$tailoredProject]]],
            $outputLanguage
        ));
    }

    /**
     * Bullet-structure rules for a tailored project: every bullet needs a valid, unique
     * source_bullet_id and there can never be more bullets than the source project has.
     */
    protected function projectStructureIssues(array $masterProject, array $tailoredProject): array
    {
        $label = (string) ($tailoredProject['name'] ?? $masterProject['name'] ?? $masterProject['id'] ?? '?');
        $validIds = array_map('strval', array_column($masterProject['bullet_points'] ?? [], 'id'));
        $bullets = is_array($tailoredProject['bullet_points'] ?? null) ? $tailoredProject['bullet_points'] : [];

        $issues = [];
        $add = function (string $message, string $location, string $phrase = '') use (&$issues) {
            $issues[] = ['type' => 'structure', 'message' => $message, 'location' => $location, 'phrase' => $phrase];
        };

        $seen = [];
        foreach ($bullets as $bullet) {
            $id = is_array($bullet) ? (string) ($bullet['source_bullet_id'] ?? '') : '';
            $loc = "projects[{$label}] bullet #{$id}";

            if (!in_array($id, $validIds, true)) {
                $add("Bullet tanpa source_bullet_id yang valid ('{$id}'): setiap bullet hasil WAJIB membawa id bullet source yang ada.", $loc, $id);
            } elseif (isset($seen[$id])) {
                $add("source_bullet_id '{$id}' dipakai lebih dari satu kali: satu source bullet hanya boleh menjadi satu bullet.", $loc, $id);
            }
            $seen[$id] = true;

            if (trim((string) (is_array($bullet) ? ($bullet['content'] ?? '') : '')) === '') {
                $add('Bullet kosong.', $loc, $id);
            }
        }

        if (count($bullets) > count($validIds)) {
            $add('Jumlah bullet (' . count($bullets) . ') melebihi jumlah bullet source (' . count($validIds) . '); jangan menambah bullet atau memecah satu bullet menjadi beberapa.', "projects[{$label}]", (string) count($bullets));
        }

        return $issues;
    }

    /**
     * One correction call for the projects that failed the checks.
     *
     * @param  array<string, array>  $firstById  First AI output per source_id.
     * @param  array<string, array>  $flagged    Retryable issues per source_id.
     * @return array{projects: array<string, array>}|array{reason: string}
     */
    protected function retryProjects(string $prompt, array $firstById, array $flagged, string $model, string $apiKey): array
    {
        $allIssues = array_merge(...array_values($flagged));
        $correction = $this->buildCorrectionPrompt($prompt, ['projects' => array_values($firstById)], $allIssues);

        $call = $this->callGemini($correction, $model, $apiKey);
        if ($call['error'] !== null || empty($call['text'])) {
            return ['reason' => 'api_error'];
        }

        [$decoded] = $this->parseAiJson($call['text']);
        if ($decoded === null || !is_array($decoded['projects'] ?? null)) {
            return ['reason' => 'invalid_json'];
        }

        return ['projects' => $this->indexProjectsBySourceId($decoded['projects'])];
    }

    /**
     * Merge per-project QA metadata into tailored_cv_raw.meta.
     *
     * @param  array{retry?: array, failed?: array, sanitized?: array, project_ids?: array}  $sections
     */
    protected function recordProjectsMeta(GeneratedCv $generatedCv, array $sections): void
    {
        $raw = $generatedCv->tailored_cv_raw ?? [];
        $meta = $raw['meta'] ?? [];
        $ids = array_map('strval', $sections['project_ids'] ?? []);

        if (!empty($sections['retry'])) {
            $meta['projects_faithfulness_retry'] = array_replace($meta['projects_faithfulness_retry'] ?? [], $sections['retry']);
        }

        // Projects tailored in this run replace their old "untranslated" / "sanitized" records.
        $untranslated = $meta['projects_untranslated'] ?? [];
        foreach ($ids as $id) {
            unset($untranslated[$id]);
        }
        $untranslated = array_replace($untranslated, $sections['failed'] ?? []);
        if ($untranslated !== []) {
            $meta['projects_untranslated'] = $untranslated;
        } else {
            unset($meta['projects_untranslated']);
        }

        $sanitized = array_values(array_filter(
            $meta['projects_sanitized'] ?? [],
            fn (array $entry) => !in_array((string) ($entry['source_id'] ?? ''), $ids, true)
        ));
        $sanitized = array_merge($sanitized, $sections['sanitized'] ?? []);
        if ($sanitized !== []) {
            $meta['projects_sanitized'] = $sanitized;
        } else {
            unset($meta['projects_sanitized']);
        }

        $raw['meta'] = $meta;
        $generatedCv->tailored_cv_raw = $raw;
        $generatedCv->save();
    }

    /**
     * Re-tailor every Key Project of a session from the Master Profile (in-place).
     *
     * Returns false when there is nothing to do or the AI call fails, so callers can
     * surface an actionable message instead of silently keeping the old wording.
     */
    public function retailorSessionProjects(GeneratedCv $generatedCv): bool
    {
        $tailored = $generatedCv->tailored_cv_final['tailored_cv']
            ?? $generatedCv->tailored_cv_raw['tailored_cv']
            ?? [];

        $projects = $tailored['projects'] ?? [];

        if ($projects === []) {
            return false;
        }

        $sourceIds = array_values(array_unique(array_filter(array_map(
            fn ($project) => (string) ($project['source_id'] ?? ''),
            $projects
        ))));

        if ($sourceIds === []) {
            return false;
        }

        $masterProjects = collect($this->formatter->toTailoringPayload($generatedCv->track)['master_profile']['projects'] ?? [])
            ->filter(fn ($project) => in_array((string) ($project['id'] ?? ''), $sourceIds, true))
            ->values()
            ->all();

        if ($masterProjects === []) {
            return false;
        }

        $result = $this->tailorProjects($generatedCv, $masterProjects);

        // Projects the AI could not tailor keep their current wording (and get a visible warning).
        $retailored = array_values(array_filter(
            $result['projects'],
            fn (array $project) => !isset($result['failed'][(string) $project['source_id']])
        ));

        if ($retailored === []) {
            return false;
        }

        $bySourceId = collect($retailored)->keyBy(fn ($project) => (string) $project['source_id']);

        $merged = [];
        foreach ($projects as $project) {
            $merged[] = $bySourceId->get((string) ($project['source_id'] ?? ''), $project);
        }

        $mergedIds = array_map(fn ($project) => (string) ($project['source_id'] ?? ''), $merged);
        foreach ($retailored as $project) {
            if (!in_array((string) $project['source_id'], $mergedIds, true)) {
                $merged[] = $project;
            }
        }

        $capped = $this->capProjectsForTrack($generatedCv->track, ['tailored_cv' => ['projects' => $merged]]);
        $merged = $capped['decoded']['tailored_cv']['projects'];
        if ($capped['dropped'] !== []) {
            $raw = $generatedCv->tailored_cv_raw ?? [];
            $raw['meta']['projects_capped'] = $capped['dropped'];
            $generatedCv->tailored_cv_raw = $raw;
        }

        $final = $generatedCv->tailored_cv_final;

        if (!empty($final['tailored_cv'])) {
            $final['tailored_cv']['projects'] = $merged;
        } else {
            $final = ['tailored_cv' => array_merge($tailored, ['projects' => $merged])];
        }

        $generatedCv->tailored_cv_final = $final;
        $generatedCv->save();

        $this->refreshWarnings($generatedCv);

        return true;
    }

    /**
     * Recompute the deterministic QA warnings for a session from its current final content.
     *
     * @return array<int, string>
     */
    public function refreshWarnings(GeneratedCv $generatedCv): array
    {
        $tailored = $generatedCv->tailored_cv_final['tailored_cv']
            ?? $generatedCv->tailored_cv_raw['tailored_cv']
            ?? [];

        $raw = $generatedCv->tailored_cv_raw ?? [];

        if ($raw === [] || $tailored === []) {
            return [];
        }

        $masterProfile = $this->formatter->toTailoringPayload($generatedCv->track)['master_profile'];
        $raw['warnings'] = array_values(array_unique(array_merge(
            $this->checkFaithfulness(
                $masterProfile,
                ['tailored_cv' => $tailored],
                $generatedCv->output_language ?? 'id'
            ),
            $this->projectsMetaWarnings($raw['meta'] ?? [], $tailored)
        )));

        $generatedCv->tailored_cv_raw = $raw;
        $generatedCv->save();

        return $raw['warnings'];
    }

    /**
     * Visible warnings for projects the AI could not tailor and bullets that fell back to source text.
     * Only projects still present in the CV are reported.
     *
     * @return array<int, string>
     */
    protected function projectsMetaWarnings(array $meta, array $tailored): array
    {
        $present = array_map(fn ($p) => (string) ($p['source_id'] ?? ''), $tailored['projects'] ?? []);
        $warnings = [];

        foreach ($meta['projects_untranslated'] ?? [] as $id => $info) {
            if (!in_array((string) $id, $present, true)) {
                continue;
            }

            $name = (string) ($info['name'] ?? $id);
            $reason = (string) ($info['reason'] ?? '');
            $why = in_array($reason, ['api_error', 'invalid_json'], true)
                ? 'panggilan AI gagal'
                : "hasil AI tidak valid ({$reason})";

            $warnings[] = "Proyek {$name} belum diterjemahkan karena {$why}; teks Master Profile dipertahankan apa adanya. Klik \"Tailor Ulang Key Projects\" untuk mencoba lagi.";
        }

        $cappedNames = array_column(array_filter(
            (array) ($meta['projects_capped'] ?? []),
            fn ($p) => !in_array((string) ($p['source_id'] ?? ''), $present, true)
        ), 'name');
        if ($cappedNames !== []) {
            $warnings[] = 'Track ops: maksimal ' . self::OPS_MAX_PROJECTS . ' proyek, jadi proyek berikut dipangkas otomatis: ' . implode(', ', $cappedNames) . '.';
        }

        foreach ($meta['projects_sanitized'] ?? [] as $entry) {
            if (($entry['action'] ?? '') === 'bullet_fallback' && in_array((string) ($entry['source_id'] ?? ''), $present, true)) {
                $warnings[] = "Bullet proyek #{$entry['source_bullet_id']} memuat frasa generik yang tidak bisa dibersihkan otomatis; teks source dipakai (mungkin belum diterjemahkan).";
            }
        }

        return $warnings;
    }

    /**
     * Prompt used to re-tailor a subset of projects (keep ids, translate, align to the JD).
     */
    protected function buildProjectTailoringPrompt(array $masterProjects, string $jobDescription, string $outputLanguage = 'id'): string
    {
        $projectsJson = json_encode($masterProjects, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $languageInstruction = $outputLanguage === 'en'
            ? 'English. EVERY human-readable value (project name wording, bullet content) MUST be in English.'
            : 'Bahasa Indonesia. Setiap kalimat pada bullet harus berbahasa Indonesia (istilah teknis standar boleh tetap Inggris).';

        return <<<PROMPT
You are an expert ATS CV Tailoring Engine. Re-write the Master Profile projects below so they fit the target Job Description and the required output language.

OUTPUT LANGUAGE: {$languageInstruction}

STRICT RULES:
1. `source_id` and every `source_bullet_id` MUST be copied EXACTLY from the input. Never invent ids or new entities.
2. Stay 100% faithful: do NOT invent numbers, metrics, tools, or achievements that are not present in the source project.
3. Translate/reframe every human-readable string into the output language. A project name containing Indonesian descriptive words MUST be translated (e.g. "SIMONA (Sistem Monitoring Aging Aktivasi)" -> "SIMONA (Service Activation Aging Monitoring System)"). Brand/product names (SIMONA, Firefly III, Telegram, Laravel, MySQL, Gemini) stay as-is.
4. NO generic filler ("proven ability", "proven track record", "highly motivated", "strong passion", "eager to contribute", "rapidly mastering"). Start each bullet with an action verb and keep it to one line.
   NO VERB DRIFT: never add a verb/activity absent from the source bullet (documented, designed, led, managed, architected, optimized, reduced, ...). Only re-order wording and pick JD keywords that match facts already in the source bullet. Keep numbers in the bullet they came from.
5. BULLET LIMIT: output AT MOST as many bullets as the source project has (a project with 2 source bullets gets 2 or fewer — never 3 or 4). One source bullet becomes one output bullet; never split a bullet, never merge bullets, never pull facts from another bullet. EVERY output bullet MUST carry a `source_bullet_id` copied from the input, and each `source_bullet_id` may be used only ONCE per project.
6. `tech_stack` may only contain technologies already listed for that project's `tech_stack` in the input.
6b. PAST TENSE: projects are finished work. In English start every bullet with a past-tense verb ("Built", "Developed", "Integrated", "Designed", "Implemented"), never a base form ("Build", "Develop", "Integrate").
7. Output ONLY valid JSON, no markdown fences, no commentary.

TARGET JOB DESCRIPTION:
{$jobDescription}

PROJECTS TO TAILOR (JSON):
{$projectsJson}

OUTPUT JSON FORMAT:
{"projects":[{"source_id":"...","name":"...","tech_stack":["..."],"bullet_points":[{"source_bullet_id":"...","content":"..."}]}]}
PROMPT;
    }

    /**
     * Keep only AI entries whose ids exist in the submitted projects, and never lose bullets.
     */
    protected function normalizeTailoredProjects(array $masterProjects, array $tailoredProjects): array
    {
        $masterById = [];
        foreach ($masterProjects as $project) {
            $masterById[(string) ($project['id'] ?? '')] = $project;
        }

        $normalized = [];

        foreach ($tailoredProjects as $project) {
            if (!is_array($project)) {
                continue;
            }

            $sourceId = (string) ($project['source_id'] ?? '');

            if (!isset($masterById[$sourceId])) {
                continue;
            }

            $master = $masterById[$sourceId];
            $validBulletIds = array_map('strval', array_column($master['bullet_points'] ?? [], 'id'));

            // Every bullet needs a valid source_bullet_id, each source is used at most once,
            // and the result can never be longer than the source project.
            $bullets = [];
            $used = [];
            foreach ($project['bullet_points'] ?? [] as $bullet) {
                $bulletId = (string) ($bullet['source_bullet_id'] ?? '');
                $content = trim((string) ($bullet['content'] ?? ''));

                if ($content === '' || !in_array($bulletId, $validBulletIds, true) || isset($used[$bulletId])) {
                    continue;
                }

                $used[$bulletId] = true;
                $bullets[] = [
                    'source_bullet_id' => $bulletId,
                    'content' => $content,
                ];
            }

            // No usable bullet: skip, so tailorProjects() reports it instead of silently pasting source text.
            if ($bullets === []) {
                continue;
            }

            $normalized[$sourceId] = [
                'source_id' => $sourceId,
                'name' => trim((string) ($project['name'] ?? '')) ?: (string) ($master['name'] ?? ''),
                'tech_stack' => $this->limitTechStack($project['tech_stack'] ?? null, (array) ($master['tech_stack'] ?? [])),
                'bullet_points' => array_slice($bullets, 0, max(1, count($validBulletIds))),
            ];
        }

        return array_values($normalized);
    }

    /**
     * tech_stack may only contain technologies already listed for the source project.
     */
    protected function limitTechStack(mixed $tailored, array $masterStack): array
    {
        $allowed = array_map(fn ($t) => mb_strtolower(trim((string) $t)), $masterStack);
        $kept = array_values(array_filter(
            array_map('strval', (array) $tailored),
            fn ($t) => in_array(mb_strtolower(trim($t)), $allowed, true)
        ));

        return $kept !== [] ? $kept : array_values(array_map('strval', $masterStack));
    }

    /**
     * Deterministic stand-in for local/test mode (no API key).
     */
    protected function mockTailoredProjects(array $masterProjects, string $outputLanguage): array
    {
        return array_map(function (array $project) use ($outputLanguage) {
            return [
                'source_id' => (string) ($project['id'] ?? ''),
                'name' => (string) ($project['name'] ?? ''),
                'tech_stack' => array_values((array) ($project['tech_stack'] ?? [])),
                'bullet_points' => array_map(fn (array $bullet) => [
                    'source_bullet_id' => (string) ($bullet['id'] ?? ''),
                    'content' => '[Tailored ' . $outputLanguage . '] ' . ($bullet['content'] ?? ''),
                ], $project['bullet_points'] ?? []),
            ];
        }, $masterProjects);
    }

    /**
     * Map master project payloads to the tailored shape without AI (last-resort fallback).
     */
    protected function verbatimProjectBullets(array $masterProject): array
    {
        return array_map(fn (array $bullet) => [
            'source_bullet_id' => (string) ($bullet['id'] ?? ''),
            'content' => (string) ($bullet['content'] ?? ''),
        ], $masterProject['bullet_points'] ?? []);
    }

    /**
     * Build system prompt for AI Tailoring.
     *
     * @param array  $masterProfile       Master profile payload (with source ids).
     * @param string $jobDescription      Raw target Job Description text.
     * @param string $outputLanguage      'id' or 'en'.
     * @param string $customInstructions  Optional extra instruction from the user ("prompt tambahan").
     * @param string $track               Session CV track: 'dev' (prompt unchanged) or 'ops' (adds rule 17).
     */
    protected function buildSystemPrompt(
        array $masterProfile,
        string $jobDescription,
        string $outputLanguage = 'id',
        string $customInstructions = '',
        string $track = 'dev'
    ): string {
        $masterProfileJson = json_encode($masterProfile, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($outputLanguage === 'en') {
            $langInstruction = "All human-readable text fields in the output (summary, bullet_points content) MUST be written entirely in English, regardless of the language used in the Job Description or Master Profile. Any Indonesian terms/jargon MUST be translated to appropriate professional English terms.";
        } else {
            $langInstruction = "All human-readable text fields in the output (summary, bullet_points content) MUST be written in Bahasa Indonesia, regardless of the language used in the Job Description title, headings, or any English terms/jargon found within it. Job titles or terms that are standard industry English terms MAY be kept in English if commonly used as-is in Indonesian professional context, but all sentences, descriptions, and summaries MUST be in Bahasa Indonesia.";
        }

        $todayDate = now()->toDateString();
        $firstEdu = $masterProfile['education'][0] ?? null;
        $eduNotes = !empty($firstEdu['notes']) ? $firstEdu['notes'] : '';
        $degree = !empty($firstEdu['degree']) ? $firstEdu['degree'] : 'D3 Manajemen Informatika';
        $eduStatus = "Lulusan {$degree}" . ($eduNotes ? " ({$eduNotes})" : " (Sudah Lulus / Berijazah Resmi)");

        $customInstructions = trim($customInstructions);
        if ($customInstructions === '') {
            $customInstructionsSection = "(none — the user did not add any extra instruction for this round).";
        } else {
            $customInstructionsSection = <<<INSTRUCTION
The user explicitly asked for this extra adjustment in this tailoring round (treat it as a wording/style request):
"""
{$customInstructions}
"""

HOW TO APPLY IT:
- Apply it by REWRITING the wording of `summary`, `headline` (only if genuinely relevant), the affected `bullet_points`, and/or `suggestions`, in the output language defined above.
- Integrate it naturally and professionally. NEVER paste the raw instruction text verbatim as a sentence inside the CV.
- Requests about attitude, motivation, or willingness (e.g. eagerness to learn new things, adaptability, growth mindset, curiosity) are ALLOWED: express them as an honest self-statement in `summary` (optionally echoed in `suggestions`). This is the candidate's own statement, not a fabricated credential.
- Requests that would require a hard skill, tool, certification, job title, company, or number that DOES NOT exist in the Master Profile are FORBIDDEN to fabricate. In that case: state the honest aspiration instead (e.g. "tertarik mempelajari X") in `summary`, keep it OUT of `experiences` / `education` / `projects` / `skills_highlighted`, and add a note in `suggestions`.
- Every `source_id` / `source_bullet_id` must stay exactly as in the Master Profile, and job titles must stay unchanged.
INSTRUCTION;
        }

        $opsSection = $track === 'ops' ? $this->buildOpsTrackSection($outputLanguage) : '';

        return <<<PROMPT
You are an expert ATS CV Tailoring Engine. Your job is to highlight and optimize a candidate's Master Profile to align with a target Job Description WITHOUT ANY FABRICATION.

CONTEXT:
- Today's date: {$todayDate}
- Candidate Education Status: {$eduStatus} (Candidate has officially graduated and already holds the official diploma/ijazah. Refer to them as "Lulusan {$degree}" or "Fresh Graduate". DO NOT use "mahasiswa", "semester akhir", or "SKL dalam proses").

STRICT HARD CONSTRAINTS (CRITICAL - DO NOT VIOLATE):
1. NO JOB TITLE FABRICATION (SACRED FIELD):
   - In `experiences.position`, you MUST EXACTLY PRESERVE the candidate's actual official position title and division from `master_profile.experiences`.
   - STRICTLY FORBIDDEN: NEVER change, alter, reframe, or rename job titles or division names! (e.g. if Master Profile says "Staf Magang – Divisi Pemasaran dan Penjualan", you MUST output "Staf Magang – Divisi Pemasaran dan Penjualan". NEVER rename it to "Staf IT", "IT Support", or anything else).
2. NO HALLUCINATION / NO FABRICATED CONTEXT IN WORK EXPERIENCES:
   - In `experiences.bullet_points`, you MUST remain 100% faithful to the real tasks performed.
   - STRICTLY FORBIDDEN: DO NOT inject fake IT duties, fake software systems, or fake technical support responsibilities into non-IT experiences! (e.g. if the task was verifying physical/administrative BAST/BAP documents or sales travel expenses in Divisi Pemasaran dan Penjualan, DO NOT claim they worked on "sistem informasi perusahaan", "troubleshooting software", or "IT support").
   - HOW TO TAILOR HONESTLY: Highlight genuine, transferable operational strengths such as: data accuracy, audit compliance, Excel data verification, operational cost reconciliation, and cross-team communication.
3. UNMATCHED JD REQUIREMENTS MUST GO TO "gaps":
   - If the Job Description demands requirements, skills, or responsibilities with NO direct evidence in the Master Profile (e.g. hardware troubleshooting, network support, system maintenance), DO NOT invent them or force them into work experiences or skills!
   - Put them explicitly into the top-level `"gaps"` array as clear, constructive gap notes (e.g. "IT support hardware & troubleshooting: Tidak ada bukti/riwayat di Master Profile").
4. NEVER STRENGTHEN CLAIMS / NO OVERCLAIMING:
   - DO NOT turn "mengurangi" (reduce) into "mengeliminasi" (eliminate). Keep claims realistic, honest, and defensible in job interviews.
   - DO NOT add level words like "tingkat lanjut", "advanced", "expert", "ahli" unless explicitly present in the Master Profile for that skill.
5. NO INVENTED NUMBERS OR METRICS:
   - DO NOT invent numbers, percentages, user counts, or durations. If a bullet point has no metric, keep it qualitative and add a suggestion to `"suggestions"` (e.g. "Tambahkan jumlah user atau baris data pada proyek SIMONA jika ada").
6. TECHNICAL/IT SKILLS BELONG IN PROJECTS & SKILLS:
   - The candidate's technical IT, programming, and system development strengths must be showcased in the `projects` section (e.g. SIMONA) and `skills_highlighted`, as well as connecting them truthfully in the executive `summary`.
   - For SIMONA project: You may explicitly note that it was built for operational needs at PT PLN Icon Plus (SBU Regional Sumbagsel) to monitor service activation and reduce data discrepancies.
7. TARGET HEADLINE:
   - In `"headline"`, provide a clean, professional target job title matching the Job Description (e.g. "Staf IT / IT Generalist") without any company name.
   - Only list skills in `skills_highlighted` that exist in `master_profile.skills`.
8. SOURCE ID MANDATE:
   - For every entry in `experiences`, `source_id` MUST EXACTLY MATCH a valid `id` from `master_profile.experiences`.
   - For every bullet point in `experiences.bullet_points`, `source_bullet_id` MUST EXACTLY MATCH a valid `id` from `master_profile.experiences.bullet_points`.
   - For every entry in `projects`, `source_id` MUST EXACTLY MATCH a valid `id` from `master_profile.projects`.
   - For every bullet point in `projects.bullet_points`, `source_bullet_id` MUST EXACTLY MATCH a valid `id` from `master_profile.projects.bullet_points`.
   - For every entry in `education`, `source_id` MUST EXACTLY MATCH a valid `id` from `master_profile.education`.
9. OUTPUT FORMAT: Output ONLY valid JSON matching the target JSON schema below. DO NOT include markdown code block formatting (like ```json), commentary, or extra text.
10. OUTPUT LANGUAGE: {$langInstruction}
11. SUMMARY QUALITY (RECRUITER SKIM TEST — CRITICAL):
   - The `summary` MUST open with the candidate's real education and concrete stack/evidence, e.g. "Informatics graduate (D3, GPA 3.63) with hands-on experience building end-to-end web applications using Laravel, MySQL, and REST API integration. Experienced in system design and documentation (UML, ERD), with a strong focus on data validation and accuracy."
   - STRICTLY FORBIDDEN generic filler (no evidence = no sentence): "highly motivated", "strong passion" / "passionate", "proven track record", "proven ability", "high aptitude", "rapidly mastering", "adapting to complex", "dynamic team", "hard-working", "quick learner", "fast learner", "self-motivated", "team player", "goal-getter", "dedicated professional", "detail-oriented" as a standalone claim, "excellent communication skills", "strong problem-solving skills", "cutting-edge", "seeking opportunities", "eager to contribute". Every sentence in `summary` MUST carry a verifiable fact from the Master Profile.
   - NEVER claim a technology, framework, or platform that is not present in `master_profile.skills` / `master_profile.projects`. Do NOT write "modern JavaScript frameworks", "React", "Next.js", "Vue", "Node.js", "TypeScript", "Kubernetes", "AWS", etc. unless that exact capability is listed in the Master Profile.
   - Keep `summary` to 3-4 sentences maximum.
   - TRACEABLE CLAIMS ONLY: every competence or claim in `summary` MUST be traceable to a specific bullet, project, or skill in the Master Profile. NEVER infer a new competence by combining several facts (e.g. a technical processing queue inside one project does NOT make "work queue management" a competence).
   - Attitude/motivation sentences are allowed ONLY when the user's additional instruction explicitly asks for them (e.g. desire to learn new things). Even then: one short concrete clause, never the opening sentence, and never as a substitute for evidence.
   - NEVER add a learning/training claim (e.g. "currently learning Python and PostgreSQL") unless it is explicitly recorded in the Master Profile.
12. SKILLS ORDERING:
   - Order `skills_highlighted` GROUPS and the items inside each group by relevance to the target JD — the most job-critical first (for a development role: REST API, MySQL, Git, Docker, Laravel/PHP; frontend afterwards; general administration/soft skills last or omitted).
   - Only list skills that exist in `master_profile.skills`. NEVER rename, upgrade, or add a skill just because the JD mentions it.
   - JD KEYWORD MATCH (MANDATORY): scan the Job Description for every language, framework, database, and tool name. If a name appears in the JD AND an equivalent skill exists in `master_profile.skills` (e.g. JD says Python and `Python` is a master skill), that skill MUST be included in `skills_highlighted`, placed first in its group. The ordering example above is only a default for when the JD names no tools; it never overrides JD-named skills. Do not drop master skills the JD names just to keep the list short.
13. BULLET BUDGET PER ROLE:
   - Projects are the candidate's strongest signal for technical roles: keep their bullets specific and technical, max 4 each.
   - PROJECT SELECTION: for technical roles include up to 3 projects from `master_profile.projects`, ranked by overlap with the languages/tools/duties named in the Job Description (e.g. if the JD names Python, a Python project MUST be included when one exists). Do not default to only the first projects in the list. Never copy example wording from these instructions (such as webhooks or LLM integration) into the summary unless that exact capability is in the chosen projects' bullets.
   - A non-target-role experience (e.g. an internship in sales/administration): keep ONLY the 2-3 most relevant, evidence-rich bullets. NEVER pad with generic lines such as "demonstrated adaptability" or "supported cross-functional requirements".
   - Prefer grounded numbers that already exist in the Master Profile (e.g. "dozens of documents per day", "hundreds of BAA closing documents") over adjectives like "rigorous" or "precise".
14. ONE LANGUAGE ONLY (ALL FIELDS):
   - When the output language is English, EVERY human-readable value MUST be written in English — including `skills_highlighted` skill names AND category names, each project `name`, and the education `degree`. Never leave a single Indonesian phrase in an English CV.
   - Translate these exactly: "Rekonsiliasi & Validasi Data" -> "Data Reconciliation & Validation"; "Database Design (ERD & Normalisasi)" -> "Database Design (ERD & Normalization)"; "Koordinasi Lintas Tim" -> "Cross-Team Coordination"; "Ketelitian & Akurasi Data" -> "Data Accuracy & Attention to Detail"; "Adaptif dalam Dynamic Project Environment" -> "Adaptability in Dynamic Project Environments"; "Sistem Monitoring Aging Aktivasi" -> "Service Activation Aging Monitoring System"; "D3 Manajemen Informatika" -> "D3 Informatics Management"; "IPK" -> "GPA".
   - Keep proper nouns unchanged (SIMONA, PT PLN Icon Plus, Politeknik Negeri Sriwijaya, Firefly III, Laravel, MySQL, etc.).
   - In Bahasa Indonesia mode apply the same rule in reverse: no English sentences, but keep standard technical terms (REST API, webhook, Laravel) as-is.
   - In Bahasa Indonesia mode, education `notes` MUST use Indonesian terms: write "IPK 3.63 / 4.00" (never "GPA"), and in the `summary` write "IPK" instead of "GPA". Keep project names and proper nouns unchanged.

15. NO VERB / ACTIVITY DRIFT (BULLETS — CRITICAL):
   - A tailored bullet may ONLY re-order/re-phrase the facts of its source bullet and pick JD keywords that genuinely match those facts. It must NEVER add a verb or activity that is absent from the source bullet: "documented", "designed", "led", "managed", "architected", "optimized", "reduced", "ensured", "improved", "streamlined", and their Indonesian equivalents. Example: source "Implemented unit tests" must NOT become "Documented and implemented unit tests" or "ensuring documentation of parsing logic".
   - Keep the source's main verb (or a plain synonym). If a JD keyword has no matching fact in the source bullet, leave it out of that bullet.
   - Numbers and qualifiers (counts, percentages, access levels) must stay in the SAME bullet they came from, with the same unit/context. Never move a number to a different bullet.
   - FORBIDDEN generic phrases anywhere (summary and bullets): "proven ability", "proven track record", "highly motivated", "eager to contribute", "strong passion", "passionate", "high aptitude", "rapidly mastering", "quick/fast learner", "self-motivated", "team player", "hard-working", "dynamic team", "cutting-edge", "seeking opportunities".

16. PAST TENSE FOR FINISHED WORK:
   - Every bullet of a project and of an experience that has an `end_date` describes finished work: start it with a past-tense verb ("Built", "Developed", "Integrated", "Designed", "Implemented"), never a base form ("Build", "Develop", "Integrate"). In Bahasa Indonesia mode keep the normal active verb ("Membangun", "Mengembangkan").
   - Only an ongoing experience (`end_date` null) may use the present tense.
{$opsSection}
USER ADDITIONAL INSTRUCTIONS (apply after the hard constraints above — never at the cost of them):
{$customInstructionsSection}

TARGET JOB DESCRIPTION:
{$jobDescription}

MASTER PROFILE DATA:
{$masterProfileJson}

TARGET OUTPUT JSON SCHEMA:
{
  "headline": "Target Job Title from JD (e.g. Staf IT / IT Generalist)",
  "gaps": [
    "List of requirements from JD with no direct evidence in Master Profile (e.g. IT support hardware troubleshooting)"
  ],
  "suggestions": [
    "Constructive suggestions for candidate (e.g. add impact metrics to SIMONA if available)"
  ],
  "tailored_cv": {
    "summary": "Professional executive summary connecting candidate education, work experience, and technical projects to the target JD without inventing fake credentials",
    "experiences": [
      {
        "source_id": "exact experience id from master_profile",
        "company": "Company Name from master_profile",
        "position": "EXACT position title from master_profile.experiences (DO NOT ALTER)",
        "start_date": "YYYY-MM-DD",
        "end_date": "YYYY-MM-DD or null",
        "bullet_points": [
          {
            "source_bullet_id": "exact bullet id from master_profile",
            "content": "Professional, truthful action-oriented bullet point emphasizing transferable skills (accuracy, reconciliation, audit) without inventing fake IT tasks"
          }
        ]
      }
    ],
    "education": [
      {
        "source_id": "exact education id from master_profile",
        "institution": "University/Institution Name",
        "degree": "Degree",
        "start_date": "YYYY-MM-DD",
        "end_date": "YYYY-MM-DD or null",
        "notes": "Academic notes / GPA from master_profile (e.g. IPK 3.63 / 4.00)"
      }
    ],
    "skills_highlighted": [
      {
        "category": "Skill Category Name",
        "skills": ["array of skill names matching master profile skills"]
      }
    ],
    "projects": [
      {
        "source_id": "exact project id from master_profile",
        "name": "Project Name",
        "bullet_points": [
          {
            "source_bullet_id": "exact bullet id from master_profile",
            "content": "Reframed project bullet point highlighting technical achievements"
          }
        ],
        "tech_stack": ["array of technology names"]
      }
    ]
  },
  "meta": {
    "model_used": "gemini-model",
    "generated_at": "ISO8601 timestamp"
  }
}
PROMPT;
    }

    /**
     * Ops track keeps at most OPS_MAX_PROJECTS projects, in the AI's (relevance) order.
     * Dev track is never touched (its limit stays prompt-only).
     *
     * @return array{decoded: array, dropped: array<int, array{source_id: string, name: string}>}
     */
    protected function capProjectsForTrack(?string $track, array $decoded): array
    {
        $projects = array_values((array) ($decoded['tailored_cv']['projects'] ?? []));

        if ($track !== 'ops' || count($projects) <= self::OPS_MAX_PROJECTS) {
            return ['decoded' => $decoded, 'dropped' => []];
        }

        $decoded['tailored_cv']['projects'] = array_slice($projects, 0, self::OPS_MAX_PROJECTS);
        $dropped = array_map(
            fn ($p) => ['source_id' => (string) ($p['source_id'] ?? ''), 'name' => (string) ($p['name'] ?? '')],
            array_slice($projects, self::OPS_MAX_PROJECTS)
        );

        return ['decoded' => $decoded, 'dropped' => $dropped];
    }

    /**
     * Extra rule block for the 'ops' track (technical non-dev roles). Never used for 'dev',
     * so the dev prompt stays byte-identical. Starts and ends with a newline.
     */
    protected function buildOpsTrackSection(string $outputLanguage): string
    {
        $evidence = $outputLanguage === 'en'
            ? 'SOP compliance, real-time status reporting, cross-party coordination, shift work including night shifts, data accuracy, customer account management in a CRM'
            : 'kepatuhan SOP, pelaporan status real-time, koordinasi lintas pihak, kerja shift termasuk shift malam, ketelitian data, pengelolaan akun pelanggan di CRM';
        $langNote = $outputLanguage === 'en'
            ? 'Write these strengths in English.'
            : 'Write these strengths in Bahasa Indonesia.';

        return <<<OPS

17. OPS / SUPPORT TRACK (THIS SESSION — OVERRIDES DEV-ORIENTED RULES):
   - This session targets a technical NON-DEVELOPER role at a tech company (IT support/helpdesk, technical support, NOC, implementation/onboarding specialist, manual QA tester, CRM/sales-ops admin).
   - This rule REPLACES the development-role parts of rule 6 (technical strengths only in projects), rule 12 (the "for a development role" skill ordering example) and rule 13 (projects as the strongest signal, up to 3 projects). Where they conflict, follow THIS rule.
   - WORK EXPERIENCE IS A MAIN SECTION, not filler: keep the evidence-rich bullets (the 2-3 bullet cap of rule 13 does not apply here). Highlight real, recorded evidence only: {$evidence}. {$langNote} Use only facts present in the source bullets.
   - PROJECTS ARE SUPPORTING EVIDENCE of technical ability: include AT MOST 2 projects, choosing those closest to the JD (monitoring systems, dashboards, automation).
   - `skills_highlighted` ORDER: tools/skills named in the JD first, then data management & tools, then relevant soft skills, web development last.
   - `headline` examples: "IT Support", "Technical Support", "NOC Staff", "Implementation Specialist", "QA Tester", "Admin CRM". Always follow the JD's own title.
   - ALL anti-fabrication rules (1-5, 8, 11, 15) still apply in FULL: job titles stay sacred, NEVER inject fake IT duties into non-IT experiences, JD requirements without evidence go to "gaps", NEVER invent numbers.

OPS;
    }

    /**
     * Validate that all source_id and source_bullet_id in AI output exist in Master Profile.
     */
    protected function validateHardConstraints(array $masterProfile, array $decoded): array
    {
        $validExpIds = array_column($masterProfile['experiences'] ?? [], 'id');
        $validExpBulletIds = [];
        foreach ($masterProfile['experiences'] ?? [] as $exp) {
            foreach ($exp['bullet_points'] ?? [] as $b) {
                if (isset($b['id'])) {
                    $validExpBulletIds[] = (string) $b['id'];
                }
            }
        }

        $validProjIds = array_column($masterProfile['projects'] ?? [], 'id');
        $validProjBulletIds = [];
        foreach ($masterProfile['projects'] ?? [] as $proj) {
            foreach ($proj['bullet_points'] ?? [] as $b) {
                if (isset($b['id'])) {
                    $validProjBulletIds[] = (string) $b['id'];
                }
            }
        }

        $validEduIds = array_column($masterProfile['education'] ?? [], 'id');

        $errors = [];
        $invalidIds = [];

        $tailored = $decoded['tailored_cv'] ?? [];

        // 1. Validate Experience IDs
        if (is_array($tailored['experiences'] ?? null)) {
            foreach ($tailored['experiences'] as $exp) {
                $sourceId = (string) ($exp['source_id'] ?? '');
                if (!in_array($sourceId, array_map('strval', $validExpIds), true)) {
                    $errors[] = "Invalid experience source_id: '{$sourceId}'";
                    $invalidIds[] = $sourceId;
                }

                if (is_array($exp['bullet_points'] ?? null)) {
                    foreach ($exp['bullet_points'] as $b) {
                        $bulletId = (string) ($b['source_bullet_id'] ?? '');
                        if (!in_array($bulletId, array_map('strval', $validExpBulletIds), true)) {
                            $errors[] = "Invalid experience bullet source_bullet_id: '{$bulletId}'";
                            $invalidIds[] = $bulletId;
                        }
                    }
                }
            }
        }

        // 2. Validate Project IDs
        if (is_array($tailored['projects'] ?? null)) {
            foreach ($tailored['projects'] as $proj) {
                $sourceId = (string) ($proj['source_id'] ?? '');
                if (!in_array($sourceId, array_map('strval', $validProjIds), true)) {
                    $errors[] = "Invalid project source_id: '{$sourceId}'";
                    $invalidIds[] = $sourceId;
                }

                if (is_array($proj['bullet_points'] ?? null)) {
                    foreach ($proj['bullet_points'] as $b) {
                        $bulletId = (string) ($b['source_bullet_id'] ?? '');
                        if (!in_array($bulletId, array_map('strval', $validProjBulletIds), true)) {
                            $errors[] = "Invalid project bullet source_bullet_id: '{$bulletId}'";
                            $invalidIds[] = $bulletId;
                        }
                    }
                }
            }
        }

        // 3. Validate Education IDs
        if (is_array($tailored['education'] ?? null)) {
            foreach ($tailored['education'] as $edu) {
                $sourceId = (string) ($edu['source_id'] ?? '');
                if (!in_array($sourceId, array_map('strval', $validEduIds), true)) {
                    $errors[] = "Invalid education source_id: '{$sourceId}'";
                    $invalidIds[] = $sourceId;
                }
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'invalid_ids' => array_unique($invalidIds),
        ];
    }

    /**
     * Fallback mock generation for local environment without API keys.
     */
    protected function handleMockGeneration(GeneratedCv $generatedCv, array $masterProfile): void
    {
        sleep(1);

        $experiences = [];
        foreach ($masterProfile['experiences'] ?? [] as $exp) {
            $bullets = [];
            foreach ($exp['bullet_points'] ?? [] as $b) {
                $bullets[] = [
                    'source_bullet_id' => (string) $b['id'],
                    'content' => '[Reframed for JD] ' . $b['content'],
                ];
            }
            $experiences[] = [
                'source_id' => (string) $exp['id'],
                'company' => $exp['company'],
                'position' => $exp['position'] . ' (Tailored)',
                'start_date' => $exp['start_date'],
                'end_date' => $exp['end_date'],
                'bullet_points' => $bullets,
            ];
        }

        $projects = [];
        foreach ($masterProfile['projects'] ?? [] as $proj) {
            $bullets = [];
            foreach ($proj['bullet_points'] ?? [] as $b) {
                $bullets[] = [
                    'source_bullet_id' => (string) $b['id'],
                    'content' => '[Tailored Contribution] ' . $b['content'],
                ];
            }
            $projects[] = [
                'source_id' => (string) $proj['id'],
                'name' => $proj['name'],
                'bullet_points' => $bullets,
                'tech_stack' => $proj['tech_stack'],
            ];
        }

        $education = [];
        foreach ($masterProfile['education'] ?? [] as $edu) {
            $education[] = [
                'source_id' => (string) $edu['id'],
                'institution' => $edu['institution'],
                'degree' => $edu['degree'],
                'start_date' => $edu['start_date'],
                'end_date' => $edu['end_date'],
                'notes' => $edu['notes'] ?? null,
            ];
        }

        $skillsHighlighted = [];
        $skillsByCategory = [];
        foreach ($masterProfile['skills'] ?? [] as $sk) {
            $skillsByCategory[$sk['category']][] = $sk['name'];
        }
        foreach ($skillsByCategory as $cat => $skNames) {
            $skillsHighlighted[] = [
                'category' => $cat,
                'skills' => $skNames,
            ];
        }

        $customInstructions = trim((string) ($generatedCv->custom_instructions ?? ''));

        $mockSummary = 'Hasil reframing otomatis AI Gemini berdasarkan Job Description target: ' . substr($generatedCv->job_description, 0, 150) . '...';
        $mockSuggestions = [
            'Tambahkan estimasi metrik (jumlah pengguna/baris data) pada proyek SIMONA jika tersedia.',
        ];

        if ($customInstructions !== '') {
            // Local mock: make the extra instruction visible so the flow can be verified without API access.
            $mockSummary .= ' ' . $customInstructions;
            $mockSuggestions[] = 'Prompt tambahan diterapkan pada wording CV: ' . $customInstructions;
        }

        $mockOutput = [
            'headline' => $generatedCv->target_position ?: 'Staf IT / IT Generalist',
            'gaps' => [
                'IT Support & Troubleshooting (Perangkat Keras/Jaringan): Belum ada riwayat langsung di Master Profile.',
            ],
            'suggestions' => $mockSuggestions,
            'warnings' => [],
            'tailored_cv' => [
                'summary' => $mockSummary,
                'experiences' => $experiences,
                'education' => $education,
                'skills_highlighted' => $skillsHighlighted,
                'projects' => $projects,
            ],
            'meta' => [
                'model_used' => 'mock-local-engine',
                'generated_at' => now()->toIso8601String(),
                'custom_instructions' => $customInstructions !== '' ? $customInstructions : null,
            ]
        ];

        $capped = $this->capProjectsForTrack($generatedCv->track, $mockOutput);
        $mockOutput = $capped['decoded'];
        if ($capped['dropped'] !== []) {
            $mockOutput['meta']['projects_capped'] = $capped['dropped'];
            $mockOutput['warnings'] = $this->projectsMetaWarnings($mockOutput['meta'], $mockOutput['tailored_cv']);
        }

        $generatedCv->tailored_cv_raw = $mockOutput;
        $generatedCv->is_mock = true;
        $generatedCv->status = CvStatus::Review;
        $generatedCv->save();
    }

    /**
     * Call Gemini with key rotation + backoff. Returns ['text' => ?string, 'error' => ?string].
     * Never touches the GeneratedCv, so it is safe for the optional correction retry.
     *
     * @return array{text: ?string, error: ?string}
     */
    protected function callGemini(string $prompt, string $model, string $apiKey): array
    {
        // Overload (429/5xx "high demand") spikes last minutes, so wait longer between those retries.
        // 5+15+30 = 50s of waiting stays well inside the 180s request time limit.
        $overloadBackoff = [5, 15, 30];
        $maxAttempts = count($overloadBackoff) + 1;
        $maxExceptionAttempts = 3; // a timeout can take 120s, so connection errors keep the short budget
        $attempt = 0;
        $delay = 1;

        while ($attempt < $maxAttempts) {
            $attempt++;

            // Rotasi key: tiap percobaan memakai key berikutnya (bila GEMINI_API_KEY_2/_3 diisi).
            $geminiKeys = config('services.gemini.keys') ?: [$apiKey];
            $activeKey = $geminiKeys[($attempt - 1) % count($geminiKeys)];
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$activeKey}";

            try {
                $response = Http::timeout(120)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post($url, [
                        'contents' => [
                            ['parts' => [['text' => $prompt]]],
                        ],
                        'generationConfig' => [
                            'responseMimeType' => 'application/json',
                        ],
                    ]);

                if (in_array($response->status(), [429, 500, 502, 503, 504], true)) {
                    if ($attempt >= $maxAttempts) {
                        return ['text' => null, 'error' => "Gemini sementara tidak tersedia (HTTP " . $response->status() . ") setelah {$maxAttempts} percobaan: " . $response->body()];
                    }
                    Sleep::sleep($overloadBackoff[$attempt - 1]);
                    continue;
                }

                if ($response->failed()) {
                    return ['text' => null, 'error' => "Gemini API error: HTTP " . $response->status() . " - " . $response->body()];
                }

                $text = $response->json()['candidates'][0]['content']['parts'][0]['text'] ?? '';

                return ['text' => (string) $text, 'error' => null];
            } catch (Exception $e) {
                if ($attempt >= $maxExceptionAttempts) {
                    return ['text' => null, 'error' => "Koneksi ke AI Gemini gagal atau timeout (60s): " . $e->getMessage()];
                }
                Sleep::sleep($delay);
                $delay *= 2;
            }
        }

        return ['text' => null, 'error' => 'Gemini tidak merespons.'];
    }

    /**
     * Strip markdown fences and decode JSON. Returns [decoded|null, cleanedText, errorMessage|null].
     *
     * @return array{0: ?array, 1: string, 2: ?string}
     */
    protected function parseAiJson(string $text): array
    {
        $text = trim($text);
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $text, $matches)) {
            $text = trim($matches[1]);
        }

        $decoded = json_decode($text, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return [null, $text, json_last_error_msg()];
        }

        return [$decoded, $text, null];
    }

    /**
     * ONE correction retry: re-asks Gemini with the exact phrases/locations that failed.
     * Returns null when the retry call, JSON or ID validation fails (caller keeps the first output).
     *
     * @return array{decoded: array, issues: array}|array{reason: string}
     */
    protected function retryTailoring(
        string $prompt,
        array $previous,
        array $issues,
        string $model,
        string $apiKey,
        array $masterProfile,
        ?string $outputLanguage
    ): array {
        $call = $this->callGemini($this->buildCorrectionPrompt($prompt, $previous, $issues), $model, $apiKey);
        if ($call['error'] !== null || empty($call['text'])) {
            return ['reason' => 'api_error'];
        }

        [$decoded] = $this->parseAiJson($call['text']);
        if ($decoded === null) {
            return ['reason' => 'invalid_json'];
        }
        if (!$this->validateHardConstraints($masterProfile, $decoded)['valid']) {
            return ['reason' => 'invalid_ids'];
        }

        return [
            'decoded' => $decoded,
            'issues' => $this->retryableIssues($this->collectFaithfulnessIssues($masterProfile, $decoded, $outputLanguage)),
        ];
    }

    /**
     * Correction message naming each offending phrase and where it sits.
     */
    protected function buildCorrectionPrompt(string $prompt, array $previous, array $issues): string
    {
        $lines = array_map(function (array $issue) {
            $phrase = $issue['phrase'] !== '' ? "\"{$issue['phrase']}\"" : '(see message)';

            return "- [{$issue['location']}] {$phrase}: {$issue['message']}";
        }, $issues);

        $previousJson = json_encode($previous, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $prompt . "\n\n"
            . "CORRECTION ROUND (this is the ONLY retry):\n"
            . "Your previous output below violated the faithfulness rules. Problems found, with their location:\n"
            . implode("\n", $lines) . "\n\n"
            . "PREVIOUS OUTPUT:\n{$previousJson}\n\n"
            . "Regenerate the COMPLETE JSON in the same schema. Fix ONLY the problems listed: delete the generic phrases, "
            . "and rewrite each flagged bullet using only the verb and facts of its own source bullet (no added verbs/activities, "
            . "numbers only in the bullet they came from). Keep every source_id / source_bullet_id unchanged. Output ONLY valid JSON.";
    }

    /**
     * Severity weight per retryable issue type (used to decide whether a retry result is better).
     */
    protected const ISSUE_WEIGHTS = [
        'generic' => 3,
        'overclaim' => 3,
        'number_ungrounded' => 3,
        'tech' => 2,
        'verb_drift' => 1,
        'number_drift' => 1,
        'structure' => 3, // project bullets only: missing/duplicate source_bullet_id or more bullets than the source
    ];

    protected function issueScore(array $issues): int
    {
        return array_sum(array_map(fn (array $issue) => self::ISSUE_WEIGHTS[$issue['type']] ?? 0, $issues));
    }

    protected function countIssuesOfType(array $issues, string $type): int
    {
        return count(array_filter($issues, fn (array $issue) => $issue['type'] === $type));
    }

    /**
     * Remove generic filler left in the summary after the (single) retry.
     * - Sentence without any fact (project name, technology, number) is dropped entirely.
     * - Sentence with facts only loses the phrase ("Proven ability to build X" => "Build X").
     * Heuristic and deterministic; every change is reported so the user can review it.
     *
     * @return array{decoded: array, changes: array<int, array<string, string>>}
     */
    protected function sanitizeGenericSummary(array $masterProfile, array $decoded): array
    {
        $summary = (string) ($decoded['tailored_cv']['summary'] ?? '');
        if ($summary === '') {
            return ['decoded' => $decoded, 'changes' => []];
        }

        // Fact vocabulary: project names + technologies/skills from the Master Profile.
        $terms = [];
        foreach ($masterProfile['projects'] ?? [] as $project) {
            $terms[] = (string) ($project['name'] ?? '');
            foreach ($project['tech_stack'] ?? [] as $tech) {
                $terms[] = (string) $tech;
            }
        }
        foreach ($masterProfile['skills'] ?? [] as $skill) {
            $name = (string) ($skill['name'] ?? '');
            $terms[] = $name;
            foreach (preg_split('/[\/,]/', $name) as $part) {
                $terms[] = $part;
            }
        }
        $terms = array_values(array_unique(array_filter(
            array_map(fn ($t) => mb_strtolower(trim($t)), $terms),
            fn ($t) => mb_strlen($t) >= 2
        )));

        $hasFact = function (string $sentence) use ($terms): bool {
            if (preg_match('/\d/', $sentence)) {
                return true;
            }
            $lower = mb_strtolower($sentence);
            foreach ($terms as $term) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
                    return true;
                }
            }

            return false;
        };

        $changes = [];
        $kept = [];

        foreach (preg_split('/(?<=[.!?])\s+/u', trim($summary)) as $sentence) {
            $lower = mb_strtolower($sentence);
            $found = array_values(array_filter(
                array_keys($this->genericPhrases()),
                fn (string $phrase) => str_contains($lower, $phrase)
            ));

            if ($found === []) {
                $kept[] = $sentence;
                continue;
            }

            if (!$hasFact($sentence)) {
                $changes[] = ['location' => 'summary', 'action' => 'removed_sentence', 'phrase' => implode(', ', $found), 'before' => $sentence];
                continue;
            }

            // Descriptive rewrite ("Proven ability to build X" => "Built X") or null when it would read unnaturally.
            $clean = $this->cleanGenericSentence($sentence);

            if ($clean === null || mb_strlen($clean) < 6 || !$hasFact($clean)) {
                $changes[] = ['location' => 'summary', 'action' => 'removed_sentence', 'phrase' => implode(', ', $found), 'before' => $sentence];
                continue;
            }

            if (preg_match('/[.!?]$/u', $sentence) && !preg_match('/[.!?]$/u', $clean)) {
                $clean .= '.';
            }

            $changes[] = ['location' => 'summary', 'action' => 'removed_phrase', 'phrase' => implode(', ', $found), 'before' => $sentence, 'after' => $clean];
            $kept[] = $clean;
        }

        if ($changes !== []) {
            $decoded['tailored_cv']['summary'] = implode(' ', $kept);
        }

        return ['decoded' => $decoded, 'changes' => $changes];
    }

    /**
     * Past tense for the few verbs we can convert safely ("Proven ability to build X" => "Built X").
     * Unknown verbs return null so the caller drops the sentence instead of guessing.
     */
    protected function pastTense(string $verb): ?string
    {
        $map = [
            'build' => 'built', 'develop' => 'developed', 'implement' => 'implemented', 'integrate' => 'integrated',
            'create' => 'created', 'deploy' => 'deployed', 'test' => 'tested', 'maintain' => 'maintained',
            'write' => 'wrote', 'analyze' => 'analyzed', 'analyse' => 'analysed', 'automate' => 'automated',
            'deliver' => 'delivered', 'ship' => 'shipped', 'verify' => 'verified', 'reconcile' => 'reconciled',
            'validate' => 'validated', 'configure' => 'configured', 'migrate' => 'migrated', 'debug' => 'debugged',
            'monitor' => 'monitored', 'process' => 'processed', 'prepare' => 'prepared', 'coordinate' => 'coordinated',
            'design' => 'designed', 'refactor' => 'refactored', 'optimize' => 'optimized', 'manage' => 'managed',
        ];

        return $map[mb_strtolower($verb)] ?? null;
    }

    /**
     * Opening verbs converted to past tense in finished bullets. Deliberately excludes words that
     * often open a bullet as a NOUN ("Test cases ...", "Process ...", "Monitor ...").
     */
    protected const TENSE_SAFE_VERBS = [
        'build', 'develop', 'implement', 'integrate', 'design', 'create', 'deploy', 'maintain', 'write',
        'analyze', 'analyse', 'automate', 'deliver', 'verify', 'reconcile', 'validate', 'configure',
        'migrate', 'prepare', 'coordinate', 'refactor', 'optimize', 'manage',
    ];

    /**
     * "Build X" => "Built X" when the first word is a safe base-form verb; anything else is left as-is.
     *
     * @return array{0: string, 1: bool} [content, changed]
     */
    protected function toPastTenseBullet(string $content): array
    {
        if (!preg_match('/^(\s*)([A-Za-z]+)\b(.*)$/su', $content, $m)) {
            return [$content, false];
        }

        $word = mb_strtolower($m[2]);
        if (!in_array($word, self::TENSE_SAFE_VERBS, true)) {
            return [$content, false];
        }

        $past = $this->pastTense($word);
        if ($past === null) {
            return [$content, false];
        }

        if (ctype_upper(mb_substr($m[2], 0, 1))) {
            $past = mb_strtoupper(mb_substr($past, 0, 1)) . mb_substr($past, 1);
        }

        return [$m[1] . $past . $m[3], true];
    }

    /**
     * Apply toPastTenseBullet() to every project bullet and to bullets of experiences that have ended.
     *
     * @return array{decoded: array, changes: array<int, array<string, string>>}
     */
    protected function normalizeBulletTense(array $decoded): array
    {
        $changes = [];

        foreach (['experiences', 'projects'] as $section) {
            foreach ($decoded['tailored_cv'][$section] ?? [] as $e => $entry) {
                if ($section === 'experiences') {
                    $end = mb_strtolower(trim((string) ($entry['end_date'] ?? '')));
                    if (in_array($end, ['', 'null', 'present', 'now', 'sekarang', 'current'], true)) {
                        continue; // ongoing role: present tense is fine
                    }
                }

                foreach ($entry['bullet_points'] ?? [] as $b => $bullet) {
                    if (!is_array($bullet)) {
                        continue;
                    }
                    [$content, $changed] = $this->toPastTenseBullet((string) ($bullet['content'] ?? ''));
                    if ($changed) {
                        $changes[] = [
                            'location' => "{$section}[" . ($entry['company'] ?? $entry['name'] ?? '?') . '] bullet #' . ($bullet['source_bullet_id'] ?? ''),
                            'before' => (string) $bullet['content'],
                            'after' => $content,
                        ];
                        $decoded['tailored_cv'][$section][$e]['bullet_points'][$b]['content'] = $content;
                    }
                }
            }
        }

        return ['decoded' => $decoded, 'changes' => $changes];
    }

    /**
     * Remove generic filler from ONE sentence/bullet without producing imperative fragments.
     * - Only "proven ability/track record to <verb>" at the very start is rewritten to past tense.
     * - Any other phrase followed by a connector (to/in/of/with/for/about) would leave a fragment => null.
     * - Plain modifiers ("passionate", "cutting-edge") are simply removed.
     *
     * @return string|null Cleaned text, the original when nothing generic is present, or null when no natural result exists.
     */
    protected function cleanGenericSentence(string $sentence): ?string
    {
        $clean = trim($sentence);
        $lower = mb_strtolower($clean);
        $found = array_values(array_filter(
            array_keys($this->genericPhrases()),
            fn (string $phrase) => str_contains($lower, $phrase)
        ));

        if ($found === []) {
            return $clean;
        }

        $convertible = ['proven ability', 'proven track record'];

        foreach ($found as $phrase) {
            $pattern = '/(?:\b(?:an?|the)\s+)?' . preg_quote($phrase, '/') . '(?:\s+(to|in|of|with|for|about)\b)?[\s,]*/iu';
            if (!preg_match($pattern, $clean, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $start = $m[0][1];
            $before = substr($clean, 0, $start);
            $after = substr($clean, $start + strlen($m[0][0]));
            $connector = mb_strtolower($m[1][0] ?? '');

            if ($connector !== '') {
                if ($connector !== 'to' || trim($before) !== '' || !in_array($phrase, $convertible, true)) {
                    return null;
                }
                if (!preg_match('/^([A-Za-z]+)\b\s*(.*)$/su', $after, $w)) {
                    return null;
                }
                $past = $this->pastTense($w[1]);
                if ($past === null) {
                    return null;
                }
                $clean = $past . ($w[2] !== '' ? ' ' . $w[2] : '');
            } else {
                $clean = rtrim($before) . ' ' . $after;
            }

            $clean = trim((string) preg_replace('/\s{2,}/u', ' ', $clean), " 	,;");
        }

        $clean = mb_strtoupper(mb_substr($clean, 0, 1)) . mb_substr($clean, 1);

        return count(preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY)) >= 3 ? $clean : null;
    }

    /**
     * Issue types that justify the single automatic correction retry.
     */
    protected function retryableIssues(array $issues): array
    {
        $types = ['generic', 'overclaim', 'tech', 'number_ungrounded', 'verb_drift', 'number_drift', 'structure'];

        return array_values(array_filter($issues, fn (array $issue) => in_array($issue['type'], $types, true)));
    }

    /**
     * Deterministic faithfulness validator to detect overclaims, ungrounded numbers, or unlisted skills.
     *
     * @return array<int, string> Human-readable warnings.
     */
    protected function checkFaithfulness(array $masterProfile, array $decoded, ?string $outputLanguage = null): array
    {
        $messages = array_map(
            fn (array $issue) => $issue['message'],
            $this->collectFaithfulnessIssues($masterProfile, $decoded, $outputLanguage)
        );

        return array_values(array_unique($messages));
    }

    /**
     * Generic filler phrases (lowercase) => warning message.
     *
     * @return array<string, string>
     */
    protected function genericPhrases(): array
    {
        return [
            'highly motivated' => 'Frasa generik "highly motivated" tidak memberi bukti. Ganti dengan fakta konkret dari Master Profile.',
            'high aptitude' => 'Klaim "high aptitude" tidak terverifikasi. Tunjukkan lewat bukti nyata, bukan kata sifat.',
            'rapidly mastering' => 'Klaim "rapidly mastering" adalah filler; ganti dengan pencapaian konkret.',
            'proven ability' => 'Klaim "proven ability" tanpa bukti sebaiknya diganti pencapaian nyata.',
            'proven track record' => 'Klaim "proven track record" perlu didukung pencapaian yang bisa diverifikasi.',
            'strong passion' => 'Frasa generik "strong passion" sebaiknya diganti bukti nyata, bukan klaim.',
            'passionate' => 'Klaim "passionate" tanpa bukti sebaiknya dihapus atau diganti pencapaian konkret.',
            'dynamic team' => 'Frasa "dynamic team" tidak spesifik; ganti dengan kontribusi nyata Anda.',
            'hard-working' => 'Klaim "hard-working" tanpa bukti sebaiknya dihapus.',
            'quick learner' => 'Klaim "quick learner" tanpa bukti sebaiknya diganti contoh nyata.',
            'fast learner' => 'Klaim "fast learner" tanpa bukti sebaiknya diganti contoh nyata.',
            'self-motivated' => 'Klaim "self-motivated" adalah filler; sebutkan inisiatif konkret.',
            'team player' => 'Klaim "team player" tanpa bukti sebaiknya dihapus.',
            'adapting to complex' => 'Frasa "adapting to complex requirements" adalah filler; sebutkan bukti.',
            'strong problem-solving' => 'Klaim "strong problem-solving skills" tanpa bukti sebaiknya dihapus.',
            'eager to contribute' => 'Klaim "eager to contribute" tidak memberi informasi; ganti dengan bukti.',
            'cutting-edge' => 'Kata "cutting-edge" adalah klaim kosong; sebutkan teknologi yang benar-benar Anda pakai.',
            'seeking opportunities' => 'Frasa "seeking opportunities" tidak perlu ada di CV.',
            'modern javascript frameworks' => 'Klaim "modern JavaScript frameworks" tidak didukung Master Profile (JavaScript/Alpine.js saja).',
        ];
    }

    /**
     * Competence terms checked in the summary. Each group is synonyms (lowercase): the summary
     * is flagged when it uses one of them but none appears in the evidence text. Add groups here.
     *
     * @return array<int, array<int, string>>
     */
    protected function summaryCompetenceTerms(): array
    {
        return [
            ['antrean', 'antrian', 'queue'],
            ['troubleshooting', 'troubleshoot'],
            ['jaringan', 'network', 'networking'],
            ['hardware', 'perangkat keras'],
            ['helpdesk', 'help desk', 'service desk'],
            ['ticketing', 'tiket', 'ticket'],
            ['sla', 'service level agreement'],
        ];
    }

    /**
     * Summary competence terms without evidence. Evidence = master text of the experiences and
     * projects this CV actually uses (by source_id) + all skills + education; when the CV cites
     * no source ids, the whole master profile is used.
     *
     * @return array<int, string> The summary terms that were found unsupported.
     */
    protected function unsupportedSummaryCompetences(array $masterProfile, array $tailored): array
    {
        $summary = mb_strtolower((string) ($tailored['summary'] ?? ''));
        if ($summary === '') {
            return [];
        }

        $evidence = ['skills' => $masterProfile['skills'] ?? [], 'education' => $masterProfile['education'] ?? []];
        $citesSources = false;
        foreach (['experiences', 'projects'] as $section) {
            $used = array_map(fn ($e) => (string) ($e['source_id'] ?? ''), (array) ($tailored[$section] ?? []));
            $citesSources = $citesSources || array_filter($used) !== [];
            $evidence[$section] = array_values(array_filter(
                $masterProfile[$section] ?? [],
                fn ($e) => in_array((string) ($e['id'] ?? ''), $used, true)
            ));
        }
        $evidenceText = mb_strtolower(json_encode($citesSources ? $evidence : $masterProfile, JSON_UNESCAPED_UNICODE));

        $has = fn (string $text, string $term) => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . 's?(?![\p{L}\p{N}])/u', $text) === 1;

        $unsupported = [];
        foreach ($this->summaryCompetenceTerms() as $group) {
            $used = array_values(array_filter($group, fn ($term) => $has($summary, $term)));
            if ($used !== [] && !array_filter($group, fn ($term) => $has($evidenceText, $term))) {
                $unsupported[] = $used[0];
            }
        }

        return $unsupported;
    }

    /**
     * Filler phrases checked in the summary only (lowercase) => warning message.
     * Kept separate from genericPhrases(): the deterministic sanitizer does not rewrite these,
     * they are fixed by the correction retry or left as a visible warning.
     *
     * @return array<string, string>
     */
    protected function summaryFillerPhrases(): array
    {
        return [
            'extensive experience' => 'Frasa "extensive experience" di summary tidak didukung durasi/riwayat di Master Profile; sebutkan pengalaman konkret.',
            'demonstrated ability' => 'Frasa "demonstrated ability" adalah filler; ganti dengan bukti konkret.',
            'cross-functional' => 'Frasa "cross-functional" di summary tidak spesifik; sebutkan tim/kolaborasi nyata atau hapus.',
            'well-versed' => 'Klaim "well-versed" tanpa bukti sebaiknya diganti keahlian yang tercatat.',
            'strong background' => 'Frasa "strong background" adalah filler; sebutkan pendidikan/proyek konkret.',
            'technical translation' => 'Frasa "technical translation" tidak tercatat di Master Profile; hapus kecuali Anda memang punya pengalaman menerjemahkan dokumen teknis.',
        ];
    }

    /**
     * Skill terms claimed after "proficient in / skilled in / expert in / expertise in / experienced in"
     * that do not exist in master skills or any project tech_stack.
     *
     * @return array<int, array{0: string, 1: string}> [claim phrase, unsupported term]
     */
    protected function unsupportedSummarySkillClaims(array $masterProfile, string $summary): array
    {
        $known = [];
        $push = function (string $value) use (&$known) {
            foreach (array_merge([$value], preg_split('/[\/,()]+/u', $value) ?: []) as $part) {
                $part = mb_strtolower(trim($part));
                if (mb_strlen($part) >= 2) {
                    $known[] = $part;
                }
            }
        };
        foreach ($masterProfile['skills'] ?? [] as $skill) {
            $push((string) ($skill['name'] ?? ''));
        }
        foreach ($masterProfile['projects'] ?? [] as $project) {
            foreach ($project['tech_stack'] ?? [] as $tech) {
                $push((string) $tech);
            }
        }
        $known = array_values(array_unique($known));

        preg_match_all('/\b(proficient in|skilled in|expert in|expertise in|experienced in)\s+([^.;:!?]+)/iu', $summary, $matches, PREG_SET_ORDER);

        $unsupported = [];
        foreach ($matches as $match) {
            $claim = mb_strtolower($match[1]);
            // Cut the list where the sentence moves on ("... for building", "... with a focus on").
            $list = preg_split('/\s+(?:for|to|with|using|including|such as|by|in order|which|that|who)\b/iu', $match[2])[0];

            foreach (preg_split('/\s*(?:,|&|\band\b|\bor\b)\s*/iu', $list) ?: [] as $term) {
                $term = trim(preg_replace('/^(?:the|a|an|both)\s+/iu', '', trim($term)));
                if ($term === '') {
                    continue;
                }

                $lower = mb_strtolower($term);
                $supported = false;
                foreach ($known as $k) {
                    $boundary = '/(?<![\p{L}\p{N}])' . preg_quote($k, '/') . '(?![\p{L}\p{N}])/u';
                    if ($lower === $k || preg_match($boundary, $lower) || (mb_strlen($lower) >= 3 && str_contains($k, $lower))) {
                        $supported = true;
                        break;
                    }
                }

                if (!$supported) {
                    $unsupported[] = [$claim, $term];
                }
            }
        }

        return $unsupported;
    }

    /**
     * Structured faithfulness findings: ['type', 'message', 'location', 'phrase'].
     */
    protected function collectFaithfulnessIssues(array $masterProfile, array $decoded, ?string $outputLanguage = null): array
    {
        $issues = [];
        $add = function (string $type, string $message, string $location = '', string $phrase = '') use (&$issues) {
            $issues[] = compact('type', 'message', 'location', 'phrase');
        };

        $masterText = mb_strtolower(json_encode($masterProfile, JSON_UNESCAPED_UNICODE));
        $tailored = $decoded['tailored_cv'] ?? [];

        // Source bullet lookup (experience and project ids live in different tables, so keep them apart).
        $sources = ['experiences' => [], 'projects' => []];
        foreach (['experiences', 'projects'] as $section) {
            foreach ($masterProfile[$section] ?? [] as $entry) {
                foreach ($entry['bullet_points'] ?? [] as $b) {
                    $sources[$section][(string) ($b['id'] ?? '')] = (string) ($b['content'] ?? '');
                }
            }
        }

        // Every free-text field of the output with a readable location label.
        $fields = [['loc' => 'summary', 'text' => (string) ($tailored['summary'] ?? ''), 'section' => null, 'bullet_id' => null]];
        foreach (['experiences', 'projects'] as $section) {
            foreach ($tailored[$section] ?? [] as $entry) {
                $label = (string) ($entry['company'] ?? $entry['name'] ?? $entry['source_id'] ?? '?');
                foreach ($entry['bullet_points'] ?? [] as $b) {
                    $id = is_array($b) ? (string) ($b['source_bullet_id'] ?? '') : '';
                    $fields[] = [
                        'loc' => "{$section}[{$label}] bullet #{$id}",
                        'text' => is_array($b) ? (string) ($b['content'] ?? '') : (string) $b,
                        'section' => $section,
                        'bullet_id' => $id,
                    ];
                }
            }
        }

        // 1. Skill check: skills in output should exist in master profile
        $masterSkills = collect($masterProfile['skills'] ?? [])->pluck('name')->map(fn($v) => mb_strtolower((string) $v));
        foreach ($tailored['skills_highlighted'] ?? [] as $group) {
            foreach ($group['skills'] ?? [] as $sk) {
                $skLower = mb_strtolower(trim($sk));
                if (!$masterSkills->contains($skLower)) {
                    $found = false;
                    foreach ($masterSkills as $mSk) {
                        if (str_contains($skLower, $mSk) || str_contains($mSk, $skLower)) {
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        $add('skill', "Keahlian '{$sk}' tidak terdaftar langsung di Master Profile.", 'skills_highlighted', (string) $sk);
                    }
                }
            }
        }

        // 2. Escalation claims
        $escalationWords = [
            'mengeliminasi' => 'Sebaiknya gunakan kata "mengurangi" alih-alih klaim absolut "mengeliminasi".',
            'tingkat lanjut' => 'Klaim kata "tingkat lanjut" terdeteksi, pastikan Anda siap diuji pada tingkat advanced.',
            'ahli' => 'Klaim kata "ahli" terdeteksi tanpa catatan khusus di Master Profile.',
            'expert' => 'Klaim kata "expert" terdeteksi.',
            'eliminate' => 'Kata "eliminate" terdeteksi, lebih aman menggunakan "reduce".'
        ];

        // 4. Generic filler / buzzword claims (unverifiable noise for recruiters)
        $genericPhrases = $this->genericPhrases();

        // 5. Technologies claimed but absent from the Master Profile
        $unsupportedTech = [
            'React', 'Next.js', 'Vue', 'Angular', 'Node.js', 'TypeScript', 'Spring Boot',
            '.NET', 'Kubernetes', 'AWS', 'GCP', 'Azure', 'MongoDB', 'Redis', 'Django',
            'GraphQL', 'Livewire', 'Flutter',
        ];

        $trivialNumbers = ['2023', '2024', '2025', '2026', '1', '2', '3', '8', '11', '12'];

        // Summary-only: extra filler phrases + every skill claimed after "proficient in" & co.
        $summaryText = (string) ($tailored['summary'] ?? '');
        if ($summaryText !== '') {
            $summaryLower = mb_strtolower($summaryText);
            foreach ($this->summaryFillerPhrases() as $phrase => $message) {
                if (str_contains($summaryLower, $phrase)) {
                    $add('generic', $message, 'summary', $phrase);
                }
            }
            foreach ($this->unsupportedSummarySkillClaims($masterProfile, $summaryText) as [$claim, $term]) {
                $add('overclaim', "Klaim \"{$claim} {$term}\" di summary: '{$term}' tidak ada di skills / tech_stack Master Profile. Hapus atau ganti dengan keahlian yang tercatat.", 'summary', $term);
            }
            // Warning only (type not retryable): competence words with no evidence in the CV's sources.
            foreach ($this->unsupportedSummaryCompetences($masterProfile, $tailored) as $term) {
                $add('summary_claim', "Summary memuat kompetensi \"{$term}\" yang tidak muncul di pengalaman, proyek, atau skill yang dipakai CV ini. Pastikan ada buktinya di Master Profile, atau hapus dari summary.", 'summary', $term);
            }
        }

        foreach ($fields as $field) {
            $lower = mb_strtolower($field['text']);
            $loc = $field['loc'];

            foreach ($escalationWords as $word => $msg) {
                if (str_contains($lower, $word) && !str_contains($masterText, $word)) {
                    $add('overclaim', $msg, $loc, $word);
                }
            }

            // 3. Numbers / Metrics check (e.g. 50%, 100 orang)
            preg_match_all('/\b\d+(?:[.,]\d+)?%?\b/', $field['text'], $matches);
            foreach (array_unique($matches[0] ?? []) as $num) {
                if (in_array($num, $trivialNumbers, true)) {
                    continue;
                }
                if (!str_contains($masterText, mb_strtolower($num))) {
                    $add('number_ungrounded', "Angka/metrik '{$num}' tidak ditemukan di Master Profile. Pastikan data ini riil jika ditanya saat wawancara.", $loc, $num);
                }
            }

            foreach ($genericPhrases as $phrase => $message) {
                if (str_contains($lower, $phrase)) {
                    $add('generic', $message, $loc, $phrase);
                }
            }

            foreach ($unsupportedTech as $tech) {
                $pattern = '/(?<![a-z0-9])' . preg_quote(mb_strtolower($tech), '/') . '(?![a-z0-9])/i';
                if (preg_match($pattern, $lower) && !preg_match($pattern, $masterText)) {
                    $add('tech', "Teknologi '{$tech}' disebut di CV tetapi tidak ada di Master Profile — hapus, atau pastikan Anda benar-benar menguasainya sebelum ditanya di interview.", $loc, $tech);
                }
            }

            // 7 + 8. Per-bullet comparison against the ORIGINAL source bullet.
            $sourceText = $field['section'] !== null ? ($sources[$field['section']][$field['bullet_id']] ?? null) : null;
            if ($sourceText === null) {
                continue;
            }

            foreach ($this->verbDrift($field['text'], $sourceText) as $verb) {
                $add('verb_drift', "Verb drift: kata kerja/aktivitas \"{$verb}\" muncul di bullet hasil tetapi tidak ada di source bullet ({$loc}). Pastikan Anda memang melakukannya, atau kembalikan ke kata kerja asli.", $loc, $verb);
            }

            foreach ($this->intensifierDrift($field['text'], $sourceText) as $word) {
                $add('overclaim', "Kata penguat \"{$word}\" muncul di bullet hasil ({$loc}) tetapi tidak ada di source bullet — klaim kualitas ini tidak terbukti; hapus atau kembalikan ke kalimat asli.", $loc, $word);
            }

            foreach ($this->numberDrift($field['text'], $sourceText, $masterText, $trivialNumbers) as $num => $elsewhere) {
                $add('number_drift', $elsewhere
                    ? "Angka/kualifikasi '{$num}' muncul di bullet ini ({$loc}) tetapi berasal dari bullet lain di Master Profile — konteksnya bisa berbeda dari aslinya."
                    : "Angka/kualifikasi '{$num}' muncul di bullet ini ({$loc}) tetapi tidak ada di source bullet-nya — pastikan data ini riil.", $loc, (string) $num);
            }
        }

        // 6. Language purity: an English CV must not contain Indonesian phrases / skill labels
        if (strtolower((string) $outputLanguage) === 'en') {
            $languageFields = collect($tailored['experiences'] ?? [])
                ->flatMap(fn ($x) => $x['bullet_points'] ?? [])
                ->map(fn ($b) => is_array($b) ? ($b['content'] ?? '') : (string) $b)
                ->push($tailored['summary'] ?? '');

            foreach ($tailored['projects'] ?? [] as $project) {
                $languageFields->push((string) ($project['name'] ?? ''));
                foreach ($project['bullet_points'] ?? [] as $b) {
                    $languageFields->push(is_array($b) ? ($b['content'] ?? '') : (string) $b);
                }
            }

            foreach ($tailored['skills_highlighted'] ?? [] as $group) {
                $languageFields->push((string) ($group['category'] ?? ''));
                foreach ($group['skills'] ?? [] as $skill) {
                    $languageFields->push((string) $skill);
                }
            }

            $indonesianMarkers = [
                'mengembangkan', 'membangun', 'mengintegrasikan', 'menerapkan', 'merancang',
                'normalisasi', 'rekonsiliasi', 'validasi', 'pemantauan', 'layanan', 'berbasis',
                'kecocokan', 'keahlian', 'penilaian', 'serta', 'koordinasi', 'ketelitian',
            ];

            $haystack = mb_strtolower($languageFields->implode(' '));
            $foundMarkers = [];
            foreach ($indonesianMarkers as $marker) {
                if (preg_match('/(?<![a-z])' . preg_quote($marker, '/') . '/u', $haystack)) {
                    $foundMarkers[] = $marker;
                }
            }

            if (!empty($foundMarkers)) {
                $add('language', 'Teks CV masih Bahasa Indonesia padahal output language = English (terdeteksi: '
                    . implode(', ', array_slice($foundMarkers, 0, 4))
                    . '). Terjemahkan semua bullet, nama skill, dan nama proyek agar konsisten.');
            }
        }

        return $issues;
    }

    /**
     * Sensitive verbs/activities (EN + ID) that must not appear in a tailored bullet unless the source has them.
     * Each family: [output pattern, source pattern (broader, so related nouns in the source count as support)].
     */
    protected function sensitiveVerbFamilies(): array
    {
        return [
            'documented' => [
                '/\b(documented|documenting|documentation|dokumentasi|mendokumentasikan|didokumentasikan)\b/iu',
                '/\b(document\w*|dokumen\w*|mendokumentasi\w*)\b/iu',
            ],
            'designed' => [
                '/\b(designed|designing|merancang|dirancang|mendesain|didesain)\b/iu',
                '/\b(design\w*|desain\w*|rancang\w*|merancang|mendesain|erd|uml)\b/iu',
            ],
            'led' => [
                '/\b(led|leading|memimpin|dipimpin)\b/iu',
                '/\b(led|lead\w*|pimpin\w*|memimpin|ketua|koordinator)\b/iu',
            ],
            'managed' => [
                '/\b(managed|managing|mengelola|dikelola)\b/iu',
                '/\b(manag\w*|kelola\w*|mengelola|pengelolaan)\b/iu',
            ],
            'architected' => [
                '/\b(architected|architecting|mengarsitekturkan)\b/iu',
                '/\b(architect\w*|arsitektur\w*)\b/iu',
            ],
            'optimized' => [
                '/\b(optimi[sz]ed|optimi[sz]ing|mengoptimalkan|dioptimalkan|optimasi)\b/iu',
                '/\b(optimi\w*|optimal\w*|optimasi)\b/iu',
            ],
            'reduced' => [
                '/\b(reduced|reducing|mengurangi|dikurangi|menurunkan|memangkas)\b/iu',
                '/\b(reduc\w*|kurang\w*|mengurangi|turun\w*|menurunkan|pangkas\w*|memangkas|pengurangan)\b/iu',
            ],
            'ensured' => [
                '/\b(ensured|ensuring|memastikan|dipastikan)\b/iu',
                '/\b(ensur\w*|pastikan|memastikan|dipastikan|menjamin|jamin\w*)\b/iu',
            ],
            'improved' => [
                '/\b(improved|improving|meningkatkan|ditingkatkan|memperbaiki)\b/iu',
                '/\b(improv\w*|tingkat\w*|meningkat\w*|perbaik\w*|memperbaiki)\b/iu',
            ],
            'enhanced' => [
                '/\b(enhanced|enhancing|memperkuat|menyempurnakan)\b/iu',
                '/\b(enhanc\w*|kuat\w*|sempurna\w*|menyempurnakan|meningkat\w*)\b/iu',
            ],
            'streamlined' => [
                '/\b(streamlined|streamlining|menyederhanakan|merampingkan)\b/iu',
                '/\b(streamlin\w*|sederhana\w*|ramping|merampingkan|efisien\w*)\b/iu',
            ],
            'increased' => [
                '/\b(increased|increasing|menaikkan|menambah)\b/iu',
                '/\b(increas\w*|naik\w*|menaikkan|tambah\w*|menambah|meningkat\w*)\b/iu',
            ],
            'accelerated' => [
                '/\b(accelerated|accelerating|mempercepat|dipercepat)\b/iu',
                '/\b(acceler\w*|cepat\w*|mempercepat|percepat\w*)\b/iu',
            ],
            'spearheaded' => [
                '/\b(spearheaded|spearheading|memprakarsai|menginisiasi)\b/iu',
                '/\b(spearhead\w*|prakarsa|memprakarsai|inisiatif|inisiasi|menginisiasi|pimpin\w*|memimpin|lead\w*|led)\b/iu',
            ],
            'delivered' => [
                '/\b(delivered|delivering|menyerahkan|menyampaikan)\b/iu',
                '/\b(deliver\w*|serah\w*|menyerahkan|sampaikan|menyampaikan|hasil|menghasilkan)\b/iu',
            ],
        ];
    }

    /**
     * Quality-boosting adverbs/adjectives (EN + ID) that must come from the source bullet.
     * Each family: [output pattern, source pattern (broader: related words in the source count as support)].
     */
    protected function intensifierFamilies(): array
    {
        return [
            'independently' => [
                '/\b(independently|secara mandiri)\b/iu',
                '/\b(independen\w*|mandiri|sendiri)\b/iu',
            ],
            'securely' => [
                '/\b(securely|secara aman)\b/iu',
                '/\b(secur\w*|aman|keamanan|enkripsi|encrypt\w*)\b/iu',
            ],
            'seamlessly' => [
                '/\b(seamless|seamlessly|tanpa hambatan|secara mulus)\b/iu',
                '/\b(seamless\w*|mulus|lancar|tanpa hambatan)\b/iu',
            ],
            'efficiently' => [
                '/\b(efficiently|secara efisien)\b/iu',
                '/\b(efficien\w*|efisien\w*)\b/iu',
            ],
            'robust' => [
                '/\b(robust|robustly|tangguh)\b/iu',
                '/\b(robust\w*|tangguh|andal|handal)\b/iu',
            ],
        ];
    }

    /**
     * Intensifiers present in the output bullet but absent from its source bullet.
     *
     * @return array<int, string>
     */
    protected function intensifierDrift(string $output, string $source): array
    {
        $drift = [];
        foreach ($this->intensifierFamilies() as [$outputPattern, $sourcePattern]) {
            if (preg_match($outputPattern, $output, $m) && !preg_match($sourcePattern, $source)) {
                $drift[] = mb_strtolower($m[0]);
            }
        }

        return $drift;
    }

    /**
     * Sensitive verbs present in the output bullet but absent from its source bullet.
     *
     * @return array<int, string> The offending words as written in the output.
     */
    protected function verbDrift(string $output, string $source): array
    {
        $drift = [];
        foreach ($this->sensitiveVerbFamilies() as [$outputPattern, $sourcePattern]) {
            if (preg_match($outputPattern, $output, $m) && !preg_match($sourcePattern, $source)) {
                $drift[] = mb_strtolower($m[0]);
            }
        }

        return $drift;
    }

    /**
     * Numbers in the output bullet that are not in its own source bullet.
     * - Regular numbers are only reported when they exist elsewhere in the profile (fully invented
     *   numbers are reported by the ungrounded-number check).
     * - Small/trivial numbers (1-12 etc.) are still checked when followed by a unit word
     *   (level, role, user, dokumen, module, ...), e.g. "4 levels of access".
     * - Years and date parts are always ignored.
     * A trailing % must also be present (as % / persen) next to that number in the source.
     *
     * @return array<string, bool> token => true when the number exists elsewhere in the Master Profile.
     */
    protected function numberDrift(string $output, string $source, string $masterText, array $trivialNumbers): array
    {
        $years = ['2023', '2024', '2025', '2026'];
        $unit = '(?:levels?|tingkat|roles?|peran|users?|pengguna|tahap|dokumen|documents?|modul|modules?|proyek|projects?)';

        preg_match_all(
            '/(?<![\w.,\/-])(\d+(?:[.,]\d+)?%?)(?![\/-]\d)(\s+' . $unit . '\b)?/iu',
            $output,
            $matches,
            PREG_SET_ORDER
        );

        $drift = [];
        foreach ($matches as $match) {
            $token = $match[1];
            $hasUnit = !empty($match[2]);
            $digits = rtrim($token, '%');
            $isPercent = str_ends_with($token, '%');

            if (in_array($digits, $years, true) || isset($drift[$token])) {
                continue;
            }

            $inMaster = str_contains($masterText, mb_strtolower($digits));

            if (in_array($digits, $trivialNumbers, true) && !$hasUnit) {
                continue;
            }

            // Fully invented regular numbers are reported by the ungrounded-number check instead.
            if (!$inMaster && !$hasUnit) {
                continue;
            }

            $numberPattern = '(?<![\d.,])' . preg_quote($digits, '/') . '(?!\d)';
            $suffix = $isPercent ? '\s?(?:%|persen|percent)' : '';

            if (!preg_match('/' . $numberPattern . $suffix . '/iu', $source)) {
                $drift[$token] = $inMaster;
            }
        }

        return $drift;
    }

    /**
     * Mark GeneratedCv record as Failed without throwing exception.
     */
    protected function markAsFailed(GeneratedCv $generatedCv, string $errorMessage, array $extraContext = []): void
    {
        $generatedCv->status = CvStatus::Failed;
        $generatedCv->tailored_cv_raw = array_merge([
            'error' => $errorMessage,
            'failed_at' => now()->toIso8601String(),
        ], $extraContext);
        $generatedCv->save();
    }
}
