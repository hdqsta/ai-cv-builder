@extends('layouts.app')

@section('content')
<div class="max-w-5xl mx-auto py-6 space-y-8">

    @php
        // ---- Stage detection (used by the failed-state retry button) ----
        $hasTailoredRaw = !empty($generatedCv->tailored_cv_raw) && !empty($generatedCv->tailored_cv_raw['tailored_cv']);
        $hasFinal = !empty($generatedCv->tailored_cv_final) && !empty($generatedCv->tailored_cv_final['tailored_cv']);
        $hasValidAtsScore = is_array($atsScore) && isset($atsScore['score']['match_percentage']);
        $isScoringStageFailed = $generatedCv->status->value === 'failed' && $hasFinal && !$hasValidAtsScore;
        $isTailoringStageFailed = $generatedCv->status->value === 'failed' && !$hasTailoredRaw;
    @endphp

    @if ($generatedCv->is_mock)
        <div class="notice notice-bad" role="alert" data-mock-banner>
            <div class="text-lg font-semibold text-bad">MOCK RESULT</div>
            <p class="text-sm mt-1">Sesi ini dihasilkan oleh engine mock lokal (GEMINI_API_KEY kosong atau <code>mock</code>), bukan oleh AI. Isinya placeholder. Download PDF/DOCX dinonaktifkan; isi API key yang valid lalu generate ulang.</p>
        </div>
    @endif

    @if (!$generatedCv->is_mock && !empty($generatedCv->pdf_stats['warnings']))
        <div class="notice notice-warn space-y-1" data-pdf-warnings>
            <div class="font-semibold text-warn">Peringatan PDF (ekspor terakhir)</div>
            @foreach ($generatedCv->pdf_stats['warnings'] as $pdfWarning)
                <div>&bull; {{ $pdfWarning }}</div>
            @endforeach
        </div>
    @endif

    <!-- Top Header & Status Banner -->
    <div class="space-y-5">
        <div class="space-y-2">
            <div class="flex items-center gap-3 flex-wrap">
                <span class="text-sm font-semibold text-ink-3">CV Session #{{ $generatedCv->id }}</span>

                @if ($generatedCv->status->value === 'pending')
                    <span class="tag bg-warn-bg text-warn border-current">
                        Status: Pending (Siap Generate)
                    </span>
                @elseif ($generatedCv->status->value === 'tailoring')
                    <span class="tag">
                        Status: Memproses AI Tailoring...
                    </span>
                @elseif ($generatedCv->status->value === 'scoring')
                    <span class="tag bg-warn-bg text-warn border-current">
                        Status: Menghitung Skor ATS...
                    </span>
                @elseif ($generatedCv->status->value === 'failed')
                    <span class="tag bg-bad-bg text-bad border-current">
                        Status: Gagal
                        @if ($isScoringStageFailed)
                            (Tahap ATS Scoring)
                        @else
                            (Error / Hard Constraint Failed)
                        @endif
                    </span>
                @elseif ($generatedCv->status->value === 'completed')
                    <span class="tag bg-good-bg text-good border-current">
                        Status: Selesai
                    </span>
                @else
                    <span class="tag bg-good-bg text-good border-current">
                        Status: Review & Edit Versi Final
                    </span>
                @endif

                @if ($hasFinal)
                    <span class="tag">
                        Versi Final Tersimpan
                    </span>
                @endif

                @if ($hasValidAtsScore)
                    <span class="tag">
                        ATS: {{ $atsScore['score']['match_percentage'] }}%
                    </span>
                @endif

                @if (!empty($generatedCv->custom_instructions))
                    <span class="tag max-w-[280px] truncate"
                          title="{{ $generatedCv->custom_instructions }}">
                        Prompt tambahan aktif
                    </span>
                @endif
            </div>

            <h1 class="text-2xl sm:text-3xl font-medium">AI CV Tailoring Studio</h1>
            <p class="text-sm text-ink-3">Review dan edit hasil reframing AI. Simpan versi final untuk menghasilkan dokumen PDF siap kirim yang ATS-friendly, lalu cek skor kecocokan terhadap JD.</p>
        </div>

        <!-- Header Action Buttons -->
        <div class="flex items-center gap-3 flex-wrap">
            @if ($hasFinal || ($generatedCv->is_instant_check && empty($generatedCv->raw_cv_text) && $generatedCv->status->value === 'completed'))
                @if ($generatedCv->is_mock)
                <span class="btn" aria-disabled="true" title="Dinonaktifkan: hasil MOCK">Download PDF (dinonaktifkan)</span>
                <span class="btn" aria-disabled="true" title="Dinonaktifkan: hasil MOCK">Download Word (dinonaktifkan)</span>
                @else
                <a href="{{ route('tailoring.pdf', $generatedCv) }}" target="_blank" class="btn">
                    <span>Download PDF</span>
                </a>
                <a href="{{ route('tailoring.docx', $generatedCv) }}" class="btn">
                    <span>Download Word (.docx)</span>
                </a>
                @endif
            @endif

            {{-- promote to tailoring button (only for instant check, completed state, NOT raw pdf upload) --}}
            @if ($generatedCv->is_instant_check && empty($generatedCv->raw_cv_text) && $generatedCv->status->value === 'completed')
                <form action="{{ route('tailoring.promote', $generatedCv) }}" method="POST" data-busy-form>
                    @csrf
                    <button type="submit" class="btn btn-primary">
                        <span>Mulai AI Tailoring Posisi Ini</span>
                    </button>
                </form>
            @endif

            {{-- Re-tailor Key Projects (translate + align with JD) for the saved version --}}
            @if (!$generatedCv->is_instant_check && !empty($tailoredData['projects']) && !in_array($generatedCv->status->value, ['scoring', 'tailoring']))
                <form action="{{ route('tailoring.projects.retailor', $generatedCv) }}" method="POST"
                      data-confirm="AI akan men-tailor ulang SEMUA key project (terjemah + sesuaikan dengan JD). Editan yang belum disimpan akan hilang. Lanjutkan?">
                    @csrf
                    <button type="submit" title="Terjemahkan & sesuaikan semua key project dengan bahasa CV dan Job Description"
                            class="btn">
                        <span>Tailor Ulang Key Projects</span>
                    </button>
                </form>
            @endif

            {{-- Epic 4: ATS Score button (only meaningful when final version exists, or instant check) --}}
            @if ((($hasFinal && !$generatedCv->is_instant_check) || ($generatedCv->is_instant_check && $generatedCv->status->value === 'completed')) && !in_array($generatedCv->status->value, ['scoring', 'tailoring']))
                <form action="{{ route('tailoring.score', $generatedCv) }}" method="POST">
                    @csrf
                    <button type="submit" class="btn">
                        <span>
                            @if ($hasValidAtsScore)
                                Hitung Ulang Skor ATS
                            @else
                                Cek Skor ATS
                            @endif
                        </span>
                    </button>
                </form>
            @endif

            @if (in_array($generatedCv->status->value, ['pending', 'failed']) && $isTailoringStageFailed)
                <form action="{{ route('tailoring.generate', $generatedCv) }}" method="POST" data-busy-form id="generate-form">
                    @csrf
                    <button type="submit" id="generate-btn" class="btn btn-primary">
                        <span>Coba Lagi (Tailoring)</span>
                    </button>
                </form>
            @endif
        </div>
    </div>

    <!-- Job Description Collapsible Accordion -->
    <details class="sheet group">
        <summary class="p-4 cursor-pointer flex items-center justify-between text-sm font-semibold text-ink-2 hover:bg-raised">
            <span class="flex items-center gap-2">
                Lihat Teks Job Description Target
            </span>
            <svg class="icon group-open:rotate-180" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
        </summary>
        <div class="p-4 border-t border-line bg-raised">
            <p class="text-sm text-ink-2 font-mono whitespace-pre-wrap">{{ $generatedCv->job_description }}</p>
        </div>
    </details>

    <!-- STATE 1: PENDING -->
    @if ($generatedCv->status->value === 'pending')
        @if ($generatedCv->is_instant_check)
            <div class="sheet p-10 text-center space-y-6">
                <div class="space-y-2 max-w-md mx-auto">
                    <h2 class="text-xl font-semibold text-ink">Siap untuk Cek ATS & Kesesuaian Posisi</h2>
                    <p class="text-sm text-ink-3">
                        Sistem akan menganalisis kesesuaian <strong>Master Profile Anda saat ini</strong> dengan posisi target <strong>"{{ $generatedCv->target_position }}"</strong> dan Job Description yang diberikan secara langsung.
                    </p>
                </div>
                <form action="{{ route('tailoring.score', $generatedCv) }}" method="POST">
                    @csrf
                    <button type="submit" class="btn btn-primary">
                        Mulai Analisis ATS Instan
                    </button>
                </form>
            </div>
        @else
            <div class="sheet p-10 text-center space-y-6">
                <div class="space-y-2 max-w-md mx-auto">
                    <h2 class="text-xl font-semibold text-ink">Siap untuk Memulai AI Tailoring</h2>
                    <p class="text-sm text-ink-3">
                        Klik tombol di bawah untuk memproses Master Profile Anda dengan Job Description di atas menggunakan AI Gemini.
                    </p>
                </div>
                <form action="{{ route('tailoring.generate', $generatedCv) }}" method="POST" data-busy-form>
                    @csrf
                    <button type="submit" class="btn btn-primary">
                        Mulai AI Tailoring Now
                    </button>
                </form>
            </div>

            @include('tailoring.partials.refine-panel')
        @endif

    <!-- STATE 2: FAILED -->
    @elseif ($generatedCv->status->value === 'failed')
        <div class="notice notice-bad space-y-6">
            <div class="flex items-start gap-4">
                <div class="space-y-2 flex-1">
                    <h2 class="text-lg font-semibold text-bad">
                        @if ($isScoringStageFailed)
                            Proses ATS Scoring Gagal
                        @else
                            Proses Tailoring Gagal / Hard Constraint Violations
                        @endif
                    </h2>
                    <p class="text-sm text-bad">
                        @if ($isScoringStageFailed && is_array($atsError))
                            {{ $atsError['error'] ?? 'Terjadi kesalahan saat menghitung skor ATS.' }}
                        @else
                            {{ is_string($errorData) ? $errorData : ($errorData['error'] ?? 'Terjadi kesalahan sistem saat pemrosesan AI.') }}
                        @endif
                    </p>

                    @if (!$isScoringStageFailed && is_array($errorData) && !empty($errorData['invalid_ids']))
                        <div class="mt-3 p-3 rounded-md bg-raised border border-bad text-sm font-mono text-bad">
                            <strong>Invalid/Fabricated IDs Detected:</strong> {{ implode(', ', $errorData['invalid_ids']) }}
                        </div>
                    @endif
                </div>
            </div>

            <div class="flex justify-end pt-2 border-t border-bad">
                @if ($isScoringStageFailed)
                    {{-- Tailoring sudah berhasil; hanya ulangi tahap scoring --}}
                    <form action="{{ route('tailoring.score', $generatedCv) }}" method="POST">
                        @csrf
                        <button type="submit" class="btn btn-danger">
                            Coba Lagi (Scoring)
                        </button>
                    </form>
                @else
                    {{-- Gagal sebelum final tersimpan → regenerate dari awal --}}
                    <form action="{{ route('tailoring.generate', $generatedCv) }}" method="POST" data-busy-form>
                        @csrf
                        <button type="submit" class="btn btn-danger">
                            Coba Lagi (Re-generate)
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @include('tailoring.partials.refine-panel')

    <!-- STATE 3: SCORING (in progress) -->
    @elseif ($generatedCv->status->value === 'scoring')
        <div class="notice notice-warn space-y-4 text-center">
            <h2 class="text-base font-semibold text-warn">Sedang menghitung skor ATS...</h2>
            <p class="text-sm text-warn max-w-md mx-auto">
                AI sedang menganalisis kecocokan antara CV final Anda dengan Job Description target. Halaman akan otomatis menampilkan hasilnya setelah selesai.
            </p>
            <script>
                setTimeout(function () { window.location.reload(); }, 4000);
            </script>
        </div>

    <!-- STATE 3.5: INSTANT CHECK COMPLETED (READ-ONLY PROFILE PREVIEW) -->
    @elseif ($generatedCv->is_instant_check && $generatedCv->status->value === 'completed')
        @if (!empty($generatedCv->raw_cv_text))
            <div class="space-y-6">
                <!-- Alert Banner -->
                <div class="sheet p-4 bg-raised text-sm text-ink">
                    <span class="font-semibold text-ink-2">Info Cek PDF Instan:</span> Penilaian ATS di bawah dihitung langsung berdasarkan file dokumen yang Anda unggah secara independen tanpa dipengaruhi oleh Master Profile Anda.
                </div>

                <!-- Raw Text Preview Card -->
                <div class="sheet p-6 space-y-3">
                    <h2 class="text-sm font-semibold text-ink-3">Ekstraksi Teks CV Dokumen</h2>
                    <div class="p-4 rounded-md bg-raised border border-line text-sm text-ink-2 font-mono max-h-[400px] overflow-y-auto whitespace-pre-wrap">{{ $generatedCv->raw_cv_text }}</div>
                </div>
            </div>
        @else
            <div class="space-y-6">
                <!-- Alert Banner -->
                <div class="sheet p-4 bg-raised text-sm text-ink">
                    <span class="font-semibold text-ink-2">Info Cek Instan:</span> Penilaian ATS di bawah dihitung langsung berdasarkan <strong>Master Profile Anda saat ini</strong> (tanpa tailoring). Jika ingin meningkatkan relevansi dan menyelaraskan isi CV Anda dengan Job Description ini, silakan klik tombol <strong>"Mulai AI Tailoring Posisi Ini"</strong> di atas.
                </div>

                <!-- Profile Summary Preview -->
                <div class="sheet p-6 space-y-3">
                    <h2 class="text-sm font-semibold text-ink-3">Executive Summary</h2>
                    <p class="text-sm text-ink">{{ $masterProfile['summary'] ?? 'Tidak ada ringkasan eksekutif.' }}</p>
                </div>

                <!-- Experiences Preview -->
                <div class="sheet p-6 space-y-4">
                    <h2 class="text-sm font-semibold text-ink-3">Pengalaman Kerja</h2>
                    <div class="space-y-4">
                        @forelse ($masterProfile['experiences'] ?? [] as $exp)
                            <div class="border-l-2 border-line pl-4 space-y-1">
                                <h3 class="text-sm font-semibold text-ink">{{ $exp['position'] }} di <span class="text-ink-2 font-semibold">{{ $exp['company'] }}</span></h3>
                                <ul class="list-disc list-inside text-sm text-ink-2 space-y-1 mt-1">
                                    @foreach ($exp['bullet_points'] ?? [] as $bullet)
                                        <li>{{ is_array($bullet) ? ($bullet['content'] ?? '') : $bullet }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @empty
                            <p class="text-sm text-ink-3">Tidak ada riwayat pengalaman.</p>
                        @endforelse
                    </div>
                </div>

                <!-- Skills Preview -->
                <div class="sheet p-6 space-y-3">
                    <h2 class="text-sm font-semibold text-ink-3">Skills Inventory</h2>
                    <div class="flex flex-wrap gap-2">
                        @forelse ($masterProfile['skills'] ?? [] as $sk)
                            <span class="tag">{{ $sk }}</span>
                        @empty
                            <p class="text-sm text-ink-3">Tidak ada keahlian terdaftar.</p>
                        @endforelse
                    </div>
                </div>

                <!-- Projects Preview -->
                <div class="sheet p-6 space-y-4">
                    <h2 class="text-sm font-semibold text-ink-3">Proyek & Portofolio</h2>
                    <div class="space-y-4">
                        @forelse ($masterProfile['projects'] ?? [] as $proj)
                            <div class="border-l-2 border-line pl-4 space-y-1">
                                <h3 class="text-sm font-semibold text-ink">{{ $proj['name'] }}</h3>
                                <ul class="list-disc list-inside text-sm text-ink-2 space-y-1 mt-1">
                                    @foreach ($proj['bullet_points'] ?? [] as $bullet)
                                        <li>{{ is_array($bullet) ? ($bullet['content'] ?? '') : $bullet }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @empty
                            <p class="text-sm text-ink-3">Tidak ada proyek terdaftar.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        @endif

    <!-- STATE 4: REVIEW / EDITABLE FORM -->
    @elseif ($tailoredData)
        @php
            $rawPayload = $generatedCv->tailored_cv_raw ?? [];
            $gaps = $rawPayload['gaps'] ?? ($rawPayload['tailored_cv']['gaps'] ?? []);
            $suggestions = $rawPayload['suggestions'] ?? ($rawPayload['tailored_cv']['suggestions'] ?? []);
            $warnings = $rawPayload['warnings'] ?? [];
            $headline = $generatedCv->target_position ?: ($rawPayload['headline'] ?? ($rawPayload['tailored_cv']['headline'] ?? ''));
        @endphp

        {{-- Model that actually produced this result (may differ from the chosen one after a fallback) --}}
        @php $modelMeta = $rawPayload['meta'] ?? []; @endphp
        @if (!empty($modelMeta['model_used']))
            <p class="text-sm text-ink-3" data-model-used>
                Model: <span class="font-semibold text-ink">{{ $modelMeta['model_used'] }}</span>
                @if (!empty($modelMeta['model_fallback']['from']))
                    <span class="text-warn">(fallback dari {{ $modelMeta['model_fallback']['from'] }} karena {{ $modelMeta['model_fallback']['reason'] ?? 'error' }})</span>
                @endif
            </p>
        @endif

        {{-- Deterministic Faithfulness Warnings Banner --}}
        @if (!empty($warnings))
            <div class="notice notice-warn space-y-2">
                <div class="flex items-center gap-2 text-warn font-semibold text-sm">
                    <span>Catatan Integritas & Verifikasi Klaim (AI Quality Check)</span>
                </div>
                <p class="text-sm text-warn">
                    Sistem mendeteksi beberapa kata klaim kuat, keahlian, atau angka yang memerlukan perhatian Anda sebelum dikirim ke HRD:
                </p>
                <ul class="list-disc list-inside text-sm text-warn space-y-1 pt-1">
                    @foreach ($warnings as $w)
                        <li>{{ $w }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Gaps & Suggestions Cards --}}
        @if (!empty($gaps) || !empty($suggestions))
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @if (!empty($gaps))
                    <div class="notice notice-bad space-y-2">
                        <div class="flex items-center gap-2 text-bad font-semibold text-sm">
                            <span>Kesenjangan Kualifikasi (JD vs Profil)</span>
                        </div>
                        <p class="text-sm text-bad">
                            Poin berikut diminta oleh JD tetapi tidak ditemukan buktinya di Master Profile Anda. Engine <strong>sengaja tidak mengarangnya</strong> di riwayat kerja:
                        </p>
                        <ul class="list-disc list-inside text-sm text-bad space-y-1 pt-1">
                            @foreach ($gaps as $g)
                                <li>{{ $g }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (!empty($suggestions))
                    <div class="sheet p-5 space-y-2">
                        <div class="flex items-center gap-2 text-ink-2 font-semibold text-sm">
                            <span>Saran Penguatan Konten</span>
                        </div>
                        <p class="text-sm text-ink-2">
                            Rekomendasi dari AI untuk memperkuat daya saing CV Anda:
                        </p>
                        <ul class="list-disc list-inside text-sm text-ink-2 space-y-1 pt-1">
                            @foreach ($suggestions as $s)
                                <li>{{ $s }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif

        @include('tailoring.partials.refine-panel')

        <form action="{{ route('tailoring.finalize', $generatedCv) }}" method="POST" class="space-y-8">
            @csrf

            <!-- Target Headline -->
            <div class="sheet p-6 sm:p-8 space-y-2">
                <label for="headline" class="block text-sm font-semibold text-ink-2">
                    Target Headline / Posisi CV <span class="text-ink-3 font-normal">(Ditampilkan di bawah nama kandidat pada PDF & Word)</span>
                </label>
                <input
                    type="text"
                    id="headline" name="headline"
                    value="{{ old('headline', $headline) }}"
                    placeholder="Contoh: Staf IT / IT Generalist"
                    class="w-full">
            </div>

            <!-- 1. Tailored Summary -->
            <div class="sheet p-6 sm:p-8 space-y-4">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-ink flex items-center gap-2">
                        1. Executive Summary (Tailored)
                    </h2>
                    <span class="tag">
                        Dapat Diedit
                    </span>
                </div>
                <textarea
                    aria-label="Executive Summary"
                    name="summary"
                    rows="4"
                    class="w-full"
                    required
                >{{ old('summary', $tailoredData['summary'] ?? '') }}</textarea>
            </div>

            @php $experienceFirst = $generatedCv->track === 'ops'; @endphp
            @if ($experienceFirst)
                @include('tailoring.partials.review-experiences')
            @endif

            <!-- 2. Key Projects -->
            @php
                $tailoredProjects = $tailoredData['projects'] ?? [];
                $projectsInCv = collect($tailoredProjects)
                    ->pluck('source_id')
                    ->filter()
                    ->map(fn ($id) => (string) $id)
                    ->all();
                $pickableProjects = ($masterProjects ?? collect())
                    ->reject(fn ($project) => in_array((string) $project->id, $projectsInCv, true));
            @endphp

            @if (!empty($tailoredProjects) || ($masterProjects ?? collect())->isNotEmpty())
                <div id="tailored-projects" class="sheet p-6 sm:p-8 space-y-6">
                    <div class="flex items-center justify-between gap-3 border-b border-line pb-3">
                        <h2 class="text-base font-semibold text-ink flex items-center gap-2">
                            {{ $experienceFirst ? 3 : 2 }}. Key Projects
                        </h2>
                        <span class="tag">
                            {{ count($tailoredProjects) }} Proyek di CV
                        </span>
                    </div>

                    @if (empty($tailoredProjects))
                        <p class="text-sm text-ink-3">
                            Belum ada proyek di versi CV ini. Pilih proyek dari Master Profile di bawah untuk menambahkannya.
                        </p>
                    @endif

                    <div class="divide-y divide-line">
                        @foreach ($tailoredProjects as $projIndex => $proj)
                            <div data-project-card class="py-6 first:pt-0 last:pb-0 space-y-3">
                                <input type="hidden" name="projects[{{ $projIndex }}][source_id]" value="{{ $proj['source_id'] ?? '' }}">
                                <input type="checkbox" name="projects[{{ $projIndex }}][remove]" value="1" class="hidden" data-project-remove-input>

                                <div class="flex items-start justify-between gap-3">
                                    <div class="flex-1">
                                        <label for="projects[{{ $projIndex }}][name]" class="block text-sm font-medium text-ink-3 mb-1">Nama Proyek</label>
                                        <input type="text" id="projects[{{ $projIndex }}][name]" name="projects[{{ $projIndex }}][name]" value="{{ $proj['name'] }}" required
                                               class="w-full">
                                    </div>

                                    <button type="button" data-project-remove-toggle
                                            class="btn btn-danger shrink-0 mt-6">
                                        Hapus dari CV
                                    </button>
                                </div>

                                @if (!empty($proj['tech_stack']))
                                    <div class="flex flex-wrap gap-1.5">
                                        @foreach ($proj['tech_stack'] as $ts)
                                            <span class="tag">{{ $ts }}</span>
                                            <input type="hidden" name="projects[{{ $projIndex }}][tech_stack][]" value="{{ $ts }}">
                                        @endforeach
                                    </div>
                                @endif

                                <div class="space-y-2 pt-2">
                                    <label class="block text-sm font-semibold text-ink-2">Deskripsi Poin Proyek</label>
                                    @foreach ($proj['bullet_points'] ?? [] as $bIndex => $b)
                                        <div>
                                            <input type="hidden" name="projects[{{ $projIndex }}][bullet_points][{{ $bIndex }}][source_bullet_id]" value="{{ is_array($b) ? $b['source_bullet_id'] : '' }}">
                                            <textarea aria-label="Poin" name="projects[{{ $projIndex }}][bullet_points][{{ $bIndex }}][content]" rows="2" required
                                                      class="w-full">{{ is_array($b) ? ($b['content'] ?? '') : $b }}</textarea>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>

                    {{-- Reselect projects from Master Profile (re-add ones dropped by AI or removed earlier) --}}
                    @if ($pickableProjects->isNotEmpty())
                        <div class="pt-6 border-t border-dashed border-control space-y-3">
                            <div class="flex items-start gap-2.5">
                                <div class="space-y-1">
                                    <h3 class="text-sm font-semibold text-ink">Pilih Ulang Proyek dari Master Profile</h3>
                                    <p class="text-sm text-ink-3">
                                        Centang proyek yang ingin dimasukkan (kembali) ke CV ini, lalu klik <strong class="text-ink-2">Simpan Versi Final</strong>.
                                        Proyek yang baru ditambahkan akan <strong class="text-ink-2">di-tailor otomatis oleh AI</strong> (diterjemahkan ke bahasa CV &amp; disesuaikan dengan Job Description).
                                    </p>
                                </div>
                            </div>

                            <div>
                                @foreach ($pickableProjects as $masterProject)
                                    <label class="flex items-start gap-3 py-3 border-t border-line cursor-pointer">
                                        <input type="checkbox" name="add_project_ids[]" value="{{ $masterProject->id }}"
                                               class="mt-0.5">
                                        <span class="flex-1 space-y-1">
                                            <span class="block text-sm font-semibold text-ink">{{ $masterProject->name }}</span>
                                            @if (!empty($masterProject->tech_stack))
                                                <span class="flex flex-wrap gap-1">
                                                    @foreach ($masterProject->tech_stack as $tech)
                                                        <span class="tag">{{ $tech }}</span>
                                                    @endforeach
                                                </span>
                                            @endif
                                            <span class="block text-sm text-ink-3">{{ $masterProject->bulletPoints->count() }} poin pencapaian</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @elseif (!empty($tailoredProjects))
                        <p class="text-sm text-ink-3">
                            Semua proyek dari Master Profile sudah ada di CV ini.
                        </p>
                    @endif
                </div>

                <script>
                    (function () {
                        document.querySelectorAll('[data-project-card]').forEach(function (card) {
                            var input = card.querySelector('[data-project-remove-input]');
                            var toggle = card.querySelector('[data-project-remove-toggle]');
                            if (!input || !toggle) return;

                            function sync() {
                                var marked = input.checked;
                                card.classList.toggle('opacity-50', marked);
                                toggle.textContent = marked ? 'Batalkan hapus' : 'Hapus dari CV';
                                toggle.classList.toggle('btn-danger', !marked);
                            }

                            toggle.addEventListener('click', function () {
                                input.checked = !input.checked;
                                sync();
                            });

                            sync();
                        });
                    })();
                </script>
            @endif

            @unless ($experienceFirst)
                @include('tailoring.partials.review-experiences')
            @endunless

            <!-- 4. Education -->
            <div class="sheet p-6 sm:p-8 space-y-6">
                <h2 class="text-base font-semibold text-ink flex items-center gap-2 border-b border-line pb-3">
                    4. Pendidikan
                </h2>

                <div class="divide-y divide-line">
                    @foreach ($tailoredData['education'] ?? [] as $eduIndex => $edu)
                        <div class="py-6 first:pt-0 last:pb-0 grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <input type="hidden" name="education[{{ $eduIndex }}][source_id]" value="{{ $edu['source_id'] }}">

                            <div>
                                <label for="education[{{ $eduIndex }}][institution]" class="block text-sm font-medium text-ink-3 mb-1">Institusi Pendidikan</label>
                                <input type="text" id="education[{{ $eduIndex }}][institution]" name="education[{{ $eduIndex }}][institution]" value="{{ $edu['institution'] }}" required
                                       class="w-full">
                            </div>
                            <div>
                                <label for="education[{{ $eduIndex }}][degree]" class="block text-sm font-medium text-ink-3 mb-1">Gelar / Jurusan</label>
                                <input type="text" id="education[{{ $eduIndex }}][degree]" name="education[{{ $eduIndex }}][degree]" value="{{ $edu['degree'] }}" required
                                       class="w-full">
                            </div>
                            <div>
                                <label for="education[{{ $eduIndex }}][start_date]" class="block text-sm font-medium text-ink-3 mb-1">Tanggal Mulai</label>
                                <input type="text" id="education[{{ $eduIndex }}][start_date]" name="education[{{ $eduIndex }}][start_date]" value="{{ $edu['start_date'] }}" required
                                       class="w-full">
                            </div>
                            <div>
                                <label for="education[{{ $eduIndex }}][end_date]" class="block text-sm font-medium text-ink-3 mb-1">Tanggal Selesai</label>
                                <input type="text" id="education[{{ $eduIndex }}][end_date]" name="education[{{ $eduIndex }}][end_date]" value="{{ $edu['end_date'] ?? '' }}"
                                       class="w-full">
                            </div>
                            <div class="sm:col-span-2">
                                <label for="education[{{ $eduIndex }}][notes]" class="block text-sm font-medium text-ink-3 mb-1">Catatan Akademik / IPK (Opsional)</label>
                                <input type="text" id="education[{{ $eduIndex }}][notes]" name="education[{{ $eduIndex }}][notes]" value="{{ $edu['notes'] ?? '' }}"
                                       placeholder="Contoh: IPK 3.50 / 4.00"
                                       class="w-full">
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <!-- 5. Highlighted Skills -->
            <div class="sheet p-6 sm:p-8 space-y-6">
                <h2 class="text-base font-semibold text-ink flex items-center gap-2 border-b border-line pb-3">
                    5. Highlighted Skills & Competencies
                </h2>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-10 gap-y-8" id="skill-groups">
                    @foreach ($tailoredData['skills_highlighted'] ?? [] as $skIndex => $skGroup)
                        <div class="skill-group-card space-y-3" data-sk-index="{{ $skIndex }}">
                            <div class="flex items-center gap-2">
                                <input type="text" name="skills_highlighted[{{ $skIndex }}][category]" value="{{ $skGroup['category'] }}" aria-label="Nama kelompok skill" required
                                       class="w-full">
                                <button type="button" class="btn-quiet text-bad js-remove-skill-group" title="Hapus kelompok" aria-label="Hapus kelompok">&times;</button>
                            </div>

                            <div class="space-y-2 js-skill-list">
                                @foreach ($skGroup['skills'] ?? [] as $sSubIndex => $skName)
                                    <div class="flex items-center gap-2 js-skill-row">
                                        <input type="text" name="skills_highlighted[{{ $skIndex }}][skills][]" value="{{ $skName }}" aria-label="Skill" required
                                               class="w-full">
                                        <button type="button" class="btn-quiet text-bad js-remove-skill" title="Hapus skill" aria-label="Hapus skill">&times;</button>
                                    </div>
                                @endforeach
                            </div>
                            <button type="button" class="js-add-skill btn btn-sm">+ Tambah skill</button>
                        </div>
                    @endforeach
                </div>
                <button type="button" id="js-add-skill-group" class="btn">+ Tambah kelompok skill</button>

                <script>
                (function () {
                    const wrap = document.getElementById('skill-groups');
                    if (!wrap) return;
                    const inputCls = 'w-full';
                    const nextIndex = () => {
                        let max = -1;
                        wrap.querySelectorAll('.skill-group-card').forEach(c => { max = Math.max(max, parseInt(c.dataset.skIndex, 10) || 0); });
                        return max + 1;
                    };
                    const skillRow = (idx, value) => {
                        const row = document.createElement('div');
                        row.className = 'flex items-center gap-2 js-skill-row';
                        const inp = document.createElement('input');
                        inp.type = 'text'; inp.required = true; inp.setAttribute('aria-label', 'Skill'); inp.className = inputCls;
                        inp.name = 'skills_highlighted[' + idx + '][skills][]'; inp.value = value || '';
                        const del = document.createElement('button');
                        del.type = 'button'; del.className = 'btn-quiet text-bad js-remove-skill';
                        del.title = 'Hapus skill'; del.setAttribute('aria-label', 'Hapus skill'); del.innerHTML = '&times;';
                        row.append(inp, del);
                        return row;
                    };
                    wrap.addEventListener('click', (e) => {
                        const card = e.target.closest('.skill-group-card');
                        if (e.target.closest('.js-add-skill') && card) {
                            const row = skillRow(card.dataset.skIndex, '');
                            card.querySelector('.js-skill-list').appendChild(row);
                            row.querySelector('input').focus();
                        } else if (e.target.closest('.js-remove-skill')) {
                            e.target.closest('.js-skill-row').remove();
                        } else if (e.target.closest('.js-remove-skill-group') && card) {
                            card.remove();
                        }
                    });
                    document.getElementById('js-add-skill-group').addEventListener('click', () => {
                        const idx = nextIndex();
                        const card = document.createElement('div');
                        card.className = 'skill-group-card space-y-3';
                        card.dataset.skIndex = idx;
                        card.innerHTML =
                            '<div class="flex items-center gap-2">' +
                            '<input type="text" required aria-label="Nama kelompok skill" placeholder="Nama kelompok (mis. Tools)" class="w-full">' +
                            '<button type="button" class="btn-quiet text-bad js-remove-skill-group" title="Hapus kelompok" aria-label="Hapus kelompok">&times;</button></div>' +
                            '<div class="space-y-2 js-skill-list"></div>' +
                            '<button type="button" class="js-add-skill btn btn-sm">+ Tambah skill</button>';
                        card.querySelector('input').name = 'skills_highlighted[' + idx + '][category]';
                        card.querySelector('.js-skill-list').appendChild(skillRow(idx, ''));
                        wrap.appendChild(card);
                        card.querySelector('input').focus();
                    });
                })();
                </script>
            </div>

            <!-- Submit Finalize Form Bar -->
            <div class="sheet px-4 py-3 sm:px-6 sm:py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 sticky bottom-4 z-40 shadow-lg">
                <div class="hidden sm:block text-sm text-ink-2">
                    Periksa kembali suntingan Anda. Klik <strong class="text-ink-2">Simpan Versi Final</strong> untuk mengunci konten yang siap dicetak ke PDF.
                </div>

                <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                    @if ($hasFinal)
                        @if ($generatedCv->is_mock)
                        <span class="btn" aria-disabled="true">Pratinjau PDF (MOCK)</span>
                        <span class="btn" aria-disabled="true">Download Word (MOCK)</span>
                        @else
                        <a href="{{ route('tailoring.pdf', $generatedCv) }}" target="_blank" class="btn">
                            Pratinjau PDF
                        </a>
                        <a href="{{ route('tailoring.docx', $generatedCv) }}" class="btn">
                            Download Word (.docx)
                        </a>
                        @endif
                    @endif

                    <button type="submit" class="btn btn-primary">
                        Simpan Versi Final
                    </button>
                </div>
            </div>
        </form>

        <!-- ============================================================== -->
        <!-- EPIC 4: ATS SCORING RESULT SECTION (rendered after the form)    -->
        <!-- ============================================================== -->
        @if ($hasValidAtsScore)
            @php
                $score = $atsScore['score'];
                $feedback = $atsScore['feedback'] ?? [];
                $matched = $score['matched_keywords'] ?? [];
                $missing = $score['missing_keywords'] ?? [];
                $percentage = (int) $score['match_percentage'];

                // colour band for the big percentage number
                if ($percentage >= 75) {
                    $pctColor = 'text-good';
                    $pctRing = 'bg-good';
                    $pctLabel = 'Kecocokan Kuat';
                } elseif ($percentage >= 50) {
                    $pctColor = 'text-warn';
                    $pctRing = 'bg-warn';
                    $pctLabel = 'Kecocokan Cukup';
                } else {
                    $pctColor = 'text-bad';
                    $pctRing = 'bg-bad';
                    $pctLabel = 'Kecocokan Lemah';
                }
            @endphp
            <div class="sheet p-6 sm:p-8 space-y-6">
                <div class="flex items-center justify-between gap-4 flex-wrap">
                    <h2 class="text-base sm:text-lg font-semibold text-ink flex items-center gap-2">
                        6. ATS Scoring Result
                    </h2>
                </div>

                {{-- Big percentage + progress bar --}}
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6 items-center">
                    <div class="md:col-span-1 space-y-1">
                        <div class="text-sm font-semibold text-ink-3">Match Score</div>
                        <div class="text-6xl font-medium tabular-nums {{ $pctColor }}">{{ $percentage }}<span class="text-2xl align-top">%</span></div>
                        <div class="text-sm font-semibold {{ $pctColor }}">{{ $pctLabel }}</div>
                    </div>

                    <div class="md:col-span-2 space-y-3">
                        <div class="w-full h-3 rounded-full bg-raised">
                            <div class="h-full rounded-full {{ $pctRing }}" style="width: {{ $percentage }}%"></div>
                        </div>

                        <div class="grid grid-cols-2 gap-3 pt-1">
                            <div class="border-t border-line pt-2">
                                <div class="text-sm font-semibold text-good">Matched</div>
                                <div class="text-2xl font-semibold text-good">{{ count($matched) }}</div>
                            </div>
                            <div class="border-t border-line pt-2">
                                <div class="text-sm font-semibold text-bad">Missing</div>
                                <div class="text-2xl font-semibold text-bad">{{ count($missing) }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Applied Position & Suitability block --}}
                @if (!empty($atsScore['suitability']))
                    @php
                        $suit = $atsScore['suitability'];
                        $rating = $suit['rating'] ?? 'Kurang';
                        
                        $ratingColors = match($rating) {
                            'Kuat' => [
                                'bg' => 'bg-good-bg',
                                'text' => 'text-good',
                                'border' => 'border-good',
                            ],
                            'Cukup' => [
                                'bg' => 'bg-warn-bg',
                                'text' => 'text-warn',
                                'border' => 'border-warn',
                            ],
                            'Kurang' => [
                                'bg' => 'bg-bad-bg',
                                'text' => 'text-bad',
                                'border' => 'border-bad',
                            ],
                            default => [
                                'bg' => 'bg-raised',
                                'text' => 'text-ink-2',
                                'border' => 'border-line',
                            ],
                        };
                    @endphp
                    <div class="pt-6 border-t border-line space-y-4">
                        <div class="flex items-center justify-between flex-wrap gap-3">
                            <div class="text-sm font-semibold text-ink-2 flex items-center gap-1.5">
                                <span>Posisi yang Dilamar: <strong class="text-ink-2">"{{ $generatedCv->target_position ?? 'Belum ditentukan' }}"</strong></span>
                            </div>
                            <span class="tag {{ $ratingColors['bg'] }} {{ $ratingColors['text'] }} {{ $ratingColors['border'] }}">
                                Tingkat Kecocokan: {{ $rating }}
                            </span>
                        </div>
                        
                        <div class="space-y-1.5">
                            <h3 class="text-sm font-semibold text-ink-3">Analisis Kesesuaian</h3>
                            <p class="text-sm text-ink">{{ $suit['reason'] ?? 'Tidak ada analisis.' }}</p>
                        </div>

                        @if (!empty($suit['suggestions']))
                            <div class="space-y-1.5 pt-2 border-t border-line">
                                <h3 class="text-sm font-semibold text-ink-3">Saran Tambahan untuk Posisi Ini</h3>
                                <ul class="list-disc list-inside text-sm text-ink-2 space-y-1 mt-1">
                                    @foreach ($suit['suggestions'] as $suggestion)
                                        <li>{{ $suggestion }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                @endif

                {{-- Keywords --}}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div class="space-y-3">
                        <h3 class="text-sm font-semibold text-good">Matched Keywords</h3>
                        <div class="flex flex-wrap gap-2">
                            @forelse ($matched as $kw)
                                <span class="hit text-sm">{{ $kw }}</span>
                            @empty
                                <span class="text-sm text-ink-3">Tidak ada keyword yang cocok terdeteksi.</span>
                            @endforelse
                        </div>
                    </div>
                    <div class="space-y-3">
                        <h3 class="text-sm font-semibold text-bad">Missing Keywords</h3>
                        <div class="flex flex-wrap gap-2">
                            @forelse ($missing as $kw)
                                <span class="tag">{{ $kw }}</span>
                            @empty
                                <span class="text-sm text-ink-3">Tidak ada keyword penting yang hilang. </span>
                            @endforelse
                        </div>
                    </div>
                </div>

                {{-- Feedback list --}}
                @if (!empty($feedback))
                    <div class="space-y-3 pt-3 border-t border-line">
                        <h3 class="text-sm font-semibold text-ink-2">Feedback untuk Anda</h3>
                        <ul class="space-y-2">
                            @foreach ($feedback as $f)
                                @php
                                    $typeColor = match($f['type'] ?? '') {
                                        'missing_keyword' => 'text-bad',
                                        'weak_bullet' => 'text-warn',
                                        'format_suggestion' => 'text-ink-2',
                                        default => 'text-ink-2',
                                    };
                                    $typeLabel = match($f['type'] ?? '') {
                                        'missing_keyword' => 'Keyword Kurang',
                                        'weak_bullet' => 'Bullet Lemah',
                                        'format_suggestion' => 'Saran Format',
                                        default => 'Catatan',
                                    };
                                @endphp
                                <li class="flex flex-col sm:flex-row items-start gap-x-3 py-3 border-t border-line">
                                    <span class="shrink-0 w-32 text-sm font-medium {{ $typeColor }}">
                                        {{ $typeLabel }}
                                    </span>
                                    <p class="text-sm text-ink flex-1">{{ $f['message'] ?? '' }}</p>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (!empty($atsScore['meta']['model_used']))
                    <p class="text-sm text-ink-3 text-right">
                        Model: {{ $atsScore['meta']['model_used'] }}
                        @if (!empty($atsScore['meta']['model_fallback']['from']))
                            (fallback dari {{ $atsScore['meta']['model_fallback']['from'] }} karena {{ $atsScore['meta']['model_fallback']['reason'] ?? 'error' }})
                        @endif
                        @if (!empty($atsScore['meta']['generated_at']))
                            pada {{ \Carbon\Carbon::parse($atsScore['meta']['generated_at'])->format('Y-m-d H:i') }}
                        @endif
                    </p>
                @endif
            </div>
        @endif
    @endif
</div>

{{-- AI tailoring runs inside the request (up to ~3 min): show progress and ignore repeat clicks.
     Plain form submit still works without JS; the guard resets on back/forward (pageshow). --}}
<script>
    (function () {
        var forms = document.querySelectorAll('form[data-busy-form]');

        function reset() {
            forms.forEach(function (form) {
                delete form.dataset.busy;
                form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
                    btn.removeAttribute('aria-disabled');
                    btn.classList.remove('opacity-60', 'cursor-wait');
                    if (btn.dataset.idleHtml) btn.innerHTML = btn.dataset.idleHtml;
                });
            });
        }

        forms.forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.busy) {
                    event.preventDefault(); // already submitted: the server is still working
                    return;
                }
                form.dataset.busy = '1';
                form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
                    btn.dataset.idleHtml = btn.innerHTML;
                    btn.setAttribute('aria-disabled', 'true');
                    btn.classList.add('opacity-60', 'cursor-wait');
                    btn.textContent = 'AI sedang memproses… (1–3 menit, jangan klik ulang)';
                });
            });
        });

        window.addEventListener('pageshow', reset);
    })();
</script>
@endsection
