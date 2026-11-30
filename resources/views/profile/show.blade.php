<x-app-layout :title="__('Profile')">
    <x-slot name="header">
        <h1 class="font-semibold text-xl text-[var(--ink)] leading-tight">
            {{ __('Profile') }}
        </h1>
    </x-slot>

    <div>
        <div class="max-w-7xl mx-auto py-10 sm:px-6 lg:px-8">
            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updateProfileInformation()))
                @livewire('profile.update-profile-information-form')

                <x-jet-section-border />
            @endif

            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.update-password-form')
                </div>

                <x-jet-section-border />
            @endif

            @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.two-factor-authentication-form')
                </div>

                <x-jet-section-border />
            @endif

            <div class="mt-10 sm:mt-0">
                @livewire('profile.logout-other-browser-sessions-form')
            </div>

            <x-jet-section-border />

            {{-- EA-4 (POPIA s23): the person's own data, downloadable at any time. --}}
            <div class="mt-10 sm:mt-0">
                <x-jet-action-section>
                    <x-slot name="title">{{ __('Your data') }}</x-slot>
                    <x-slot name="description">{{ __('Download everything Dot.Files holds about you.') }}</x-slot>
                    <x-slot name="content">
                        <p class="max-w-xl text-sm text-[var(--ink-soft)]">
                            {{ __('One file with your account details, your companies, the documents you filed (names and details, not their content), shares made by you or to you, sharing activity that names you, your notices and your signed-in sessions. Companies keep their own documents; ask the company to delete a document, or ask privacy@infodot.co.za about anything in this file.') }}
                        </p>
                        <div class="mt-5">
                            <a href="{{ route('profile.data-export') }}" class="inline-flex items-center px-4 py-2 bg-[var(--panel)] border border-[var(--line-strong)] rounded-md font-semibold text-sm text-[var(--ink)] hover:bg-[var(--panel-soft)] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[var(--ink)] active:bg-[var(--panel-soft)] transition ease-in-out duration-150" download>
                                {{ __('Download my data') }}
                            </a>
                        </div>
                    </x-slot>
                </x-jet-action-section>
            </div>

            <x-jet-section-border />

            <div class="mt-10 sm:mt-0">
                @livewire('profile.delete-user-form')
            </div>
        </div>
    </div>
</x-app-layout>
