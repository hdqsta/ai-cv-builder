@extends('layouts.app')

@section('content')
<div class="space-y-6 max-w-4xl mx-auto">
    <div class="flex flex-wrap justify-between items-center gap-3">
        <div class="flex items-center gap-4 min-w-0">
            @if ($certifications->isNotEmpty())
                @include('partials.art', ['name' => 'certificate', 'class' => 'w-20 h-auto shrink-0'])
            @endif
            <h1 class="text-2xl sm:text-3xl font-medium">Certifications</h1>
        </div>
        <a href="{{ route('certifications.create') }}"
           class="btn btn-primary">
            + Add Certification
        </a>
    </div>

    @if ($certifications->isEmpty())
        <div class="sheet px-6 py-10 text-center text-ink-3">
            @include('partials.art', ['name' => 'certificate', 'class' => 'w-40 h-auto mx-auto mb-5'])
            No certifications added yet.
        </div>
    @else
        <div class="space-y-4">
            @foreach ($certifications as $certification)
                <div class="sheet p-5 sm:p-6">
                    <div class="flex flex-wrap justify-between items-start gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-ink">{{ $certification->name }}</h2>
                            <p class="text-sm font-medium text-ink-2">{{ $certification->issuer }}</p>
                            <p class="text-sm text-ink-3 mt-1">Year Earned: {{ $certification->year }}</p>
                        </div>
                        <div class="flex gap-2 shrink-0">
                            <a href="{{ route('certifications.edit', $certification) }}"
                               class="btn btn-sm">
                                Edit
                            </a>
                            <form action="{{ route('certifications.destroy', $certification) }}" method="POST"
                                  data-confirm="Are you sure you want to delete this certification?">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        class="btn btn-danger btn-sm">
                                    Delete
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
