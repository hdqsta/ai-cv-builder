@extends('layouts.app')

@section('content')
<div class="sheet max-w-2xl mx-auto p-5 sm:p-8">
    <div class="flex items-center gap-4 mb-6">
        @include('partials.art', ['name' => 'education', 'class' => 'w-20 h-auto shrink-0'])
        <h1 class="text-2xl sm:text-3xl font-medium">Add Education Entry</h1>
    </div>

    <form action="{{ route('education.store') }}" method="POST" class="space-y-6">
        @csrf

        <!-- Institution -->
        <div>
            <label for="institution" class="block text-sm font-medium text-ink-2">Institution Name</label>
            <input type="text" name="institution" id="institution" value="{{ old('institution') }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Degree -->
        <div>
            <label for="degree" class="block text-sm font-medium text-ink-2">Degree / Study Program</label>
            <input type="text" name="degree" id="degree" value="{{ old('degree') }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Dates -->
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <label for="start_date" class="block text-sm font-medium text-ink-2">Start Date</label>
                <input type="date" name="start_date" id="start_date" value="{{ old('start_date') }}" required
                       class="mt-1 block w-full">
            </div>
            <div>
                <label for="end_date" class="block text-sm font-medium text-ink-2">End Date (or expected date)</label>
                <input type="date" name="end_date" id="end_date" value="{{ old('end_date') }}"
                       class="mt-1 block w-full">
            </div>
        </div>

        <!-- Notes -->
        <div>
            <label for="notes" class="block text-sm font-medium text-ink-2">Notes (GPA, awards, achievements, etc.)</label>
            <textarea name="notes" id="notes" rows="4" placeholder="GPA: 3.8/4.0&#10;Honors: Dean's List..."
                      class="mt-1 block w-full">{{ old('notes') }}</textarea>
        </div>

        <!-- Submit Buttons -->
        <div class="pt-4 border-t border-line flex justify-end gap-3">
            <a href="{{ route('education.index') }}"
               class="btn">
                Cancel
            </a>
            <button type="submit"
                    class="btn btn-primary">
                Create Entry
            </button>
        </div>
    </form>
</div>
@endsection
