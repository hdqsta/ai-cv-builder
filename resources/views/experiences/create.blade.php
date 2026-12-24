@extends('layouts.app')

@section('content')
<div class="sheet max-w-2xl mx-auto p-5 sm:p-8">
    <div class="flex items-center gap-4 mb-6">
        @include('partials.art', ['name' => 'experience', 'class' => 'w-20 h-auto shrink-0'])
        <h1 class="text-2xl sm:text-3xl font-medium">Add Work Experience</h1>
    </div>

    <form action="{{ route('experiences.store') }}" method="POST" class="space-y-6">
        @csrf

        <!-- Company -->
        <div>
            <label for="company" class="block text-sm font-medium text-ink-2">Company Name</label>
            <input type="text" name="company" id="company" value="{{ old('company') }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Position -->
        <div>
            <label for="position" class="block text-sm font-medium text-ink-2">Job Title / Position</label>
            <input type="text" name="position" id="position" value="{{ old('position') }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Track -->
        <div>
            <label for="track" class="block text-sm font-medium text-ink-2">Jalur CV</label>
            <select name="track" id="track" required
                    class="mt-1 block w-full">
                @foreach (\App\Models\Experience::TRACKS as $value => $label)
                    <option value="{{ $value }}" @selected(old('track', 'all') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <!-- Dates -->
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <label for="start_date" class="block text-sm font-medium text-ink-2">Start Date</label>
                <input type="date" name="start_date" id="start_date" value="{{ old('start_date') }}" required
                       class="mt-1 block w-full">
            </div>
            <div>
                <label for="end_date" class="block text-sm font-medium text-ink-2">End Date (Leave blank if present)</label>
                <input type="date" name="end_date" id="end_date" value="{{ old('end_date') }}"
                       class="mt-1 block w-full">
            </div>
        </div>

        <!-- Bullet Points -->
        <div>
            <label class="block text-sm font-medium text-ink-2 mb-2">Key Responsibilities & Accomplishments</label>
            <div id="bullets-container" class="space-y-4">
                <!-- Initial Empty Bullet -->
                <div class="flex gap-2 items-start">
                    <textarea aria-label="Poin" name="bullets[0][content]" rows="2" required placeholder="Describe your achievement..."
                              class="flex-1"></textarea>
                    <button type="button" onclick="this.parentNode.remove()"
                            class="btn btn-danger">Remove</button>
                </div>
            </div>
            <button type="button" id="add-bullet-btn"
                    class="btn mt-3">
                + Add Bullet Point
            </button>
        </div>

        <!-- Submit Buttons -->
        <div class="pt-4 border-t border-line flex justify-end gap-3">
            <a href="{{ route('experiences.index') }}"
               class="btn">
                Cancel
            </a>
            <button type="submit"
                    class="btn btn-primary">
                Create Experience
            </button>
        </div>
    </form>
</div>

<script>
    let bulletIndex = 1;
    document.getElementById('add-bullet-btn').addEventListener('click', function() {
        const container = document.getElementById('bullets-container');
        const div = document.createElement('div');
        div.className = 'flex gap-2 items-start';
        div.innerHTML = `
            <textarea aria-label="Poin" name="bullets[${bulletIndex}][content]" rows="2" required placeholder="Describe your achievement..."
                      class="flex-1"></textarea>
            <button type="button" onclick="this.parentNode.remove()"
                    class="btn btn-danger">Remove</button>
        `;
        container.appendChild(div);
        bulletIndex++;
    });
</script>
@endsection
