<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\Experience;
use App\Models\GeneratedCv;
use App\Models\Project;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class TailoringFaithfulnessTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private Experience $experience;
    private string $projBulletId;
    private string $projBulletId2;
    private string $expBulletId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.key' => 'test-key',
            'services.gemini.keys' => ['test-key'],
        ]);

        $this->project = Project::create(['name' => 'SIPANTAU', 'tech_stack' => ['Laravel', 'MySQL']]);
        $this->projBulletId = (string) $this->project->bulletPoints()->create([
            'content' => 'Implemented unit tests for the parsing logic.', 'order' => 1,
        ])->id;
        $this->projBulletId2 = (string) $this->project->bulletPoints()->create([
            'content' => 'Built a dashboard that tracks 250 service activations.', 'order' => 2,
        ])->id;

        $this->experience = Experience::create([
            'company' => 'PT Contoh', 'position' => 'Staf Magang', 'start_date' => '2025-01-01', 'end_date' => '2025-06-01',
        ]);
        $this->expBulletId = (string) $this->experience->bulletPoints()->create([
            'content' => 'Memverifikasi dokumen BAST dengan akses level read-only.', 'order' => 1,
        ])->id;
    }

    private function masterProfile(): array
    {
        return app(\App\Services\MasterProfileFormatter::class)->toTailoringPayload()['master_profile'];
    }

    private function cvOutput(string $summary, string $projBullet, ?string $projBullet2 = null, ?string $expBullet = null): array
    {
        return [
            'headline' => 'Backend Developer',
            'gaps' => [],
            'suggestions' => [],
            'tailored_cv' => [
                'summary' => $summary,
                'experiences' => [[
                    'source_id' => (string) $this->experience->id,
                    'company' => 'PT Contoh',
                    'position' => 'Staf Magang',
                    'start_date' => '2025-01-01',
                    'end_date' => '2025-06-01',
                    'bullet_points' => [[
                        'source_bullet_id' => $this->expBulletId,
                        'content' => $expBullet ?? 'Memverifikasi dokumen BAST dengan akses level read-only.',
                    ]],
                ]],
                'education' => [],
                'skills_highlighted' => [],
                'projects' => [[
                    'source_id' => (string) $this->project->id,
                    'name' => 'SIPANTAU',
                    'tech_stack' => ['Laravel', 'MySQL'],
                    'bullet_points' => array_values(array_filter([
                        ['source_bullet_id' => $this->projBulletId, 'content' => $projBullet],
                        $projBullet2 !== null ? ['source_bullet_id' => $this->projBulletId2, 'content' => $projBullet2] : null,
                    ])),
                ]],
            ],
        ];
    }

    private function geminiReply(array $payload): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]]]]];
    }

    private function geminiReplyRaw(string $text): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => $text]]]]]];
    }

    private function newSession(): GeneratedCv
    {
        return GeneratedCv::create([
            'job_description' => 'Backend Developer: Laravel, REST API, dokumentasi teknis, unit testing.',
            'target_position' => 'Backend Developer',
            'status' => CvStatus::Pending,
            'output_language' => 'en',
        ]);
    }

    private function invokeEngine(string $method, ...$args)
    {
        $engine = app(TailoringEngine::class);

        return (new ReflectionMethod($engine, $method))->invoke($engine, ...$args);
    }

    // ---- Rule 1: prompt ----------------------------------------------------

    public function test_prompt_forbids_verb_drift_and_lists_banned_generic_phrases(): void
    {
        $prompt = $this->invokeEngine('buildSystemPrompt', ['experiences' => [], 'education' => [], 'skills' => [], 'projects' => []], 'JD', 'en');

        $this->assertStringContainsString('NO VERB / ACTIVITY DRIFT', $prompt);
        $this->assertStringContainsString('"documented", "designed", "led", "managed"', $prompt);
        $this->assertStringContainsString('Documented and implemented unit tests', $prompt);
        $this->assertStringContainsString('"proven ability", "proven track record", "highly motivated", "eager to contribute"', $prompt);
        $this->assertStringContainsString('SAME bullet they came from', $prompt);

        $projectPrompt = $this->invokeEngine('buildProjectTailoringPrompt', [['id' => '1', 'name' => 'X', 'bullet_points' => []]], 'JD', 'en');
        $this->assertStringContainsString('NO VERB DRIFT', $projectPrompt);
        $this->assertStringContainsString('proven ability', $projectPrompt);
    }

    // ---- Rule 2: single automatic retry -----------------------------------

    public function test_generic_phrase_triggers_exactly_one_retry_with_location_in_correction(): void
    {
        $bad = $this->cvOutput(
            'Informatics graduate with proven ability in Laravel.',
            'Implemented unit tests for the parsing logic.'
        );
        $good = $this->cvOutput(
            'Informatics graduate who built Laravel applications.',
            'Implemented unit tests for the parsing logic.'
        );

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($good)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $cv->refresh();

        Http::assertSentCount(2);
        $correction = Http::recorded()[1][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('CORRECTION ROUND', $correction);
        $this->assertStringContainsString('[summary] "proven ability"', $correction);

        $this->assertEquals(CvStatus::Review, $cv->status);
        $this->assertSame('Informatics graduate who built Laravel applications.', $cv->tailored_cv_raw['tailored_cv']['summary']);
        $this->assertSame([], $cv->tailored_cv_raw['warnings']);
        $this->assertTrue($cv->tailored_cv_raw['meta']['faithfulness_retry']['applied']);
    }

    public function test_retry_never_loops_and_remaining_issues_become_warnings(): void
    {
        // React is not in the master profile and the sanitizer does not touch it, so it must stay a warning.
        $bad = $this->cvOutput('Informatics graduate who built React applications.', 'Implemented unit tests for the parsing logic.');

        // Always bad: only 2 calls may be made (original + ONE retry), even though a 3rd reply is queued.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($bad)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $cv->refresh();

        Http::assertSentCount(2);
        $this->assertEquals(CvStatus::Review, $cv->status);
        $this->assertStringContainsString("'React'", implode(' | ', $cv->tailored_cv_raw['warnings']));
        $this->assertSame(2, $cv->tailored_cv_raw['meta']['faithfulness_retry']['skor_before']);
    }

    public function test_clean_output_is_not_retried(): void
    {
        $good = $this->cvOutput('Informatics graduate who built Laravel applications.', 'Implemented unit tests for the parsing logic.');

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiReply($good))]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);

        Http::assertSentCount(1);
        $this->assertArrayNotHasKey('faithfulness_retry', $cv->refresh()->tailored_cv_raw['meta']);
    }

    public function test_failed_retry_keeps_first_output_with_warnings(): void
    {
        $bad = $this->cvOutput('Informatics graduate who built React applications.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push('not json at all', 200),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $cv->refresh();

        $this->assertEquals(CvStatus::Review, $cv->status);
        $this->assertStringContainsString("'React'", implode(' | ', $cv->tailored_cv_raw['warnings']));
    }

    // ---- Rule 3: verb drift -----------------------------------------------

    public function test_verb_drift_flags_new_sensitive_verbs_and_documentation_claims(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Documented and implemented unit tests, ensuring documentation of parsing logic.'
        );

        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

        $this->assertStringContainsString('Verb drift', $warnings);
        $this->assertStringContainsString('"documented"', $warnings);
        $this->assertStringContainsString('projects[SIPANTAU] bullet #' . $this->projBulletId, $warnings);
    }

    public function test_verb_drift_ignores_verbs_already_in_source_and_plain_rewording(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Wrote unit tests covering the parsing logic.',
            'Built a dashboard tracking 250 service activations.'
        );

        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));
        $this->assertStringNotContainsString('Verb drift', $warnings);

        // The source already contains "Built": a sensitive verb present in the source is allowed
        $this->project->bulletPoints()->whereKey($this->projBulletId)->update(['content' => 'Documented API endpoints and tests.']);
        $out2 = $this->cvOutput('Informatics graduate.', 'Documented the API endpoints and tests.');
        $this->assertStringNotContainsString(
            'Verb drift',
            implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out2, 'en'))
        );
    }

    public function test_verb_drift_triggers_the_retry(): void
    {
        $bad = $this->cvOutput('Informatics graduate.', 'Documented and implemented unit tests.');
        $good = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($good)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);

        Http::assertSentCount(2);
        $this->assertStringNotContainsString('Verb drift', implode(' | ', $cv->refresh()->tailored_cv_raw['warnings']));
    }

    // ---- Rule 4: numbers must stay in their source bullet -----------------

    public function test_number_in_a_different_bullet_than_its_source_is_flagged(): void
    {
        // 250 belongs to bullet 2, but the output puts it into bullet 1.
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Implemented unit tests for 250 parsing cases.',
            'Built a dashboard that tracks 250 service activations.'
        );

        $warnings = $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en');
        $joined = implode(' | ', $warnings);

        $this->assertStringContainsString("'250'", $joined);
        $this->assertStringContainsString('bullet #' . $this->projBulletId . ')', $joined);
        $this->assertStringContainsString('berasal dari bullet lain', $joined);

        // 250 in its own bullet stays clean
        $clean = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.', 'Built a dashboard tracking 250 service activations.');
        $this->assertStringNotContainsString("'250'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $clean, 'en')));
    }

    public function test_number_qualifier_percent_must_match_source_context(): void
    {
        // Source says "250 service activations"; output turns it into 250%.
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Implemented unit tests for the parsing logic.',
            'Built a dashboard that raised activations by 250%.'
        );

        $this->assertStringContainsString("'250%'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en')));
    }

    // ---- Follow-up: extended verb list ------------------------------------

    public function test_extended_sensitive_verbs_are_flagged_when_absent_from_source(): void
    {
        $cases = [
            'ensured' => 'Ensured the unit tests cover the parsing logic.',
            'ensuring' => 'Implemented unit tests, ensuring the parsing logic works.',
            'improved' => 'Improved unit tests for the parsing logic.',
            'enhanced' => 'Enhanced unit tests for the parsing logic.',
            'streamlined' => 'Streamlined unit tests for the parsing logic.',
            'increased' => 'Increased unit tests for the parsing logic.',
            'accelerated' => 'Accelerated unit tests for the parsing logic.',
            'spearheaded' => 'Spearheaded unit tests for the parsing logic.',
            'delivered' => 'Delivered unit tests for the parsing logic.',
            'memastikan' => 'Memastikan unit test untuk logika parsing berjalan.',
        ];

        foreach ($cases as $verb => $bullet) {
            $out = $this->cvOutput('Informatics graduate.', $bullet);
            $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

            $this->assertStringContainsString('Verb drift', $warnings, "'{$verb}' should be flagged");
            $this->assertStringContainsString('"' . $verb . '"', $warnings);
        }
    }

    public function test_extended_verbs_respect_word_kinship_with_the_source(): void
    {
        // Source (Indonesian) already carries the related concept, so the English verb is supported.
        $this->project->bulletPoints()->whereKey($this->projBulletId)->update([
            'content' => 'Menjamin dan meningkatkan kecepatan pengujian, lalu menyerahkan hasilnya ke tim.',
        ]);

        $out = $this->cvOutput('Informatics graduate.', 'Ensured and improved testing speed, then delivered results to the team.');
        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

        $this->assertStringNotContainsString('Verb drift', $warnings);
    }

    // ---- Follow-up: small numbers with unit words -------------------------

    public function test_small_number_with_unit_word_is_flagged_when_not_in_source(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Implemented unit tests for the parsing logic.',
            null,
            'Memverifikasi dokumen BAST dengan 4 levels of access.'
        );

        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

        $this->assertStringContainsString("'4'", $warnings);
        $this->assertStringContainsString('tidak ada di source bullet', $warnings);
        $this->assertStringContainsString('bullet #' . $this->expBulletId, $warnings);

        foreach (['5 user', '7 tahap', '3 modules', '2 roles', '6 dokumen', '9 projects'] as $phrase) {
            $o = $this->cvOutput('Informatics graduate.', "Implemented {$phrase} for the parsing logic.");
            $this->assertStringContainsString(
                '\'' . explode(' ', $phrase)[0] . '\'',
                implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $o, 'en')),
                "'{$phrase}' should be flagged"
            );
        }
    }

    public function test_small_number_is_clean_when_present_in_source_or_without_unit_or_a_year_or_date(): void
    {
        // Present in its own source bullet.
        $this->experience->bulletPoints()->whereKey($this->expBulletId)->update([
            'content' => 'Memverifikasi dokumen BAST dengan 4 level akses.',
        ]);
        $inSource = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.', null, 'Verified BAST documents across 4 levels of access.');
        $this->assertStringNotContainsString("'4'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $inSource, 'en')));

        // Small number without a unit word keeps being ignored (as before).
        $noUnit = $this->cvOutput('Informatics graduate.', 'Implemented 3 parsing tests.');
        $this->assertStringNotContainsString("'3'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $noUnit, 'en')));

        // Years and date parts are ignored even next to a unit word.
        $dates = $this->cvOutput('Informatics graduate.', 'Delivered the 2025 project and a 2025-01-01 project.');
        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $dates, 'en'));
        $this->assertStringNotContainsString("'2025'", $warnings);
        $this->assertStringNotContainsString("'01'", $warnings);
    }

    // ---- Weighted acceptance, reasons and sanitizer -----------------------

    public function test_retry_that_removes_generic_but_adds_one_verb_drift_is_still_accepted(): void
    {
        $first = $this->cvOutput('Informatics graduate with proven ability in Laravel.', 'Implemented unit tests for the parsing logic.');
        $retry = $this->cvOutput('Informatics graduate who built Laravel applications.', 'Documented and implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($first))
                ->push($this->geminiReply($retry)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $meta = $cv->refresh()->tailored_cv_raw['meta']['faithfulness_retry'];

        $this->assertTrue($meta['applied']);
        $this->assertSame(3, $meta['skor_before']); // generic = 3
        $this->assertSame(1, $meta['skor_after']);  // verb_drift = 1
        $this->assertArrayNotHasKey('reason', $meta);
        $this->assertSame(
            'Documented and implemented unit tests for the parsing logic.',
            $cv->tailored_cv_raw['tailored_cv']['projects'][0]['bullet_points'][0]['content']
        );
        $this->assertStringContainsString('Verb drift', implode(' | ', $cv->tailored_cv_raw['warnings']));
    }

    public function test_remaining_generic_phrases_in_summary_are_sanitized(): void
    {
        $summary = 'Proven ability to build Laravel applications. Highly motivated and eager to contribute.';
        $out = $this->cvOutput($summary, 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($out))
                ->push($this->geminiReply($out)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        // Sentence 1 has a fact (Laravel): rewritten descriptively (past tense), never as an imperative. Sentence 2 has no fact: dropped.
        $this->assertSame('Built Laravel applications.', $raw['tailored_cv']['summary']);
        $this->assertSame([], $raw['warnings']);

        $this->assertSame(['removed_phrase', 'removed_sentence'], array_column($raw['meta']['sanitized'], 'action'));
        $this->assertSame('proven ability', $raw['meta']['sanitized'][0]['phrase']);
        $this->assertSame('Built Laravel applications.', $raw['meta']['sanitized'][0]['after']);
    }

    public function test_sanitizer_never_produces_imperative_or_fragment_sentences(): void
    {
        $cases = [
            // convertible: past tense, not "Build ..."
            'Proven ability to build Laravel dashboards.' => 'Built Laravel dashboards.',
            // unknown verb / fragment-producing connectors: the sentence is dropped, never guessed
            'Proven ability to frobnicate Laravel pipelines.' => null,
            'Proven track record in Laravel development.' => null,
            'Highly motivated to learn Laravel.' => null,
            // modifier only: phrase removed, sentence stays natural
            'Passionate developer who built Laravel applications.' => 'Developer who built Laravel applications.',
        ];

        foreach ($cases as $input => $expected) {
            $result = $this->invokeEngine('cleanGenericSentence', $input);
            $this->assertSame($expected, $result, $input);
            if ($result !== null) {
                $this->assertDoesNotMatchRegularExpression('/^(Build|Develop|Create|Write|Implement)\b/', $result);
            }
        }

        // End to end through the summary sanitizer: sentence without a safe rewrite disappears.
        $summary = 'Proven track record in Laravel development. Informatics graduate who built Laravel applications.';
        $sanitized = $this->invokeEngine('sanitizeGenericSummary', $this->masterProfile(), ['tailored_cv' => ['summary' => $summary]]);

        $this->assertSame('Informatics graduate who built Laravel applications.', $sanitized['decoded']['tailored_cv']['summary']);
        $this->assertSame('removed_sentence', $sanitized['changes'][0]['action']);
    }

    public function test_sanitizer_leaves_clean_summaries_untouched(): void
    {
        $out = $this->cvOutput('Informatics graduate who built Laravel applications.', 'Implemented unit tests for the parsing logic.');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiReply($out))]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        $this->assertSame('Informatics graduate who built Laravel applications.', $raw['tailored_cv']['summary']);
        $this->assertArrayNotHasKey('sanitized', $raw['meta']);
    }

    public function test_rejection_reason_not_better_when_generic_count_gets_worse(): void
    {
        // before: React + Vue = 2 tech issues (score 4). after: 1 generic (score 3 <= 4) but generic count rose 0 -> 1.
        $first = $this->cvOutput('Informatics graduate who built React and Vue applications.', 'Implemented unit tests for the parsing logic.');
        $retry = $this->cvOutput('Informatics graduate who is a team player.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($first))
                ->push($this->geminiReply($retry)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;
        $meta = $raw['meta']['faithfulness_retry'];

        $this->assertFalse($meta['applied']);
        $this->assertSame('not_better', $meta['reason']);
        $this->assertSame(4, $meta['skor_before']);
        $this->assertSame(4, $meta['skor_after']);
        $this->assertSame(3, $meta['skor_after_rejected']);
        $this->assertStringContainsString('React', $raw['tailored_cv']['summary']);
    }

    public function test_rejection_reasons_api_error_invalid_json_and_invalid_ids_are_recorded(): void
    {
        $first = $this->cvOutput('Informatics graduate who built React applications.', 'Implemented unit tests for the parsing logic.');

        $badIds = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.');
        $badIds['tailored_cv']['projects'][0]['bullet_points'][0]['source_bullet_id'] = '9999';

        $scenarios = [
            'api_error' => [['error' => 'bad request'], 400],
            'invalid_json' => [$this->geminiReplyRaw('definitely not json'), 200],
            'invalid_ids' => [$this->geminiReply($badIds), 200],
        ];

        // One fake for the whole test (a later Http::fake would not override the first stub): pairs of first + retry.
        $sequence = Http::sequence();
        foreach ($scenarios as [$body, $status]) {
            $sequence->push($this->geminiReply($first))->push($body, $status);
        }
        Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);

        foreach (array_keys($scenarios) as $expectedReason) {
            $cv = $this->newSession();
            app(TailoringEngine::class)->generate($cv);
            $meta = $cv->refresh()->tailored_cv_raw['meta']['faithfulness_retry'];

            $this->assertFalse($meta['applied'], $expectedReason);
            $this->assertSame($expectedReason, $meta['reason']);
            $this->assertSame($meta['skor_before'], $meta['skor_after']);
        }
    }

    // ---- Summary filler + skill claims ------------------------------------

    public function test_summary_filler_phrases_are_flagged_in_summary_only(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate with extensive experience, demonstrated ability and a strong background, well-versed in cross-functional technical translation.',
            'Coordinated cross-functional unit tests for the parsing logic.'
        );

        $issues = $this->invokeEngine('collectFaithfulnessIssues', $this->masterProfile(), $out, 'en');
        $summaryGeneric = array_values(array_filter($issues, fn ($i) => $i['type'] === 'generic' && $i['location'] === 'summary'));

        $this->assertEqualsCanonicalizing(
            ['extensive experience', 'demonstrated ability', 'strong background', 'well-versed', 'cross-functional', 'technical translation'],
            array_column($summaryGeneric, 'phrase')
        );

        // The same words inside a project bullet are not summary filler.
        $bulletGeneric = array_filter($issues, fn ($i) => $i['type'] === 'generic' && str_starts_with($i['location'], 'projects['));
        $this->assertSame([], array_values($bulletGeneric));
    }

    public function test_skill_claims_in_summary_must_exist_in_skills_or_tech_stack(): void
    {
        \App\Models\Skill::create(['name' => 'Git', 'category' => 'Tools']);

        $out = $this->cvOutput(
            'Proficient in Laravel, Git and Kubernetes for building web apps. Skilled in technical writing. Experienced in MySQL.',
            'Implemented unit tests for the parsing logic.'
        );

        $issues = $this->invokeEngine('collectFaithfulnessIssues', $this->masterProfile(), $out, 'en');
        $claims = array_values(array_filter($issues, fn ($i) => $i['type'] === 'overclaim' && $i['location'] === 'summary'));

        $this->assertEqualsCanonicalizing(['Kubernetes', 'technical writing'], array_column($claims, 'phrase'));
        $this->assertNotEmpty($this->invokeEngine('retryableIssues', $claims));
    }

    public function test_unsupported_skill_claim_triggers_the_retry(): void
    {
        $bad = $this->cvOutput('Informatics graduate proficient in Laravel and Docker.', 'Implemented unit tests for the parsing logic.');
        $good = $this->cvOutput('Informatics graduate proficient in Laravel and MySQL.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($good)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        Http::assertSentCount(2);
        $correction = Http::recorded()[1][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('[summary] "Docker"', $correction);
        $this->assertTrue($raw['meta']['faithfulness_retry']['applied']);
        $this->assertSame('Informatics graduate proficient in Laravel and MySQL.', $raw['tailored_cv']['summary']);
    }

    // ---- Past tense for finished work ---------------------------------------

    public function test_generate_converts_base_form_verbs_to_past_tense_for_finished_work(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate who built Laravel applications.',
            'Implement unit tests for the parsing logic.',
            'Test cases written for the dashboard that tracks 250 service activations.', // noun "Test": untouched
            'Verify BAST documents with read-only level access.'                         // finished experience
        );

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiReply($out))]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        $projectBullets = array_column($raw['tailored_cv']['projects'][0]['bullet_points'], 'content');
        $this->assertSame('Implemented unit tests for the parsing logic.', $projectBullets[0]);
        $this->assertSame('Test cases written for the dashboard that tracks 250 service activations.', $projectBullets[1]);
        $this->assertSame('Verified BAST documents with read-only level access.', $raw['tailored_cv']['experiences'][0]['bullet_points'][0]['content']);

        $this->assertCount(2, $raw['meta']['tense_normalized']);
        $prompt = Http::recorded()[0][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('PAST TENSE FOR FINISHED WORK', $prompt);
    }

    public function test_ongoing_experience_and_unknown_verbs_are_left_alone(): void
    {
        $decoded = $this->cvOutput('S.', 'Spearhead unit tests for the parsing logic.', null, 'Verify BAST documents.');
        $decoded['tailored_cv']['experiences'][0]['end_date'] = null; // still working there

        $result = $this->invokeEngine('normalizeBulletTense', $decoded);

        $this->assertSame([], $result['changes']);
        $this->assertSame('Verify BAST documents.', $result['decoded']['tailored_cv']['experiences'][0]['bullet_points'][0]['content']);
        $this->assertSame('Spearhead unit tests for the parsing logic.', $result['decoded']['tailored_cv']['projects'][0]['bullet_points'][0]['content']);

        foreach (['Build' => 'Built', 'Develop' => 'Developed', 'Integrate' => 'Integrated', 'Design' => 'Designed', 'Implement' => 'Implemented'] as $base => $past) {
            $this->assertSame(["{$past} the module.", true], $this->invokeEngine('toPastTenseBullet', "{$base} the module."));
        }
        $this->assertSame(['Builds the module.', false], $this->invokeEngine('toPastTenseBullet', 'Builds the module.'));
    }

    // ---- Intensifier adverbs ----------------------------------------------

    public function test_intensifiers_absent_from_source_are_flagged_as_overclaim(): void
    {
        $cases = [
            'independently' => 'Independently implemented unit tests for the parsing logic.',
            'securely' => 'Implemented unit tests that securely cover the parsing logic.',
            'seamlessly' => 'Seamlessly implemented unit tests for the parsing logic.',
            'efficiently' => 'Efficiently implemented unit tests for the parsing logic.',
            'robust' => 'Implemented robust unit tests for the parsing logic.',
            'secara mandiri' => 'Mengimplementasikan unit test secara mandiri.',
        ];

        foreach ($cases as $word => $bullet) {
            $issues = $this->invokeEngine('collectFaithfulnessIssues', $this->masterProfile(), $this->cvOutput('S.', $bullet), 'en');
            $hits = array_values(array_filter($issues, fn ($i) => $i['type'] === 'overclaim' && $i['phrase'] === $word));

            $this->assertCount(1, $hits, "'{$word}' should be flagged");
            $this->assertSame('projects[SIPANTAU] bullet #' . $this->projBulletId, $hits[0]['location']);
        }
    }

    public function test_intensifier_present_in_source_is_allowed(): void
    {
        $this->project->bulletPoints()->whereKey($this->projBulletId)->update([
            'content' => 'Mengimplementasikan unit test secara mandiri dan efisien untuk logika parsing.',
        ]);

        $out = $this->cvOutput('S.', 'Independently and efficiently implemented unit tests for the parsing logic.');
        $issues = $this->invokeEngine('collectFaithfulnessIssues', $this->masterProfile(), $out, 'en');

        $this->assertSame([], array_values(array_filter($issues, fn ($i) => in_array($i['phrase'], ['independently', 'efficiently'], true))));
    }

    public function test_intensifier_drift_triggers_the_retry(): void
    {
        $bad = $this->cvOutput('Informatics graduate.', 'Seamlessly implemented unit tests for the parsing logic.');
        $good = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($good)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        Http::assertSentCount(2);
        $this->assertSame(3, $raw['meta']['faithfulness_retry']['skor_before']); // overclaim = 3
        $this->assertTrue($raw['meta']['faithfulness_retry']['applied']);
        $this->assertSame('Implemented unit tests for the parsing logic.', $raw['tailored_cv']['projects'][0]['bullet_points'][0]['content']);
    }
}
