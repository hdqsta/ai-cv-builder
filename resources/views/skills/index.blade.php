@extends('layouts.app')

@section('content')
<div class="grid grid-cols-1 md:grid-cols-3 gap-x-10 gap-y-6">
    <!-- Skills List Column (2 cols wide on md+) -->
    <div class="md:col-span-2 space-y-6">
        <div class="flex items-center gap-4 min-w-0">
            @if ($skills->isNotEmpty())
                @include('partials.art', ['name' => 'skill', 'class' => 'w-20 h-auto shrink-0'])
            @endif
            <h1 class="text-2xl sm:text-3xl font-medium">Skills Inventory</h1>
        </div>

        @if ($skills->isEmpty())
            <div class="sheet px-6 py-10 text-center text-ink-3">
                @include('partials.art', ['name' => 'skill', 'class' => 'w-40 h-auto mx-auto mb-5'])
                No skills added yet. Add your first skill on the right.
            </div>
        @else
            <!-- Group skills by category -->
            @php
                $groupedSkills = $skills->groupBy('category');
            @endphp

            <div class="space-y-6">
                @foreach ($groupedSkills as $category => $categorySkills)
                    <div class="sheet p-5 sm:p-6">
                        <h2 class="text-lg font-semibold text-ink mb-4 border-b border-line pb-2">
                            {{ $category }}
                        </h2>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($categorySkills as $skill)
                                <div class="inline-flex items-center bg-raised pl-3 rounded-md text-sm border border-line">
                                    <span>{{ $skill->name }}</span>
                                    <form action="{{ route('skills.destroy', $skill) }}" method="POST">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-quiet text-bad" aria-label="Hapus {{ $skill->name }}">
                                            &times;
                                        </button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <!-- Quick Add Form Column (1 col wide) -->
    <div>
        <div class="sheet p-6 sticky top-24">
            <h2 class="text-lg font-semibold text-ink mb-4">Add New Skill</h2>
            <form action="{{ route('skills.store') }}" method="POST" class="space-y-4">
                @csrf

                <!-- Skill Name -->
                <div>
                    <label for="name" class="block text-sm font-medium text-ink-2">Skill Name</label>
                    <input type="text" name="name" id="name" required placeholder="e.g. PHP, Vue.js, Docker"
                           class="mt-1 block w-full">
                </div>

                <!-- Category -->
                <div>
                    <label for="category" class="block text-sm font-medium text-ink-2">Category</label>
                    <input type="text" name="category" id="category" required placeholder="e.g. Frontend, Backend, Tools"
                           class="mt-1 block w-full"
                           list="categories-list">
                    <!-- Dynamic datalist suggestions based on existing categories -->
                    <datalist id="categories-list">
                        @foreach ($skills->pluck('category')->unique() as $cat)
                            <option value="{{ $cat }}">
                        @endforeach
                    </datalist>
                </div>

                <button type="submit"
                        class="btn btn-primary w-full">
                    Add Skill
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
