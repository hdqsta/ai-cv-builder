<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'AI CV Builder' }}</title>

    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
@php
    $mainLinks = [
        'home' => ['Dashboard', 'home'],
        'tailoring.create' => ['Tailor CV', 'tailoring.*'],
        'composer.index' => ['CV Composer', 'composer.*'],
    ];
    $profileLinks = [
        'profile.edit' => ['Biodata', 'profile.*'],
        'experiences.index' => ['Pengalaman', 'experiences.*'],
        'projects.index' => ['Proyek', 'projects.*'],
        'education.index' => ['Pendidikan', 'education.*'],
        'skills.index' => ['Skills', 'skills.*'],
        'certifications.index' => ['Sertifikasi', 'certifications.*'],
    ];
    $inProfile = request()->routeIs(...array_column($profileLinks, 1));
    $navLink = 'px-3 py-2 rounded-md text-[0.9375rem] whitespace-nowrap hover:bg-raised hover:text-ink ';
    $menuLink = 'block px-3 py-2 rounded-md hover:bg-raised ';
@endphp
<body class="font-sans min-h-full flex flex-col antialiased">

    <header class="sticky top-0 z-50 bg-sheet border-b border-line">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center gap-8">
            <a href="{{ route('home') }}" class="font-semibold whitespace-nowrap">AI CV Builder</a>

            <nav class="hidden lg:flex items-center gap-1" aria-label="Utama">
                @foreach ($mainLinks as $route => [$label, $pattern])
                    <a href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif
                       class="{{ $navLink }}{{ request()->routeIs($pattern) ? 'bg-raised text-ink font-medium' : 'text-ink-2' }}">{{ $label }}</a>
                @endforeach
                <details class="relative" data-menu>
                    <summary class="flex items-center gap-1 {{ $navLink }}{{ $inProfile ? 'bg-raised text-ink font-medium' : 'text-ink-2' }}">
                        Profil
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
                    </summary>
                    <div class="absolute left-0 top-full mt-1 w-52 p-1 sheet shadow-lg">
                        @foreach ($profileLinks as $route => [$label, $pattern])
                            <a href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif
                               class="{{ $menuLink }}{{ request()->routeIs($pattern) ? 'bg-raised font-medium' : '' }}">{{ $label }}</a>
                        @endforeach
                    </div>
                </details>
            </nav>

            <a href="{{ route('cv.upload.form') }}" class="btn ml-auto hidden lg:inline-flex">Upload CV lama</a>

            <details class="relative ml-auto lg:hidden" data-menu>
                <summary class="btn">Menu</summary>
                <div class="absolute right-0 top-full mt-1 w-60 max-h-[calc(100vh-5rem)] overflow-y-auto p-1 sheet shadow-lg">
                    @foreach ($mainLinks + ['cv.upload.form' => ['Upload CV lama', 'cv.*']] + $profileLinks as $route => [$label, $pattern])
                        <a href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif
                           class="{{ $menuLink }}{{ request()->routeIs($pattern) ? 'bg-raised font-medium' : '' }}{{ $route === 'profile.edit' ? ' mt-1 border-t border-line rounded-t-none' : '' }}">{{ $label }}</a>
                    @endforeach
                </div>
            </details>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 py-8 sm:px-6 lg:px-8 lg:py-10">
        @if (session('success'))
            <div class="notice notice-good mb-6" role="status">{{ session('success') }}</div>
        @endif

        @if (session('error'))
            <div class="notice notice-bad mb-6" role="alert">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="notice notice-bad mb-6" role="alert">
                <p class="font-medium">Terdapat kesalahan input:</p>
                <ul class="list-disc pl-5 mt-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>

    <footer class="border-t border-line mt-12">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 text-sm text-ink-3">AI CV Builder</div>
    </footer>

    <script>
        // Close open menus on outside click or Escape.
        (function () {
            var menus = document.querySelectorAll('[data-menu]');
            document.addEventListener('click', function (e) {
                menus.forEach(function (m) { if (!m.contains(e.target)) { m.open = false; } });
            });
            document.addEventListener('keydown', function (e) {
                if (e.key !== 'Escape') { return; }
                menus.forEach(function (m) {
                    if (m.open) { m.open = false; m.querySelector('summary').focus(); }
                });
            });
        })();
    </script>

    @include('partials.confirm-modal')
</body>
</html>
