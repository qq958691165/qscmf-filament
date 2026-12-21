<x-filament-panels::page>
    {{-- 后台页只放一段短提示词，指向公开接入文档；完整协议只在 /agent-connect 维护一份。 --}}
    <x-filament::section
        icon="heroicon-o-cpu-chip"
        :heading="__('Agent connection guide')"
        :description="__('Hand the short prompt below to your agent. It reads the public guide and follows it instead of guessing endpoints or tool names.')"
    >
        @if ($this->connectViewData()['adminPrompt'] === null)
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('The agent connection is not enabled yet, so there is no prompt to hand out.') }}
            </p>
        @else
            <div class="space-y-3">
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('The full integration document, the official script and the expected output are only on the public page:') }}
                    <a class="font-medium text-primary-600 dark:text-primary-400 underline" href="{{ $this->connectViewData()['guideUrl'] }}" target="_blank" rel="noopener">{{ $this->connectViewData()['guideUrl'] }}</a>
                </p>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('The prompt never contains the protocol. The agent must read the public page and its script first, then authorize with the device flow, then verify the tool list.') }}
                </p>
            </div>
        @endif
    </x-filament::section>

    @if ($this->connectViewData()['adminPrompt'] !== null)
        <div class="cmf-connect-content">
            @include('cmf-agent::partials.connect-guide-style')
            <section class="card">
                <div class="card-head">
                    <h2>{{ __('Short prompt for your agent') }}</h2>
                    <button type="button" class="copy" data-copy="agent-admin-prompt" data-copied="{{ __('Copied') }}">{{ __('Copy') }}</button>
                </div>
                <pre id="agent-admin-prompt">{{ $this->connectViewData()['adminPrompt'] }}</pre>
                <p class="fallback" data-fallback hidden>{{ __('Copying from the browser is unavailable here; select the text above and copy it manually.') }}</p>
            </section>
        </div>
        @include('cmf-agent::partials.connect-guide-script')
    @endif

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
