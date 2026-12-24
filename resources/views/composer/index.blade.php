@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <x-band art="composer" title="CV Composer">
        <p>Import CV jadi (HTML dari template, atau PDF), lalu susun ulang per lamaran. Teks tidak diubah AI.</p>
    </x-band>

    <form action="{{ route('composer.import') }}" method="POST" enctype="multipart/form-data"
          class="sheet p-6 grid gap-4 sm:grid-cols-3 sm:items-end">
        @csrf
        <div>
            <label for="cv_file" class="block text-sm font-medium text-ink-2">File CV (.html dari template, atau .pdf)</label>
            <input id="cv_file" type="file" name="cv_file" accept=".html,.htm,.pdf" required class="mt-1 block w-full">
        </div>
        <div>
            <label for="name" class="block text-sm font-medium text-ink-2">Nama dokumen (opsional)</label>
            <input id="name" type="text" name="name" placeholder="mis. Dev" class="mt-1 block w-full">
        </div>
        <button type="submit" class="btn btn-primary">
            Import
        </button>
    </form>

    @if ($documents->isEmpty())
        <div class="sheet p-6 text-center text-ink-3">Belum ada dokumen.</div>
    @else
        <div class="sheet divide-y divide-line">
            @foreach ($documents as $doc)
                <div class="p-4 sm:px-6 flex flex-wrap justify-between items-center gap-4">
                    <div>
                        <a href="{{ route('composer.edit', $doc) }}" class="font-semibold text-ink hover:underline">{{ $doc->name }}</a>
                        <div class="text-sm text-ink-3 mt-0.5">
                            {{ $doc->sections_count }} section dari {{ $doc->source_filename }}, diubah {{ $doc->updated_at->diffForHumans() }}
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ route('composer.edit', $doc) }}" class="btn btn-sm">Edit</a>
                        <a href="{{ route('composer.pdf', $doc) }}" class="btn btn-sm">PDF</a>
                        <form action="{{ route('composer.destroy', $doc) }}" method="POST" data-confirm="Hapus dokumen &quot;{{ $doc->name }}&quot;?">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger btn-sm">Hapus</button>
                        </form>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
