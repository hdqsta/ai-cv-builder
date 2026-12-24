@extends('layouts.app', ['title' => 'CV Assistant Agent - AI CV Builder'])

@section('content')
<div class="max-w-3xl mx-auto space-y-6">
    <x-band art="agent" title="CV Assistant Agent" tone="bg-plum text-on-action">
        <p>Memakai Gemini Function Calling dan memilih sendiri tool yang dipanggil. Untuk dokumentasi saja, buka <a class="link" href="{{ route('docs-qa.index') }}">Docs RAG</a>.</p>
    </x-band>

    <dl class="text-sm grid gap-3 sm:grid-cols-2">
        <div class="border-t border-line pt-2">
            <dt class="font-mono">query_docs(question)</dt>
            <dd class="text-ink-3">Mencari spesifikasi teknis di RAG Indexing (PRD, ERD, Nodes).</dd>
        </div>
        <div class="border-t border-line pt-2">
            <dt class="font-mono">get_master_profile_summary()</dt>
            <dd class="text-ink-3">Mengambil data dan kelengkapan profil di database.</dd>
        </div>
    </dl>

    <form id="agentForm" action="{{ route('agent-qa.ask') }}" method="POST" class="sheet p-5 sm:p-8 space-y-4">
        @csrf
        <div>
            <label for="question" class="block text-sm font-medium">Pertanyaan untuk Agent:</label>
            <textarea id="question" name="question" rows="3" required class="mt-1 block w-full"
                      placeholder="Contoh: Jelasin skema database Master Profile berdasarkan dokumentasi, terus kasih tau juga apakah data master profile gue sekarang udah lengkap sesuai skema itu.">{{ old('question', $question ?? '') }}</textarea>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2">
                <button type="button" onclick="setPreset('Jelasin skema database Master Profile berdasarkan dokumentasi, terus kasih tau juga apakah data master profile gue sekarang udah lengkap sesuai skema itu.')" class="btn btn-sm">Test Case: Butuh 2 Tools Sekaligus</button>
                <button type="button" onclick="setPreset('Apakah data Master Profile saya sudah lengkap untuk digunakan tailoring CV?')" class="btn btn-sm">Cek Master Profile User</button>
                <button type="button" onclick="setPreset('Bagaimana aturan migrasi database SQLite di project ini?')" class="btn btn-sm">Cek Dokumentasi Docs</button>
            </div>
            <button type="submit" id="submitBtn" class="btn btn-primary">
                <span id="spinner" class="hidden" aria-hidden="true"></span>
                <span id="btnText">Jalankan Agent</span>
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
            <div class="flex items-baseline justify-between mb-3">
                <h2 class="font-semibold">Tool yang dipanggil</h2>
                <span id="iterationsBadge" class="text-sm text-ink-3">@if(isset($iterations)) Iterasi: {{ $iterations }} @endif</span>
            </div>
            <div id="tracesList">
                @if(isset($traces))
                    @foreach($traces as $t)
                        <div class="py-3 border-t border-line font-mono text-sm break-words">
                            <div class="font-medium">Step #{{ $t['iteration'] }}: {{ $t['tool'] }}()</div>
                            <div class="text-ink-3">Args: {{ json_encode($t['args'], JSON_UNESCAPED_UNICODE) }}</div>
                            <div class="text-ink-2">{{ $t['result'] }}</div>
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

    document.getElementById('agentForm').addEventListener('submit', async function(e) {
        e.preventDefault();

        const submitBtn = document.getElementById('submitBtn');
        const spinner = document.getElementById('spinner');
        const btnText = document.getElementById('btnText');
        const resultContainer = document.getElementById('resultContainer');
        const errorContainer = document.getElementById('errorContainer');
        const answerText = document.getElementById('answerText');
        const tracesList = document.getElementById('tracesList');
        const iterationsBadge = document.getElementById('iterationsBadge');
        const errorText = document.getElementById('errorText');

        const question = document.getElementById('question').value.trim();
        if (!question) return;

        // Loading state
        submitBtn.disabled = true;
        spinner.classList.remove('hidden');
        btnText.innerText = 'Agent Berpikir & Memanggil Tools...';
        errorContainer.classList.add('hidden');

        try {
            const response = await fetch("{{ route('agent-qa.ask') }}", {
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

            // Render iterations badge
            iterationsBadge.innerText = `Iterasi: ${data.iterations}`;

            // Render traces
            if (data.traces && data.traces.length > 0) {
                tracesList.innerHTML = data.traces.map(t => `
                    <div class="py-3 border-t border-line font-mono text-sm break-words">
                        <div class="font-medium">Step #${t.iteration}: ${t.tool}()</div>
                        <div class="text-ink-3">Args: ${JSON.stringify(t.args)}</div>
                        <div class="text-ink-2">${t.result}</div>
                    </div>
                `).join('');
            } else {
                tracesList.innerHTML = `<div class="text-ink-3">Agent langsung memberikan jawaban tanpa memanggil tools tambahan.</div>`;
            }

            resultContainer.classList.remove('hidden');
            resultContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });

        } catch (err) {
            errorText.innerText = err.message;
            errorContainer.classList.remove('hidden');
        } finally {
            submitBtn.disabled = false;
            spinner.classList.add('hidden');
            btnText.innerText = 'Jalankan Agent';
        }
    });
</script>
@endsection
