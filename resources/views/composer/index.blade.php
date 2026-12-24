@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div>
        <h2 class="text-2xl font-bold text-white">CV Composer</h2>
        <p class="text-sm text-slate-400 mt-1">Import CV jadi (HTML dari template, atau PDF), lalu susun ulang per lamaran. Teks tidak diubah AI.</p>
    </div>

    <form action="{{ route('composer.import') }}" method="POST" enctype="multipart/form-data"
          class="bg-white text-gray-800 p-6 rounded-lg border border-gray-200 shadow-sm grid gap-4 sm:grid-cols-3 sm:items-end">
        @csrf
        <div>
            <label for="cv_file" class="block text-sm font-medium text-gray-700">File CV (.html dari template, atau .pdf)</label>
            <input id="cv_file" type="file" name="cv_file" accept=".html,.htm,.pdf" required class="mt-1 block w-full text-sm">
        </div>
        <div>
            <label for="name" class="block text-sm font-medium text-gray-700">Nama dokumen (opsional)</label>
            <input id="name" type="text" name="name" placeholder="mis. Dev" class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm">
        </div>
        <button type="submit" class="inline-flex justify-center px-4 py-2 text-sm font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700">
            Import
        </button>
    </form>

    @if ($documents->isEmpty())
        <div class="bg-white text-gray-800 p-6 rounded-lg border border-gray-200 text-center text-gray-500">Belum ada dokumen.</div>
    @else
        <div class="bg-white text-gray-800 rounded-lg border border-gray-200 shadow-sm divide-y divide-gray-100">
            @foreach ($documents as $doc)
                <div class="p-4 flex justify-between items-center gap-4">
                    <div>
                        <a href="{{ route('composer.edit', $doc) }}" class="font-semibold text-gray-900 hover:text-indigo-600">{{ $doc->name }}</a>
                        <div class="text-xs text-gray-500 mt-0.5">
                            {{ $doc->sections_count }} section · {{ $doc->source_filename }} · diubah {{ $doc->updated_at->diffForHumans() }}
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ route('composer.edit', $doc) }}" class="px-3 py-1.5 border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-white hover:bg-gray-50">Edit</a>
                        <a href="{{ route('composer.pdf', $doc) }}" class="px-3 py-1.5 border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-white hover:bg-gray-50">PDF</a>
                        <form action="{{ route('composer.destroy', $doc) }}" method="POST" data-confirm="Hapus dokumen &quot;{{ $doc->name }}&quot;?">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="px-3 py-1.5 rounded-md text-sm font-medium text-white bg-red-600 hover:bg-red-700">Hapus</button>
                        </form>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
