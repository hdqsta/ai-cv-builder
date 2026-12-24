@extends('layouts.app', ['title' => 'Tanya Dokumentasi - AI CV Builder'])

@section('content')
<div class="max-w-3xl mx-auto space-y-6">
    <x-band art="docs" title="Tanya Vault Dokumentasi Project" tone="bg-denim text-on-action">
        <p>
            Menjawab pertanyaan dari file markdown di folder <code>docs/</code> (PRD, ERD, Task Breakdown, dll) memakai Gemini API dan cosine similarity.
        </p>
        @if ($isIndexed)
            <p class="mt-2 text-sm">Terakhir di-index {{ $indexedAt }}, total {{ $totalChunks }} section chunks.</p>
        @else
            <p class="notice notice-warn mt-4">Index belum dibuat. Jalankan di terminal: <code>php artisan docs:index</code></p>
        @endif
    </x-band>

    <form id="qaForm" action="{{ route('docs-qa.ask') }}" method="POST" class="sheet p-5 sm:p-8 space-y-4">
        @csrf
        <div>
            <label for="question" class="block text-sm font-medium">Pertanyaan Anda seputar project:</label>
            <textarea id="question" name="question" rows="3" required class="mt-1 block w-full"
                      placeholder="Contoh: Bagaimana flow ATS scoring bekerja? Atau database apa yang digunakan?">{{ old('question', $question ?? '') }}</textarea>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2">
                <button type="button" onclick="setPreset('Bagaimana flow tailoring CV bekerja?')" class="btn btn-sm">Tailoring Flow</button>
                <button type="button" onclick="setPreset('Apa saja kriteria ATS scoring?')" class="btn btn-sm">ATS Scoring</button>
                <button type="button" onclick="setPreset('Model AI apa saja yang didukung?')" class="btn btn-sm">AI Models</button>
            </div>
            <button type="submit" id="submitBtn" class="btn btn-primary">
                <span id="spinner" class="hidden" aria-hidden="true"></span>
                <span id="btnText">Kirim Pertanyaan</span>
            </button>
        </div>
    </form>

    <div id="resultContainer" class="{{ isset($answer) ? '' : 'hidden' }} space-y-6">
        <section class="sheet p-5 sm:p-8">
            <h2 class="text-lg font-semibold mb-3">Jawaban</h2>
            <div id="answerText" class="answer">
                @if(isset($answer))
                    {!! Str::markdown($answer) !!}
                @endif
            </div>
        </section>

        <section>
            <h2 class="font-semibold mb-3">Sumber dokumentasi terkait</h2>
            <div id="sourcesList">
                @if(isset($sources))
                    @foreach($sources as $src)
                        <div class="py-3 border-t border-line text-sm flex justify-between items-start gap-3">
                            <div class="min-w-0">
                                <div class="font-medium break-all">{{ $src['file'] }}</div>
                                <div class="text-ink-3">{{ $src['heading'] }}</div>
                            </div>
                            <span class="tabular-nums text-ink-2">{{ round($src['score'] * 100, 1) }}%</span>
                        </div>
                    @endforeach
                @endif
            </div>
        </section>
    </div>

    <div id="errorContainer" class="hidden notice notice-bad" role="alert">
        <div id="errorText"></div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script>
    function setPreset(text) {
        document.getElementById('question').value = text;
    }

    document.getElementById('qaForm').addEventListener('submit', async function(e) {
        e.preventDefault();

        const submitBtn = document.getElementById('submitBtn');
        const spinner = document.getElementById('spinner');
        const btnText = document.getElementById('btnText');
        const resultContainer = document.getElementById('resultContainer');
        const errorContainer = document.getElementById('errorContainer');
        const answerText = document.getElementById('answerText');
        const sourcesList = document.getElementById('sourcesList');
        const errorText = document.getElementById('errorText');

        const question = document.getElementById('question').value.trim();
        if (!question) return;

        // Loading state
        submitBtn.disabled = true;
        spinner.classList.remove('hidden');
        btnText.innerText = 'Mencari Di Dokumentasi...';
        errorContainer.classList.add('hidden');

        try {
            const response = await fetch("{{ route('docs-qa.ask') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                },
                body: JSON.stringify({ question })
            });

            const data = await response.json();

            if (!response.ok) {
                throw new Error(data.error || 'Terjadi kesalahan pada server');
            }

            // Render answer with Marked.js
            answerText.innerHTML = marked.parse(data.answer);

            // Render sources
            sourcesList.innerHTML = data.sources.map(src => `
                <div class="py-3 border-t border-line text-sm flex justify-between items-start gap-3">
                    <div class="min-w-0">
                        <div class="font-medium break-all">${src.file}</div>
                        <div class="text-ink-3">${src.heading}</div>
                    </div>
                    <span class="tabular-nums text-ink-2">${(src.score * 100).toFixed(1)}%</span>
                </div>
            `).join('');

            resultContainer.classList.remove('hidden');
            resultContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });

        } catch (err) {
            errorText.innerText = err.message;
            errorContainer.classList.remove('hidden');
        } finally {
            submitBtn.disabled = false;
            spinner.classList.add('hidden');
            btnText.innerText = 'Kirim Pertanyaan';
        }
    });
</script>
@endsection
