<x-app-layout :title="__('New company')">
    <x-slot name="header">
        <h1 class="font-semibold text-xl text-[var(--ink)] leading-tight">
            {{ __('Create team') }}
        </h1>
    </x-slot>

    <div>
        <div class="max-w-7xl mx-auto py-10 sm:px-6 lg:px-8">
            @livewire('teams.create-team-form')
        </div>
    </div>
</x-app-layout>
