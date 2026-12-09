<x-filament-panels::page>
    @include('cmf-agent::connect-guide', $this->connectViewData())

    <x-filament::section
        icon="heroicon-o-shield-check"
        :heading="__('Authorized clients')"
        :description="__('Review the OAuth clients that can currently act as you. Revoking an authorization ends its whole token chain.')"
    >
        @if ($this->authorizationSchemaAvailable())
            {{ $this->table }}
        @else
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('Authorized clients are unavailable until the OAuth database tables are installed.') }}
            </p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
