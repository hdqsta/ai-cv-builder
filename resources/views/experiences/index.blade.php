@extends('layouts.app')

@section('content')
<div class="space-y-6 max-w-4xl mx-auto">
    <div class="flex flex-wrap justify-between items-center gap-3">
        <div class="flex items-center gap-4 min-w-0">
            @if ($experiences->isNotEmpty())
                @include('partials.art', ['name' => 'experience', 'class' => 'w-20 h-auto shrink-0'])
            @endif
            <h1 class="text-2xl sm:text-3xl font-medium">Work Experience</h1>
        </div>
        <a href="{{ route('experiences.create') }}"
           class="btn btn-primary">
            + Add Experience
        </a>
    </div>

    @if ($experiences->isEmpty())
        <div class="sheet px-6 py-10 text-center text-ink-3">
            @include('partials.art', ['name' => 'experience', 'class' => 'w-40 h-auto mx-auto mb-5'])
            No work experiences added yet.
        </div>
    @else
        <div class="space-y-6">
            @foreach ($experiences as $experience)
                <div class="sheet p-5 sm:p-6">
                    <div class="flex flex-wrap justify-between items-start gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-ink">{{ $experience->position }}</h2>
                            <p class="text-sm font-medium text-ink-2">{{ $experience->company }}</p>
                            <span class="tag mt-1">{{ \App\Models\Experience::TRACKS[$experience->track] ?? $experience->track }}</span>
                            <p class="text-sm text-ink-3 mt-1">
                                {{ $experience->start_date->format('M Y') }} -
                                {{ $experience->end_date ? $experience->end_date->format('M Y') : 'Present' }}
                            </p>
                        </div>
                        <div class="flex gap-2 shrink-0">
                            <a href="{{ route('experiences.edit', $experience) }}"
                               class="btn btn-sm">
                                Edit
                            </a>
                            <form action="{{ route('experiences.destroy', $experience) }}" method="POST"
                                  data-confirm="Are you sure you want to delete this experience?">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        class="btn btn-danger btn-sm">
                                    Delete
                                </button>
                            </form>
                        </div>
                    </div>

                    @if ($experience->bulletPoints->isNotEmpty())
                        <div class="mt-4 border-t border-line pt-4">
                            <h3 class="text-sm font-semibold text-ink-3 mb-2">Key Accomplishments</h3>
                            <ul class="list-disc pl-5 space-y-1 text-sm text-ink-2">
                                @foreach ($experience->bulletPoints as $bullet)
                                    <li>{{ $bullet->content }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
