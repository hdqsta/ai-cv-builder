@extends('layouts.app')

@section('content')
<div class="sheet max-w-2xl mx-auto p-5 sm:p-8">
    <div class="flex items-center gap-4 mb-6">
        @include('partials.art', ['name' => 'project', 'class' => 'w-20 h-auto shrink-0'])
        <h1 class="text-2xl sm:text-3xl font-medium">Edit Project</h1>
    </div>

    <form action="{{ route('projects.update', $project) }}" method="POST" class="space-y-6">
        @csrf
        @method('PUT')

        <!-- Project Name -->
        <div>
            <label for="name" class="block text-sm font-medium text-ink-2">Project Name</label>
            <input type="text" name="name" id="name" value="{{ old('name', $project->name) }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Tech Stack -->
        <div>
            <label for="tech_stack_input" class="block text-sm font-medium text-ink-2">Tech Stack (comma-separated)</label>
            <input type="text" name="tech_stack_input" id="tech_stack_input"
                   value="{{ old('tech_stack_input', !empty($project->tech_stack) ? implode(', ', $project->tech_stack) : '') }}" placeholder="Laravel, Vue, Tailwind CSS"
                   class="mt-1 block w-full">
        </div>

        <!-- Link -->
        <div>
            <label for="link" class="block text-sm font-medium text-ink-2">Project Link (optional)</label>
            <input type="url" name="link" id="link" value="{{ old('link', $project->link) }}" placeholder="https://github.com/username/project"
                   class="mt-1 block w-full">
        </div>

        <!-- Bullet Points -->
        <div>
            <label class="block text-sm font-medium text-ink-2 mb-2">Project Key Accomplishments</label>
            <div id="bullets-container" class="space-y-4">
                @foreach ($project->bulletPoints as $index => $bullet)
                    <div class="flex gap-2 items-start">
                        <input type="hidden" name="bullets[{{ $index }}][id]" value="{{ $bullet->id }}">
                        <textarea aria-label="Poin" name="bullets[{{ $index }}][content]" rows="2" required
                                  class="flex-1">{{ $bullet->content }}</textarea>
                        <button type="button" onclick="this.parentNode.remove()"
                                class="btn btn-danger">Remove</button>
                    </div>
                @endforeach
            </div>
            <button type="button" id="add-bullet-btn"
                    class="btn mt-3">
                + Add Bullet Point
            </button>
        </div>

        <!-- Submit Buttons -->
        <div class="pt-4 border-t border-line flex justify-end gap-3">
            <a href="{{ route('projects.index') }}"
               class="btn">
                Cancel
            </a>
            <button type="submit"
                    class="btn btn-primary">
                Save Changes
            </button>
        </div>
    </form>
</div>

<script>
    let bulletIndex = {{ $project->bulletPoints->count() }};
    document.getElementById('add-bullet-btn').addEventListener('click', function() {
        const container = document.getElementById('bullets-container');
        const div = document.createElement('div');
        div.className = 'flex gap-2 items-start';
        div.innerHTML = `
            <textarea aria-label="Poin" name="bullets[${bulletIndex}][content]" rows="2" required placeholder="Describe what you built..."
                      class="flex-1"></textarea>
            <button type="button" onclick="this.parentNode.remove()"
                    class="btn btn-danger">Remove</button>
        `;
        container.appendChild(div);
        bulletIndex++;
    });
</script>
@endsection
