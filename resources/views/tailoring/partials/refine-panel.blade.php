{{--
    Prompt Tambahan (Refinement) Panel
    -------------------------------------------------------------
    Lets the user add an extra instruction (e.g. "tambahkan keinginan
    untuk mempelajari hal baru") and re-run the AI tailoring, which
    rewrites the wording while staying inside the no-fabrication rules.

    Expects: $generatedCv (App\Models\GeneratedCv)
--}}
@php
    $supportsRefine = !$generatedCv->is_instant_check && empty($generatedCv->raw_cv_text);
    $isBusy = in_array($generatedCv->status->value, ['tailoring', 'scoring'], true);
    $hasSavedFinal = !empty($generatedCv->tailored_cv_final['tailored_cv']);
    $hasTailoredResult = !empty($generatedCv->tailored_cv_raw['tailored_cv']) || $hasSavedFinal;
    $lastInstructions = trim((string) ($generatedCv->custom_instructions ?? ''));

    $presets = [
        'Tambahkan hasrat kuat untuk mempelajari hal baru dan teknologi baru',
        'Tekankan kemampuan adaptasi & cepat menguasai sistem baru',
        'Perkuat kata kunci ATS utama dari JD pada ringkasan',
        'Ringkas menjadi maksimal 2 bullet per pengalaman kerja',
        'Soroti kontribusi teknis proyek secara lebih terukur',
        'Fokus dokumentasi teknis (API, UML, PRD)',
        'Fokus web development (Laravel, REST API, Git)',
        'Hanya fakta dari profil, tanpa frasa generik atau klaim baru',
    ];
@endphp

@if ($supportsRefine && !$isBusy)
    <div class="sheet p-6 sm:p-8 space-y-4">
        <div class="flex items-start gap-3">
            <div class="space-y-1 flex-1">
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="text-sm font-semibold text-ink">Prompt Tambahan untuk AI</h2>
                    <span class="tag">
                        Opsional
                    </span>
                </div>
                <p class="text-sm text-ink-3">
                    @if ($hasTailoredResult)
                        Ada yang ingin Anda tekankan atau ubah dari hasil di bawah? Tulis instruksinya, lalu AI akan <strong class="text-ink-2">men-tailor ulang kata-katanya</strong> tanpa mengarang data baru.
                    @else
                        Sebelum tailoring dijalankan, Anda bisa menambahkan instruksi khusus agar AI langsung menyusun wording sesuai keinginan Anda.
                    @endif
                    Contoh: <span class="text-ink-2">"tambahkan keinginan kuat untuk mempelajari hal baru"</span>.
                </p>
            </div>
        </div>

        @if ($lastInstructions !== '')
            <div class="flex items-start gap-2 text-sm">
                <span class="shrink-0 font-semibold text-ink-2">Prompt diterapkan:</span>
                <span class="text-ink-2">&ldquo;{{ $lastInstructions }}&rdquo;</span>
            </div>
        @endif

        <form
            action="{{ route('tailoring.refine', $generatedCv) }}"
            method="POST"
            class="space-y-3"
            data-refine-form
            data-has-final="{{ $hasSavedFinal ? '1' : '0' }}"
        >
            @csrf

            <div class="space-y-2">
                <label for="custom_instructions" class="block text-sm font-semibold text-ink-2">
                    Instruksi / Prompt Tambahan <span class="text-ink-3 font-normal">(maks. 2000 karakter)</span>
                </label>
                <textarea
                    id="custom_instructions"
                    name="custom_instructions"
                    rows="3"
                    maxlength="2000"
                    placeholder="Contoh: tambahkan keinginan kuat untuk mempelajari hal baru dan teknologi baru, tekankan semangat belajar cepat..."
                    class="w-full @error('custom_instructions') border-bad @enderror"
                >{{ old('custom_instructions', $lastInstructions) }}</textarea>
                @error('custom_instructions')
                    <p class="text-sm text-bad font-semibold">{{ $message }}</p>
                @enderror
            </div>

            {{-- Quick presets --}}
            <div class="space-y-1.5">
                <div class="text-sm font-semibold text-ink-3">Contoh cepat (klik untuk mengisi)</div>
                <div class="flex flex-wrap gap-2">
                    @foreach ($presets as $preset)
                        <button
                            type="button"
                            data-refine-preset="{{ $preset }}"
                            class="btn btn-sm font-normal text-left"
                        >{{ $preset }}</button>
                    @endforeach
                </div>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pt-1">
                <div class="space-y-1">
                    <p class="text-sm text-ink-3">
                        @if ($hasSavedFinal)
                            Versi final yang sudah tersimpan akan diganti oleh hasil tailoring ulang.
                        @else
                            AI akan menyusun ulang ringkasan &amp; bullet sesuai instruksi, tetap tanpa fabrikasi data.
                        @endif
                    </p>
                    @if ($lastInstructions !== '')
                        <button
                            type="submit"
                            name="clear"
                            value="1"
                            data-refine-clear
                            formnovalidate
                            data-confirm="AI akan men-tailor ulang TANPA prompt tambahan dan hasil sebelumnya akan diganti. Lanjutkan?"
                            class="link text-sm text-bad"
                        >
                            Hapus prompt tambahan &amp; tailor ulang
                        </button>
                    @endif
                </div>
                <button
                    type="submit"
                    class="btn shrink-0">
                    <span>{{ $hasTailoredResult ? 'Tailor Ulang dengan Prompt Ini' : 'Tailor dengan Prompt Ini' }}</span>
                </button>
            </div>
        </form>
    </div>

    <script>
        (function () {
            document.querySelectorAll('[data-refine-form]').forEach(function (form) {
                var textarea = form.querySelector('textarea[name="custom_instructions"]');
                if (!textarea) return;

                form.querySelectorAll('[data-refine-preset]').forEach(function (chip) {
                    chip.addEventListener('click', function () {
                        var preset = chip.getAttribute('data-refine-preset') || '';
                        var current = textarea.value.trim();
                        textarea.value = current === '' ? preset : current + '\n- ' + preset;
                        textarea.classList.remove('border-bad');
                        textarea.focus();
                    });
                });

                var confirmedOnce = false;

                form.addEventListener('submit', function (event) {
                    // The "remove extra prompt" button skips the instruction check.
                    var isClear = event.submitter && event.submitter.hasAttribute('data-refine-clear');

                    if (!isClear && textarea.value.trim().length < 5) {
                        event.preventDefault();
                        textarea.classList.add('border-bad');
                        textarea.focus();
                        return;
                    }

                    if (!isClear
                        && !confirmedOnce
                        && form.getAttribute('data-has-final') === '1') {
                        // In-page modal (async): hold the submit, then re-submit once confirmed.
                        event.preventDefault();
                        var submitter = event.submitter;
                        window.appConfirm('AI akan men-tailor ulang CV ini dan versi final yang sudah tersimpan akan diganti. Lanjutkan?')
                            .then(function (ok) {
                                if (!ok) { return; }
                                confirmedOnce = true;
                                if (typeof form.requestSubmit === 'function') {
                                    form.requestSubmit(submitter || undefined);
                                } else {
                                    form.submit();
                                }
                            });
                        return;
                    }

                    confirmedOnce = false;
                });
            });
        })();
    </script>
@endif
