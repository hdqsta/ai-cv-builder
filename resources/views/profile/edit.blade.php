@extends('layouts.app')

@section('content')
<div class="sheet max-w-2xl mx-auto p-5 sm:p-8">
    <div class="flex items-center gap-4 mb-6">
        @include('partials.art', ['name' => 'profile', 'class' => 'w-20 h-auto shrink-0'])
        <h1 class="text-2xl sm:text-3xl font-medium">Edit Profile Details</h1>
    </div>

    <form action="{{ route('profile.update') }}" method="POST" class="space-y-6">
        @csrf

        <!-- Name -->
        <div>
            <label for="name" class="block text-sm font-medium text-ink-2">Full Name</label>
            <input type="text" name="name" id="name" value="{{ old('name', $profile->name) }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Email -->
        <div>
            <label for="email" class="block text-sm font-medium text-ink-2">Email Address</label>
            <input type="email" name="email" id="email" value="{{ old('email', $profile->email) }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Phone -->
        <div>
            <label for="phone" class="block text-sm font-medium text-ink-2">Phone Number</label>
            <input type="text" name="phone" id="phone" value="{{ old('phone', $profile->phone) }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Location -->
        <div>
            <label for="location" class="block text-sm font-medium text-ink-2">Location (City, Country)</label>
            <input type="text" name="location" id="location" value="{{ old('location', $profile->location) }}" required
                   class="mt-1 block w-full">
        </div>

        <!-- Summary -->
        <div>
            <label for="summary" class="block text-sm font-medium text-ink-2">Professional Summary</label>
            <textarea name="summary" id="summary" rows="4"
                      class="mt-1 block w-full">{{ old('summary', $profile->summary) }}</textarea>
        </div>

        <!-- Links -->
        <div>
            <label class="block text-sm font-medium text-ink-2 mb-2">Social & Portfolio Links</label>
            <div id="links-container" class="space-y-2">
                @if (!empty($profile->links))
                    @foreach ($profile->links as $link)
                        <div class="flex gap-2 items-center">
                            <input type="text" aria-label="Tautan" name="links[]" value="{{ $link }}" placeholder="https://linkedin.com/in/username"
                                   class="flex-1">
                            <button type="button" onclick="this.parentNode.remove()"
                                    class="btn btn-danger">Remove</button>
                        </div>
                    @endforeach
                @else
                    <div class="flex gap-2 items-center">
                        <input type="text" aria-label="Tautan" name="links[]" placeholder="https://linkedin.com/in/username"
                               class="flex-1">
                        <button type="button" onclick="this.parentNode.remove()"
                                class="btn btn-danger">Remove</button>
                    </div>
                @endif
            </div>
            <button type="button" id="add-link-btn"
                    class="btn mt-3">
                + Add Link
            </button>
        </div>

        <!-- Submit Button -->
        <div class="pt-4 border-t border-line flex justify-end">
            <button type="submit"
                    class="btn btn-primary">
                Save Profile
            </button>
        </div>
    </form>
</div>

<script>
    document.getElementById('add-link-btn').addEventListener('click', function() {
        const container = document.getElementById('links-container');
        const div = document.createElement('div');
        div.className = 'flex gap-2 items-center';
        div.innerHTML = `
            <input type="text" aria-label="Tautan" name="links[]" placeholder="https://linkedin.com/in/username"
                   class="flex-1">
            <button type="button" onclick="this.parentNode.remove()"
                    class="btn btn-danger">Remove</button>
        `;
        container.appendChild(div);
    });
</script>
@endsection
