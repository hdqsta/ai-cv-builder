@extends('layouts.app')

@section('content')
<div class="space-y-6 max-w-4xl mx-auto">
    <div class="flex flex-wrap justify-between items-center gap-3">
        <div class="flex items-center gap-4 min-w-0">
            @if ($educations->isNotEmpty())
                @include('partials.art', ['name' => 'education', 'class' => 'w-20 h-auto shrink-0'])
            @endif
            <h1 class="text-2xl sm:text-3xl font-medium">Academic Background</h1>
        </div>
        <a href="{{ route('education.create') }}"
           class="btn btn-primary">
            + Add Education
        </a>
    </div>

    @if ($educations->isEmpty())
        <div class="sheet px-6 py-10 text-center text-ink-3">
            @include('partials.art', ['name' => 'education', 'class' => 'w-40 h-auto mx-auto mb-5'])
            No education history added yet.
        </div>
    @else
        <div class="space-y-6">
            @foreach ($educations as $education)
                <div class="sheet p-5 sm:p-6">
                    <div class="flex flex-wrap justify-between items-start gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-ink">{{ $education->degree }}</h2>
                            <p class="text-sm font-medium text-ink-2">{{ $education->institution }}</p>
                            <p class="text-sm text-ink-3 mt-1">
                                {{ $education->start_date->format('M Y') }} -
                                {{ $education->end_date ? $education->end_date->format('M Y') : 'Present' }}
                            </p>
                        </div>
                        <div class="flex gap-2 shrink-0">
                            <a href="{{ route('education.edit', $education) }}"
                               class="btn btn-sm">
                                Edit
                            </a>
                            <form action="{{ route('education.destroy', $education) }}" method="POST"
                                  data-confirm="Are you sure you want to delete this education entry?">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        class="btn btn-danger btn-sm">
                                    Delete
                                </button>
                            </form>
                        </div>
                    </div>

                    @if ($education->notes)
                        <div class="mt-4 border-t border-line pt-4">
                            <h3 class="text-sm font-semibold text-ink-3 mb-1">Additional Notes</h3>
                            <p class="text-sm text-ink-2 whitespace-pre-line">{{ $education->notes }}</p>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
