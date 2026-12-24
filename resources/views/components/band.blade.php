{{-- Page header band. $tone is the band colour and should match the illustration's own background. --}}
@props(['art', 'title', 'tone' => 'bg-mat text-on-action'])
<div class="{{ $tone }} rounded-lg overflow-hidden flex items-center gap-6 px-5 py-6 sm:px-8">
    <div class="min-w-0 flex-1">
        <h1 class="text-2xl sm:text-3xl font-medium">{{ $title }}</h1>
        <div class="mt-2">{{ $slot }}</div>
    </div>
    @include('partials.art', ['name' => $art, 'class' => 'hidden sm:block w-44 h-auto shrink-0'])
</div>
