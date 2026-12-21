@extends('layouts.app')

@php
    // Full order with positions $i and $j swapped; the server always receives the complete order.
    $swapped = function ($ids, $i, $j) { $ids = array_values($ids); [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; return $ids; };
    $sectionIds = $document->sections->pluck('id')->all();
    $header = $document->header ?? [];
    $btn = 'px-2 py-1 border border-gray-300 rounded text-xs text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-30';
    $input = 'mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm';
@endphp

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap justify-between items-start gap-4">
        <div>
            <a href="{{ route('composer.index') }}" class="text-sm text-indigo-300 hover:underline">&larr; Semua dokumen</a>
            <h2 class="text-2xl font-bold text-white mt-1">{{ $document->name }}</h2>
            <p class="text-xs text-slate-400 mt-1">
                Sumber: {{ $document->source_filename }}
                @if ($document->parent) · versi dari <a class="text-indigo-600 hover:underline" href="{{ route('composer.edit', $document->parent) }}">{{ $document->parent->name }}</a>@endif
                · {{ $hiddenBlocks }} blok disembunyikan
            </p>
        </div>
        <div class="flex flex-wrap gap-2 items-start">
            <form action="{{ route('composer.duplicate', $document) }}" method="POST" class="flex gap-2">
                @csrf
                <input type="text" name="name" placeholder="{{ $document->name }} - Perusahaan" class="rounded-md border border-gray-300 px-3 py-1.5 text-sm">
                <button type="submit" class="px-3 py-1.5 border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-white hover:bg-gray-50">Duplikat jadi versi baru</button>
            </form>
            <a href="{{ route('composer.pdf', $document) }}" class="px-4 py-1.5 rounded-md text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">Export PDF</a>
        </div>
    </div>

    @if (! empty($document->pdf_stats))
        <div class="text-sm rounded-md border px-4 py-2 {{ empty($document->pdf_stats['warnings']) ? 'border-gray-200 bg-white text-gray-600' : 'border-amber-300 bg-amber-50 text-amber-800' }}">
            Export terakhir: {{ $document->pdf_stats['pages'] }} halaman.
            @foreach ($document->pdf_stats['warnings'] ?? [] as $warning) {{ $warning }} @endforeach
        </div>
    @endif

    {{-- Header & document settings --}}
    <form action="{{ route('composer.update', $document) }}" method="POST" class="bg-white text-gray-800 p-6 rounded-lg border border-gray-200 shadow-sm grid gap-4 sm:grid-cols-2">
        @csrf
        @method('PATCH')
        <label class="block text-sm font-medium text-gray-700">Nama dokumen
            <input type="text" name="name" value="{{ old('name', $document->name) }}" required class="{{ $input }}">
        </label>
        <label class="block text-sm font-medium text-gray-700">Bahasa
            <select name="language" class="{{ $input }}">
                <option value="id" @selected($document->language === 'id')>Indonesia</option>
                <option value="en" @selected($document->language === 'en')>English</option>
            </select>
        </label>
        <label class="block text-sm font-medium text-gray-700">Nama di CV
            <input type="text" name="header_name" value="{{ old('header_name', $header['name'] ?? '') }}" class="{{ $input }}">
        </label>
        <label class="block text-sm font-medium text-gray-700">Headline
            <input type="text" name="headline" list="other-headlines" value="{{ old('headline', $header['headline'] ?? '') }}" class="{{ $input }}">
            <datalist id="other-headlines">@foreach ($otherHeadlines as $h)<option value="{{ $h }}">@endforeach</datalist>
            @if ($otherHeadlines->isNotEmpty())<span class="text-xs font-normal text-gray-400">Kosongkan lalu pilih untuk memakai headline dokumen lain.</span>@endif
        </label>
        <label class="block text-sm font-medium text-gray-700">Kontak (satu per baris)
            <textarea name="contact" rows="4" class="{{ $input }}">{{ old('contact', implode("\n", $header['contact'] ?? [])) }}</textarea>
        </label>
        <div class="space-y-3">
            <label class="flex items-center gap-2 text-sm text-gray-700">
                <input type="hidden" name="show_photo" value="0">
                <input type="checkbox" name="show_photo" value="1" @checked($document->show_photo)>
                Tampilkan foto di PDF
            </label>
            @if ($photoSrc)
                <img src="{{ $photoSrc }}" alt="Foto CV" class="w-16 h-20 object-cover rounded border border-gray-200">
            @else
                <p class="text-xs text-gray-500">Belum ada foto.</p>
            @endif
            <button type="submit" class="px-4 py-2 rounded-md text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">Simpan</button>
        </div>
    </form>

    <form action="{{ route('composer.photo', $document) }}" method="POST" enctype="multipart/form-data" class="flex items-center gap-2 text-sm">
        @csrf
        <label for="photo" class="text-slate-300">Foto (jpg/png, maks 2 MB):</label>
        <input id="photo" type="file" name="photo" accept="image/jpeg,image/png" required>
        <button type="submit" class="px-3 py-1.5 border border-gray-300 rounded-md text-sm font-medium text-gray-700 bg-white hover:bg-gray-50">Unggah</button>
    </form>

    {{-- Sections & blocks --}}
    @foreach ($document->sections as $si => $section)
        @php $blockIds = $section->blocks->pluck('id')->all(); @endphp
        <div class="bg-white text-gray-800 rounded-lg border border-gray-200 shadow-sm {{ $section->is_visible ? '' : 'opacity-60' }}">
            <div class="flex justify-between items-center gap-2 px-4 py-3 border-b border-gray-100">
                <div>
                    <span class="font-semibold text-gray-900">{{ $section->heading }}</span>
                    <span class="ml-2 text-xs text-gray-400">{{ $section->type }} · {{ $section->blocks->count() }} blok</span>
                    @unless ($section->is_visible) <span class="ml-2 text-xs text-amber-700">disembunyikan</span> @endunless
                </div>
                <div class="flex gap-1">
                    @foreach (['naik' => $si - 1, 'turun' => $si + 1] as $label => $target)
                        <form action="{{ route('composer.reorder', $document) }}" method="POST">
                            @csrf
                            @if (isset($sectionIds[$target]))
                                @foreach ($swapped($sectionIds, $si, $target) as $id)<input type="hidden" name="section_order[]" value="{{ $id }}">@endforeach
                            @endif
                            <button type="submit" class="{{ $btn }}" @disabled(! isset($sectionIds[$target])) aria-label="Section {{ $label }}">{{ $label === 'naik' ? '↑' : '↓' }}</button>
                        </form>
                    @endforeach
                    <form action="{{ route('composer.sections.update', $section) }}" method="POST">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="is_visible" value="{{ $section->is_visible ? 0 : 1 }}">
                        <button type="submit" class="{{ $btn }}">{{ $section->is_visible ? 'Sembunyikan' : 'Tampilkan' }}</button>
                    </form>
                </div>
            </div>

            <div class="divide-y divide-gray-100">
                @foreach ($section->blocks as $bi => $block)
                    @php
                        $body = $block->body ?? [];
                        $bodyText = isset($body['bullets']) ? implode("\n", $body['bullets']) : ($body['paragraph'] ?? '');
                    @endphp
                    <div class="px-4 py-3 {{ $block->is_visible ? '' : 'bg-gray-50 opacity-60' }}">
                        <div class="flex justify-between items-start gap-3">
                            <div class="min-w-0 text-sm">
                                @if ($block->title)<span class="font-medium text-gray-900">{{ $block->title }}</span>@endif
                                @if ($block->date)<span class="ml-2 text-xs text-gray-500">{{ $block->date }}</span>@endif
                                <p class="text-gray-500 truncate">{{ Str::limit($bodyText ?: $block->subtitle, 140) }}</p>
                            </div>
                            <div class="flex gap-1 shrink-0">
                                @foreach (['naik' => $bi - 1, 'turun' => $bi + 1] as $label => $target)
                                    <form action="{{ route('composer.reorder', $document) }}" method="POST">
                                        @csrf
                                        <input type="hidden" name="section_id" value="{{ $section->id }}">
                                        @if (isset($blockIds[$target]))
                                            @foreach ($swapped($blockIds, $bi, $target) as $id)<input type="hidden" name="block_order[]" value="{{ $id }}">@endforeach
                                        @endif
                                        <button type="submit" class="{{ $btn }}" @disabled(! isset($blockIds[$target])) aria-label="Blok {{ $label }}">{{ $label === 'naik' ? '↑' : '↓' }}</button>
                                    </form>
                                @endforeach
                                <form action="{{ route('composer.blocks.update', $block) }}" method="POST">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="is_visible" value="{{ $block->is_visible ? 0 : 1 }}">
                                    <button type="submit" class="{{ $btn }}">{{ $block->is_visible ? 'Sembunyikan' : 'Tampilkan' }}</button>
                                </form>
                            </div>
                        </div>

                        <details class="mt-2">
                            <summary class="text-xs text-indigo-600 cursor-pointer">Edit teks</summary>
                            <form action="{{ route('composer.blocks.update', $block) }}" method="POST" class="mt-2 grid gap-3 sm:grid-cols-2">
                                @csrf
                                @method('PATCH')
                                @foreach (['title' => 'Judul', 'date' => 'Tanggal', 'subtitle' => 'Sub', 'stack' => 'Stack'] as $field => $fieldLabel)
                                    <label class="block text-xs font-medium text-gray-600">{{ $fieldLabel }}
                                        <input type="text" name="{{ $field }}" value="{{ $block->$field }}" class="{{ $input }}">
                                    </label>
                                @endforeach
                                <label class="block text-xs font-medium text-gray-600 sm:col-span-2">
                                    {{ isset($body['bullets']) ? 'Bullet (satu per baris)' : 'Isi' }}
                                    <textarea name="body_text" rows="{{ isset($body['bullets']) ? max(3, count($body['bullets']) + 1) : 3 }}" class="{{ $input }}">{{ $bodyText }}</textarea>
                                </label>
                                <div><button type="submit" class="px-3 py-1.5 rounded-md text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">Simpan blok</button></div>
                            </form>
                            <div class="mt-3 flex flex-wrap gap-3 items-center text-xs">
                                @if (count($body['bullets'] ?? []) > 1)
                                    <form action="{{ route('composer.blocks.split', $block) }}" method="POST" class="flex items-center gap-2">
                                        @csrf
                                        <label>Pecah mulai bullet
                                            <select name="at" class="rounded border border-gray-300 px-1 py-0.5">
                                                @foreach (array_slice($body['bullets'], 1, null, true) as $i => $bullet)
                                                    <option value="{{ $i }}">#{{ $i + 1 }}: {{ Str::limit($bullet, 40) }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="flex items-center gap-1"><input type="checkbox" name="promote_title" value="1"> jadikan judul blok baru</label>
                                        <button type="submit" class="{{ $btn }}">Pecah</button>
                                    </form>
                                @endif
                                @if (! $loop->last)
                                    <form action="{{ route('composer.blocks.merge', $block) }}" method="POST">
                                        @csrf
                                        <button type="submit" class="{{ $btn }}">Gabung dengan blok di bawah</button>
                                    </form>
                                @endif
                            </div>
                        </details>
                    </div>
                @endforeach
            </div>

            @php
                $suggestion = session('suggestion');
                $bankSections = $bank->get($section->type, collect());
            @endphp
            <div class="px-4 py-3 border-t border-gray-100 bg-gray-50 rounded-b-lg space-y-3 text-sm text-gray-800">
                @if ($bankSections->isNotEmpty())
                    <form action="{{ route('composer.sections.copy-block', $section) }}" method="POST" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <label for="bank-{{ $section->id }}" class="text-gray-700">Ambil blok dari dokumen lain:</label>
                        <select id="bank-{{ $section->id }}" name="source_block_id" class="rounded-md border border-gray-300 px-2 py-1 text-sm max-w-md">
                            @foreach ($bankSections as $bankSection)
                                <optgroup label="{{ $bankSection->document->name }} · {{ $bankSection->heading }}">
                                    @foreach ($bankSection->blocks as $bankBlock)
                                        <option value="{{ $bankBlock->id }}">{{ Str::limit($bankBlock->title ?: ($bankBlock->body['paragraph'] ?? ($bankBlock->body['bullets'][0] ?? '(kosong)')), 70) }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <button type="submit" class="{{ $btn }}">Salin ke sini</button>
                    </form>
                @endif

                @if ($section->blocks->count() > 1 && in_array($section->type, ['project', 'experience', 'other'], true))
                    <details @if (($suggestion['section_id'] ?? null) === $section->id) open @endif>
                        <summary class="text-indigo-600 cursor-pointer">Saran urutan dari lowongan (JD)</summary>
                        <form action="{{ route('composer.sections.suggest', $section) }}" method="POST" class="mt-2 space-y-2">
                            @csrf
                            <textarea name="job_description" rows="4" placeholder="Tempel deskripsi lowongan di sini" class="{{ $input }}">{{ ($suggestion['section_id'] ?? null) === $section->id ? old('job_description') : '' }}</textarea>
                            <button type="submit" class="{{ $btn }}">Hitung saran</button>
                            <span class="text-xs text-gray-400">Berdasarkan kata yang sama dengan JD, tanpa AI. Hanya saran.</span>
                        </form>
                        @if (($suggestion['section_id'] ?? null) === $section->id)
                            @php $byId = $section->blocks->keyBy('id'); @endphp
                            <ol class="mt-3 list-decimal pl-5 space-y-1">
                                @foreach ($suggestion['rows'] as $row)
                                    @continue(! $byId->has($row['id']))
                                    <li>
                                        <span class="font-medium">{{ $byId[$row['id']]->title ?: Str::limit($byId[$row['id']]->body['paragraph'] ?? '', 60) }}</span>
                                        <span class="text-xs text-gray-500">skor {{ $row['score'] }}@if ($row['matches']) · {{ implode(', ', array_slice($row['matches'], 0, 8)) }}@endif</span>
                                    </li>
                                @endforeach
                            </ol>
                            <form action="{{ route('composer.reorder', $document) }}" method="POST" class="mt-2">
                                @csrf
                                <input type="hidden" name="section_id" value="{{ $section->id }}">
                                @foreach ($suggestion['rows'] as $row)<input type="hidden" name="block_order[]" value="{{ $row['id'] }}">@endforeach
                                <button type="submit" class="px-3 py-1.5 rounded-md text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700">Terapkan urutan ini</button>
                            </form>
                        @endif
                    </details>
                @endif
            </div>
        </div>
    @endforeach
</div>
@endsection
