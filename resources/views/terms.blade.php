<x-guest-layout>
    <div class="pt-4 pb-12 bg-[var(--paper)]">
        <div class="min-h-screen flex flex-col items-center pt-6 sm:pt-0 px-4">
            <div>
                <x-jet-authentication-card-logo />
            </div>

            <div class="fx-legal w-full sm:max-w-2xl mt-6">
                <h1>{{ __('Terms of service') }}</h1>
                {!! $terms !!}
            </div>
        </div>
    </div>
</x-guest-layout>
