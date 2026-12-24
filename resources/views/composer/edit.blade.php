@extends('layouts.app')

@php
    // Full order with positions $i and $j swapped; the server always receives the complete order.
    $swapped = function ($ids, $i, $j) { $ids = array_values($ids); [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; return $ids; };
    $sectionIds = $document->sections->pluck('id')->all();
    $header = $document->header ?? [];
    $input = 'mt-1 block w-full';
    $arrows = ['naik' => 'm6 11 6-6 6 6M12 5v14', 'turun' => 'm6 13 6 6 6-6M12 19V5'];
@endphp

@section('content')
<div class="flex flex-wrap justify-between items-end gap-x-6 gap-y-5 mb-7">
    <div class="min-w-0">
        <a href="{{ route('composer.index') }}" class="link text-sm text-ink-3">Semua dokumen</a>
        <h1 class="text-2xl sm:text-3xl font-medium mt-1">{{ $document->name }}</h1>
        <p class="text-sm text-ink-3 mt-1">
            Sumber: {{ $document->source_filename }}@if ($document->parent), versi dari <a class="link" href="{{ route('composer.edit', $document->parent) }}">{{ $document->parent->name }}</a>@endif.
            {{ $hiddenBlocks }} blok disembunyikan.
        </p>
    </div>
    <div class="flex flex-wrap gap-2 w-full sm:w-auto">
        <form action="{{ route('composer.duplicate', $document) }}" method="POST" class="flex gap-2 w-full sm:w-auto">
            @csrf
            <input type="text" name="name" aria-label="Nama versi baru" placeholder="{{ $document->name }} - Perusahaan" class="flex-1 sm:w-56">
            <button type="submit" class="btn shrink-0">Duplikat jadi versi baru</button>
        </form>
        <a href="{{ route('composer.pdf', $document) }}" class="btn btn-primary w-full sm:w-auto">Export PDF</a>
    </div>
</div>

<div class="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,1fr)_19rem] items-start">
    <div class="sheet px-4 pb-6 sm:px-10 sm:pb-10">
    {{-- Sections & blocks --}}
    @foreach ($document->sections as $si => $section)
        @php $blockIds = $section->blocks->pluck('id')->all(); @endphp
        <section class="pt-8">
            <div class="flex flex-wrap justify-between items-center gap-x-3 border-b border-ink pb-1.5">
                <div class="min-w-0">
                    <h2 class="inline text-lg font-semibold {{ $section->is_visible ? '' : 'text-ink-3 line-through' }}">{{ $section->heading }}</h2>
                    <span class="ml-2 text-sm text-ink-3">{{ $section->blocks->count() }} blok{{ $section->is_visible ? '' : ', disembunyikan' }}</span>
                </div>
                <div class="flex -ml-2 sm:ml-0">
                    @foreach (['naik' => $si - 1, 'turun' => $si + 1] as $label => $target)
                        <form action="{{ route('composer.reorder', $document) }}" method="POST">
                            @csrf
                            @if (isset($sectionIds[$target]))
                                @foreach ($swapped($sectionIds, $si, $target) as $id)<input type="hidden" name="section_order[]" value="{{ $id }}">@endforeach
                            @endif
                            <button type="submit" class="btn-quiet" @disabled(! isset($sectionIds[$target])) aria-label="Section {{ $label }}"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $arrows[$label] }}"/></svg></button>
                        </form>
                    @endforeach
                    <form action="{{ route('composer.sections.update', $section) }}" method="POST">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="is_visible" value="{{ $section->is_visible ? 0 : 1 }}">
                        <button type="submit" class="btn-quiet w-28">{{ $section->is_visible ? 'Sembunyikan' : 'Tampilkan' }}</button>
                    </form>
                </div>
            </div>

            <div class="divide-y divide-line">
                @foreach ($section->blocks as $bi => $block)
                    @php
                        $body = $block->body ?? [];
                        $bodyText = isset($body['bullets']) ? implode("\n", $body['bullets']) : ($body['paragraph'] ?? '');
                    @endphp
                    <div class="py-3.5">
                        <div class="flex flex-col sm:flex-row justify-between items-start gap-x-4">
                            <div class="min-w-0 pt-1.5">
                                @if ($block->title)<h3 class="inline font-medium {{ $block->is_visible ? '' : 'text-ink-3 line-through' }}">{{ $block->title }}</h3>@endif
                                @if ($block->date)<span class="ml-2 text-sm text-ink-3">{{ $block->date }}</span>@endif
                                @unless ($block->is_visible)<span class="ml-2 text-sm text-ink-3">(disembunyikan)</span>@endunless
                                <p class="text-sm text-ink-2 line-clamp-2">{{ Str::limit($bodyText ?: $block->subtitle, 140) }}</p>
                            </div>
                            <div class="flex shrink-0 -ml-2 sm:ml-0">
                                @foreach (['naik' => $bi - 1, 'turun' => $bi + 1] as $label => $target)
                                    <form action="{{ route('composer.reorder', $document) }}" method="POST">
                                        @csrf
                                        <input type="hidden" name="section_id" value="{{ $section->id }}">
                                        @if (isset($blockIds[$target]))
                                            @foreach ($swapped($blockIds, $bi, $target) as $id)<input type="hidden" name="block_order[]" value="{{ $id }}">@endforeach
                                        @endif
                                        <button type="submit" class="btn-quiet" @disabled(! isset($blockIds[$target])) aria-label="Blok {{ $label }}"><svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $arrows[$label] }}"/></svg></button>
                                    </form>
                                @endforeach
                                <form action="{{ route('composer.blocks.update', $block) }}" method="POST">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="is_visible" value="{{ $block->is_visible ? 0 : 1 }}">
                                    <button type="submit" class="btn-quiet w-28">{{ $block->is_visible ? 'Sembunyikan' : 'Tampilkan' }}</button>
                                </form>
                            </div>
                        </div>

                        <details class="group/d mt-1">
                            <summary class="inline-flex items-center gap-1 py-1 text-sm text-ink-2 hover:text-ink hover:underline underline-offset-3">Edit teks <svg class="icon group-open/d:rotate-180" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg></summary>
                            <form action="{{ route('composer.blocks.update', $block) }}" method="POST" class="mt-2 grid gap-3 sm:grid-cols-2">
                                @csrf
                                @method('PATCH')
                                @foreach (['title' => 'Judul', 'date' => 'Tanggal', 'subtitle' => 'Sub', 'stack' => 'Stack'] as $field => $fieldLabel)
                                    <label class="block text-sm font-medium text-ink-2">{{ $fieldLabel }}
                                        <input type="text" name="{{ $field }}" value="{{ $block->$field }}" class="{{ $input }}">
                                    </label>
                                @endforeach
                                <label class="block text-sm font-medium text-ink-2 sm:col-span-2">
                                    {{ isset($body['bullets']) ? 'Bullet (satu per baris)' : 'Isi' }}
                                    <textarea name="body_text" rows="{{ isset($body['bullets']) ? max(3, count($body['bullets']) + 1) : 3 }}" class="{{ $input }}">{{ $bodyText }}</textarea>
                                </label>
                                <div><button type="submit" class="btn btn-primary btn-sm">Simpan blok</button></div>
                            </form>
                            <div class="mt-4 pt-4 border-t border-dashed border-line flex flex-wrap gap-3 items-center text-sm text-ink-2">
                                @if (count($body['bullets'] ?? []) > 1)
                                    <form action="{{ route('composer.blocks.split', $block) }}" method="POST" class="flex flex-wrap items-center gap-x-3 gap-y-2 min-w-0 max-w-full">
                                        @csrf
                                        <label class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">Pecah mulai bullet
                                            <select name="at" class="min-w-0 w-full sm:w-auto max-w-full">
                                                @foreach (array_slice($body['bullets'], 1, null, true) as $i => $bullet)
                                                    <option value="{{ $i }}">#{{ $i + 1 }}: {{ Str::limit($bullet, 40) }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="flex items-center gap-2"><input type="checkbox" name="promote_title" value="1"> jadikan judul blok baru</label>
                                        <button type="submit" class="btn btn-sm">Pecah</button>
                                    </form>
                                @endif
                                @if (! $loop->last)
                                    <form action="{{ route('composer.blocks.merge', $block) }}" method="POST">
                                        @csrf
                                        <button type="submit" class="btn btn-sm">Gabung dengan blok di bawah</button>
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
            <div class="pt-2 text-sm">
                @if ($bankSections->isNotEmpty())
                    <details class="group/d">
                    <summary class="inline-flex items-center gap-1 py-1 text-sm text-ink-2 hover:text-ink hover:underline underline-offset-3">Ambil blok dari dokumen lain <svg class="icon group-open/d:rotate-180" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg></summary>
                    <form action="{{ route('composer.sections.copy-block', $section) }}" method="POST" class="flex flex-wrap items-center gap-2 pt-1 pb-3">
                        @csrf
                        <label for="bank-{{ $section->id }}" class="sr-only">Blok sumber</label>
                        <select id="bank-{{ $section->id }}" name="source_block_id" class="w-full sm:w-auto sm:max-w-md">
                            @foreach ($bankSections as $bankSection)
                                <optgroup label="{{ $bankSection->document->name }} · {{ $bankSection->heading }}">
                                    @foreach ($bankSection->blocks as $bankBlock)
                                        <option value="{{ $bankBlock->id }}">{{ Str::limit($bankBlock->title ?: ($bankBlock->body['paragraph'] ?? ($bankBlock->body['bullets'][0] ?? '(kosong)')), 70) }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm">Salin ke sini</button>
                    </form>
                    </details>
                @endif

                @if ($section->blocks->count() > 1 && in_array($section->type, ['project', 'experience', 'other'], true))
                    <details class="group/d" @if (($suggestion['section_id'] ?? null) === $section->id) open @endif>
                        <summary class="inline-flex items-center gap-1 py-1 text-sm text-ink-2 hover:text-ink hover:underline underline-offset-3">Saran urutan dari lowongan (JD) <svg class="icon group-open/d:rotate-180" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg></summary>
                        <form action="{{ route('composer.sections.suggest', $section) }}" method="POST" class="mt-1 space-y-2">
                            @csrf
                            <textarea name="job_description" rows="4" aria-label="Deskripsi lowongan" placeholder="Tempel deskripsi lowongan di sini" class="{{ $input }}">{{ ($suggestion['section_id'] ?? null) === $section->id ? old('job_description') : '' }}</textarea>
                            <button type="submit" class="btn btn-sm">Hitung saran</button>
                            <span class="text-ink-3 sm:ml-2">Berdasarkan kata yang sama dengan JD, tanpa AI. Hanya saran.</span>
                        </form>
                        @if (($suggestion['section_id'] ?? null) === $section->id)
                            @php $byId = $section->blocks->keyBy('id'); @endphp
                            <ol class="mt-4 list-decimal pl-5 space-y-2">
                                @foreach ($suggestion['rows'] as $row)
                                    @continue(! $byId->has($row['id']))
                                    <li>
                                        <span class="font-medium">{{ $byId[$row['id']]->title ?: Str::limit($byId[$row['id']]->body['paragraph'] ?? '', 60) }}</span>
                                        <span class="text-ink-3">skor {{ $row['score'] }}</span>
                                        @if ($row['matches'])
                                            <span class="flex flex-wrap gap-1.5 mt-1">@foreach (array_slice($row['matches'], 0, 8) as $match)<span class="hit">{{ $match }}</span>@endforeach</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                            <form action="{{ route('composer.reorder', $document) }}" method="POST" class="mt-2">
                                @csrf
                                <input type="hidden" name="section_id" value="{{ $section->id }}">
                                @foreach ($suggestion['rows'] as $row)<input type="hidden" name="block_order[]" value="{{ $row['id'] }}">@endforeach
                                <button type="submit" class="btn btn-primary btn-sm">Terapkan urutan ini</button>
                            </form>
                        @endif
                    </details>
                @endif
            </div>
        </section>
    @endforeach
    </div>

    <aside class="grid grid-cols-1 gap-6 min-w-0" aria-label="Pengaturan dokumen">
        @if (! empty($document->pdf_stats))
            <p class="{{ empty($document->pdf_stats['warnings']) ? 'text-sm text-ink-2' : 'notice notice-warn' }}">
                Export terakhir: {{ $document->pdf_stats['pages'] }} halaman.
                @foreach ($document->pdf_stats['warnings'] ?? [] as $warning) {{ $warning }} @endforeach
            </p>
        @endif

        <form action="{{ route('composer.update', $document) }}" method="POST" class="grid grid-cols-1 gap-3.5">
            @csrf
            @method('PATCH')
            <h2 class="font-semibold">Header dan pengaturan</h2>
            <label class="block text-sm font-medium text-ink-2">Nama dokumen
                <input type="text" name="name" value="{{ old('name', $document->name) }}" required class="{{ $input }}">
            </label>
            <label class="block text-sm font-medium text-ink-2">Bahasa
                <select name="language" class="{{ $input }}">
                    <option value="id" @selected($document->language === 'id')>Indonesia</option>
                    <option value="en" @selected($document->language === 'en')>English</option>
                </select>
            </label>
            <label class="block text-sm font-medium text-ink-2">Nama di CV
                <input type="text" name="header_name" value="{{ old('header_name', $header['name'] ?? '') }}" class="{{ $input }}">
            </label>
            <label class="block text-sm font-medium text-ink-2">Headline
                <input type="text" name="headline" list="other-headlines" value="{{ old('headline', $header['headline'] ?? '') }}" class="{{ $input }}">
                <datalist id="other-headlines">@foreach ($otherHeadlines as $h)<option value="{{ $h }}">@endforeach</datalist>
                @if ($otherHeadlines->isNotEmpty())<span class="font-normal text-ink-3">Kosongkan lalu pilih untuk memakai headline dokumen lain.</span>@endif
            </label>
            <label class="block text-sm font-medium text-ink-2">Kontak (satu per baris)
                <textarea name="contact" rows="4" class="{{ $input }}">{{ old('contact', implode("\n", $header['contact'] ?? [])) }}</textarea>
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input type="hidden" name="show_photo" value="0">
                <input type="checkbox" name="show_photo" value="1" @checked($document->show_photo)>
                Tampilkan foto di PDF
            </label>
            <div><button type="submit" class="btn btn-primary">Simpan</button></div>
        </form>

        <form action="{{ route('composer.photo', $document) }}" method="POST" enctype="multipart/form-data" class="grid grid-cols-1 gap-3 border-t border-line pt-6">
            @csrf
            <h2 class="font-semibold">Foto</h2>
            @if ($photoSrc)
                <img src="{{ $photoSrc }}" alt="Foto CV" class="w-16 h-20 object-cover rounded-sm border border-line">
            @else
                <p class="text-sm text-ink-3">Belum ada foto.</p>
            @endif
            <label for="photo" class="text-sm font-medium text-ink-2">Foto (jpg/png, maks 2 MB)</label>
            <input id="photo" type="file" name="photo" accept="image/jpeg,image/png" required class="w-full">
            <div><button type="submit" class="btn">Unggah</button></div>
        </form>
    </aside>
</div>
@endsection
