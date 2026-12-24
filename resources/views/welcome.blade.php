@extends('layouts.app')

@php
    $tasks = [
        ['composer.index', 'composer', 'CV Composer', 'Susun ulang CV yang sudah jadi, teksnya tidak diubah AI'],
        ['pdf-checker.create', 'pdf-check', 'Cek ATS PDF Instan', 'Nilai satu file PDF terhadap sebuah lowongan'],
        ['master-check.create', 'profile-check', 'Cek ATS Master Profile', 'Nilai seluruh isi profilmu terhadap sebuah lowongan'],
        ['cv.upload.form', 'upload', 'Upload CV lama', 'Isi Master Profile dari file PDF atau DOCX'],
    ];
    $modules = [
        ['experiences.index', 'experience', 'Pengalaman kerja', 'Perusahaan, posisi, tanggal, dan poin pencapaian', $stats['experiences_count'], 'entri'],
        ['projects.index', 'project', 'Proyek', 'Teknologi yang dipakai dan kontribusimu', $stats['projects_count'], 'proyek'],
        ['education.index', 'education', 'Pendidikan', 'Institusi, jurusan, IPK, dan tahun studi', $stats['education_count'], 'riwayat'],
        ['skills.index', 'skill', 'Skills', 'Keahlian teknis dan tools per kategori', $stats['skills_count'], 'keahlian'],
        ['certifications.index', 'certificate', 'Sertifikasi', 'Sertifikat, penerbit, dan tahun perolehan', $stats['certifications_count'], 'sertifikat'],
    ];
@endphp

@section('content')
<section class="mat overflow-hidden grid md:grid-cols-2 items-center">
    <div class="px-5 pt-8 sm:px-10 sm:pt-10 md:py-10">
        <h1 class="text-3xl lg:text-4xl font-medium text-balance">Siapkan CV untuk satu lowongan</h1>
        <p class="mt-3 mb-6 max-w-md">
            Tempel job description-nya. AI menyesuaikan isi profilmu dengan lowongan itu, tanpa menambah fakta baru.
        </p>
        <a href="{{ route('tailoring.create') }}" class="btn">Tailor CV dari job description</a>
    </div>
    @include('partials.art', ['name' => 'desk', 'owner' => $profile?->name, 'class' => 'w-full h-auto'])
</section>

<div class="mt-10 grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:gap-14 items-start">
    <section aria-label="Alat lain">
        <ul>
            @foreach ($tasks as [$route, $art, $label, $description])
                <li class="border-b border-line">
                    <a href="{{ route($route) }}" class="group flex items-center gap-4 py-4">
                        @include('partials.art', ['name' => $art, 'class' => 'w-24 h-20 shrink-0'])
                        <span class="min-w-0">
                            <span class="font-medium group-hover:underline underline-offset-3">{{ $label }}</span>
                            <span class="block text-sm text-ink-3">{{ $description }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="sheet px-5 pt-6 pb-3 sm:px-12 sm:pt-10 sm:pb-6" aria-labelledby="master-profile">
        <div class="flex items-start justify-between gap-4 mb-7">
            <div class="min-w-0">
                <p class="text-sm text-ink-3">Master Profile</p>
                <h2 id="master-profile" class="text-2xl font-medium">{{ $profile ? $profile->name : 'Biodata belum diisi' }}</h2>
            </div>
            <a href="{{ route('profile.edit') }}" class="btn shrink-0">{{ $stats['profile_filled'] ? 'Edit biodata' : 'Isi biodata' }}</a>
        </div>
        <ul>
            @foreach ($modules as [$route, $art, $label, $description, $count, $unit])
                <li>
                    <a href="{{ route($route) }}" class="group grid grid-cols-[auto_1fr_auto] gap-x-4 py-3.5 border-t {{ $count ? 'border-ink' : 'border-dashed border-control' }}">
                        @include('partials.art', ['name' => $art, 'class' => 'row-span-2 self-center w-14 h-auto'])
                        <span class="font-semibold group-hover:underline underline-offset-3">{{ $label }}</span>
                        @if ($count)
                            <span class="tabular-nums text-ink-2">{{ $count }} {{ $unit }}</span>
                        @else
                            <span class="link">Tambah</span>
                        @endif
                        <span class="col-span-2 text-sm text-ink-3">{{ $count ? $description : 'Belum ada isinya' }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
</div>
@endsection
