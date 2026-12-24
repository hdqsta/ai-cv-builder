@extends('layouts.app')

@section('content')
<div class="max-w-3xl mx-auto space-y-6">
    <!-- Header Section -->
    <div class="mat overflow-hidden grid md:grid-cols-[3fr_2fr] items-center">
        <div class="px-5 pt-6 sm:px-8 md:py-6 space-y-2">
            <h1 class="text-2xl sm:text-3xl font-medium">Input Job Description</h1>
            <p>
                Tempelkan (paste) teks Job Description (JD) dari lowongan pekerjaan yang ingin Anda lamar. Engine AI akan menganalisis kata kunci, syarat kualifikasi, dan konteks posisi tersebut untuk menyesuaikan (tailor) Master Profile Anda.
            </p>
        </div>
        @include('partials.art', ['name' => 'desk', 'owner' => null, 'class' => 'w-full h-auto'])
    </div>

    <!-- Form Section -->
    <div class="sheet p-5 sm:p-8">
        <form action="{{ route('tailoring.store') }}" method="POST" class="space-y-6">
            @csrf

            <!-- Applied Position -->
            <div class="space-y-2">
                <label for="target_position" class="block text-sm font-medium text-ink">
                    Posisi yang Dilamar <span class="text-ink-2">*</span>
                </label>
                <input
                    type="text"
                    id="target_position"
                    name="target_position"
                    value="{{ old('target_position') }}"
                    placeholder="Contoh: Backend Engineer, Senior Project Manager, Marketing Support..."
                    class="w-full"
                    required>
            </div>

            <!-- Output Language Selection -->
            <div class="space-y-2">
                <label class="block text-sm font-medium text-ink">
                    Bahasa Output CV & Analisis <span class="text-ink-2">*</span>
                </label>
                <div class="flex flex-wrap items-center gap-x-6 gap-y-3 pt-1">
                    <label class="inline-flex items-center gap-2 cursor-pointer text-sm text-ink-2 hover:underline">
                        <input type="radio" name="output_language" value="auto" checked>
                        <span>Otomatis (Deteksi dari JD)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer text-sm text-ink-2 hover:underline">
                        <input type="radio" name="output_language" value="id">
                        <span>Bahasa Indonesia</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer text-sm text-ink-2 hover:underline">
                        <input type="radio" name="output_language" value="en">
                        <span>English</span>
                    </label>
                </div>
            </div>

            <!-- CV Track Selection -->
            <div class="space-y-2">
                <label for="track" class="block text-sm font-medium text-ink">
                    Jalur CV <span class="text-ink-2">*</span>
                </label>
                <select name="track" id="track" required
                        class="block w-full">
                    @foreach (\App\Models\GeneratedCv::TRACKS as $value => $label)
                        <option value="{{ $value }}" @selected(old('track', 'dev') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('track')
                    <p class="text-sm text-bad font-semibold mt-1">{{ $message }}</p>
                @enderror
            </div>

            <!-- Model AI Selection -->
            <div class="space-y-3">
                <label class="block text-sm font-medium text-ink">
                    Model AI yang Digunakan <span class="text-ink-2">*</span>
                </label>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    @foreach (\App\Models\GeneratedCv::AI_MODELS as $key => $info)
                        <label class="flex flex-col p-4 border border-control rounded-md cursor-pointer hover:bg-raised has-[:checked]:border-ink has-[:checked]:bg-field">
                            <div class="flex items-center justify-between mb-1.5">
                                <span class="text-sm font-medium text-ink">{{ $info['label'] }}</span>
                                <input type="radio" name="ai_model" value="{{ $key }}"
                                       {{ old('ai_model', 'gemini-3.1-flash-lite') === $key ? 'checked' : '' }}>
                            </div>
                            <p class="text-sm text-ink-3">{{ $info['description'] }}</p>
                        </label>
                    @endforeach
                </div>
                @error('ai_model')
                    <p class="text-sm text-bad font-semibold mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div class="space-y-2">
                <div class="flex items-center justify-between">
                    <label for="job_description" class="block text-sm font-medium text-ink">
                        Teks Job Description <span class="text-ink-2">*</span>
                    </label>
                    <span id="char-counter" class="text-sm font-semibold text-ink-3">
                        0 Karakter (Min. 100)
                    </span>
                </div>

                <textarea
                    id="job_description"
                    name="job_description"
                    rows="12"
                    placeholder="Tempelkan deskripsi pekerjaan, kualifikasi, tanggung jawab, dan skill yang dibutuhkan di sini..."
                    class="w-full"
                    required
                >{{ old('job_description') }}</textarea>

                <p class="text-sm text-ink-3 flex items-center gap-1.5">
                    Masukkan minimal 100 karakter agar AI Gemini memiliki cukup konteks untuk tailoring.
                </p>
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center justify-end gap-3 pt-4 border-t border-line flex-wrap">
                <a href="{{ route('home') }}" class="btn">
                    Batal
                </a>

                {{-- Action 2: Tailoring --}}
                <button type="submit" name="action" value="tailor" class="btn btn-primary">
                    <span>Mulai AI Tailoring & Reframing</span>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const textarea = document.getElementById('job_description');
        const counter = document.getElementById('char-counter');

        function updateCounter() {
            const len = textarea.value.length;
            counter.textContent = `${len} Karakter ${len < 100 ? '(Min. 100)' : ''}`;
            if (len >= 100) {
                counter.classList.remove('text-ink-3');
                counter.classList.add('text-good');
            } else {
                counter.classList.remove('text-good');
                counter.classList.add('text-ink-3');
            }
        }

        textarea.addEventListener('input', updateCounter);
        updateCounter();
    });
</script>
@endsection
