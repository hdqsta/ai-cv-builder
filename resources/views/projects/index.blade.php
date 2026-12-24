@extends('layouts.app')

@section('content')
<div class="space-y-6 max-w-4xl mx-auto">
    <div class="flex flex-wrap justify-between items-center gap-3">
        <div class="flex items-center gap-4 min-w-0">
            @if ($projects->isNotEmpty())
                @include('partials.art', ['name' => 'project', 'class' => 'w-20 h-auto shrink-0'])
            @endif
            <h1 class="text-2xl sm:text-3xl font-medium">Projects Portfolio</h1>
        </div>
        <a href="{{ route('projects.create') }}"
           class="btn btn-primary">
            + Add Project
        </a>
    </div>

    @if ($projects->isEmpty())
        <div class="sheet px-6 py-10 text-center text-ink-3">
            @include('partials.art', ['name' => 'project', 'class' => 'w-40 h-auto mx-auto mb-5'])
            No projects added yet.
        </div>
    @else
        <div class="space-y-6">
            @foreach ($projects as $project)
                <div class="sheet p-5 sm:p-6">
                    <div class="flex flex-wrap justify-between items-start gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-ink">{{ $project->name }}</h2>
                            @if ($project->link)
                                <a href="{{ $project->link }}" target="_blank" class="link text-sm text-ink-2 mt-1 inline-block break-all">
                                    {{ $project->link }}
                                </a>
                            @endif

                            @if (!empty($project->tech_stack))
                                <div class="flex flex-wrap gap-1.5 mt-2">
                                    @foreach ($project->tech_stack as $tech)
                                        <span class="tag">
                                            {{ $tech }}
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div class="flex gap-2 shrink-0">
                            <a href="{{ route('projects.edit', $project) }}"
                               class="btn btn-sm">
                                Edit
                            </a>
                            <form action="{{ route('projects.destroy', $project) }}" method="POST"
                                  data-confirm="Are you sure you want to delete this project?">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        class="btn btn-danger btn-sm">
                                    Delete
                                </button>
                            </form>
                        </div>
                    </div>

                    @if ($project->bulletPoints->isNotEmpty())
                        <div class="mt-4 border-t border-line pt-4">
                            <h3 class="text-sm font-semibold text-ink-3 mb-2">Project Accomplishments</h3>
                            <ul class="list-disc pl-5 space-y-1 text-sm text-ink-2">
                                @foreach ($project->bulletPoints as $bullet)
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
