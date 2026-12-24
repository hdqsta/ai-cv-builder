@extends('layouts.app')

@section('content')
<div class="sheet max-w-2xl mx-auto p-5 sm:p-8">
    <div class="flex items-center gap-4 mb-6">
        @include('partials.art', ['name' => 'certificate', 'class' => 'w-20 h-auto shrink-0'])
        <h1 class="text-2xl sm:text-3xl font-medium">Add Certification</h1>
    </div>

    <form action="{{ route('certifications.store') }}" method="POST" class="space-y-6">
        @csrf

        <!-- Name -->
        <div>
            <label for="name" class="block text-sm font-medium text-ink-2">Certification Name</label>
            <input type="text" name="name" id="name" value="{{ old('name') }}" required placeholder="e.g. AWS Certified Solutions Architect"
                   class="mt-1 block w-full">
        </div>

        <!-- Issuer -->
        <div>
            <label for="issuer" class="block text-sm font-medium text-ink-2">Issuing Organization</label>
            <input type="text" name="issuer" id="issuer" value="{{ old('issuer') }}" required placeholder="e.g. Amazon Web Services"
                   class="mt-1 block w-full">
        </div>

        <!-- Year -->
        <div>
            <label for="year" class="block text-sm font-medium text-ink-2">Year Earned</label>
            <input type="text" name="year" id="year" value="{{ old('year') }}" required placeholder="e.g. 2024" maxlength="4" pattern="\d{4}"
                   class="mt-1 block w-full">
        </div>

        <!-- Submit Buttons -->
        <div class="pt-4 border-t border-line flex justify-end gap-3">
            <a href="{{ route('certifications.index') }}"
               class="btn">
                Cancel
            </a>
            <button type="submit"
                    class="btn btn-primary">
                Create Certification
            </button>
        </div>
    </form>
</div>
@endsection
