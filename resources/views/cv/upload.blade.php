@extends('layouts.app')

@section('content')
<div class="max-w-2xl mx-auto space-y-6">
    <x-band art="upload" title="Upload CV Lama" tone="bg-clay text-on-action">
        <p>Unggah file CV Anda (<span class="font-semibold">.pdf</span> atau <span class="font-semibold">.docx</span>, maks. 5MB). AI Gemini akan membaca dan memilah seluruh riwayat karir Anda secara otomatis ke Master Profile.</p>
    </x-band>
    <div class="sheet p-8 sm:p-10 space-y-6">
        <form id="upload-form" action="{{ route('cv.upload') }}" method="POST" enctype="multipart/form-data" class="space-y-6">
            @csrf

            <!-- File upload area -->
            <div class="relative cursor-pointer border border-dashed border-control hover:bg-raised focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-ink rounded-md p-8 text-center">
                <input id="cv_file" name="cv_file" type="file" aria-label="File CV" class="absolute inset-0 w-full h-full opacity-0 z-10 cursor-pointer" required accept=".pdf,.docx">
                
                <div class="space-y-4 pointer-events-none">

                    <div>
                        <p class="text-base font-semibold text-ink">
                            Tarik & lepas file CV di sini, atau <span class="text-ink-2 underline underline-offset-4">Pilih File</span>
                        </p>
                        <p class="text-sm text-ink-3 mt-1">Mendukung format PDF atau DOCX hingga 5MB</p>
                    </div>

                    <div id="file-name" class="tag hidden">
                        <span id="file-name-text"></span>
                    </div>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center justify-end gap-3 pt-2">
                <a href="{{ route('home') }}" class="btn">
                    Batal
                </a>
                <button type="submit" id="submit-btn" class="btn btn-primary">
                    <span>Unggah & Parse AI</span>
                </button>
            </div>
        </form>

        <!-- Loading screen -->
        <div id="loading-screen" role="status" class="hidden py-8 text-center space-y-6">
            <div class="space-y-2">
                <h2 class="text-lg font-semibold text-ink">AI Gemini Sedang Membaca CV...</h2>
                <p class="text-sm text-ink-3 max-w-sm mx-auto">
                    Sedang mengurai teks dokumen, mengekstrak riwayat pengalaman, pendidikan, dan skill ke bentuk terstruktur.
                </p>
            </div>
        </div>
    </div>
</div>

<script>
    document.getElementById('cv_file').addEventListener('change', function(e) {
        const fileName = e.target.files[0]?.name;
        const fileNameContainer = document.getElementById('file-name');
        const fileNameText = document.getElementById('file-name-text');
        
        if (fileName) {
            fileNameText.textContent = fileName;
            fileNameContainer.classList.remove('hidden');
        } else {
            fileNameContainer.classList.add('hidden');
        }
    });

    document.getElementById('upload-form').addEventListener('submit', function() {
        document.getElementById('submit-btn').disabled = true;
        document.getElementById('upload-form').classList.add('hidden');
        document.getElementById('loading-screen').classList.remove('hidden');
    });
</script>
@endsection

