@php
    use Packstub\FilamentAgents\AgentsPlugin;
    use Packstub\Agents\Facades\Agents;
    use Packstub\FilamentAgents\Pages\Chat;
    use Packstub\Agents\Support\AgentModels;
    use Packstub\Agents\Support\PageContext;

    $show = auth()->check() && Agents::inPanel() && AgentModels::enabled();
    $plugin = AgentsPlugin::current();
    $url = Chat::getUrl(array_filter(['context' => PageContext::fromRequest()]));
    $slideOver = $plugin?->hasSlideOver() ?? false;
    $shortcut = $plugin?->getShortcutLabel();
    $hidden = request()->routeIs(...Agents::askButtonHiddenOn());
    $patterns = base64_encode(implode("\n", \Quansitech\Cmf\Agent\Support\TopbarAskButton::hiddenUrlPatterns()));
@endphp
@if ($show)
    {{-- The vendor button lives inside the persisted topbar region, so it goes
         stale after an SPA navigation. Hide it and render the reactive copy in
         the same slot, re-evaluating visibility on every livewire navigation. --}}
    <style>
        .fi-topbar .fi-ask-agent:not(.cmf-agent-ask) {
            display: none !important;
        }
    </style>
    <x-filament::button
        tag="a"
        :href="$url"
        :color="$plugin?->getAskButtonColor() ?? 'primary'"
        outlined
        size="sm"
        icon="heroicon-m-sparkles"
        class="fi-ask-agent cmf-agent-ask me-2"
        data-cmf-ask-patterns="{{ $patterns }}"
        x-cloak
        x-data="{ hidden: {{ $hidden ? 'true' : 'false' }}, sync() { const patterns = atob($el.dataset.cmfAskPatterns || '').split('\n').filter(Boolean); this.hidden = patterns.some((pattern) => new RegExp(pattern).test(window.location.pathname)); } }"
        x-init="sync()"
        x-on:livewire:navigated.window="sync()"
        x-show="! hidden"
        :x-on:click.prevent="$slideOver ? '$dispatch(\'open-agent-drawer\', { url: '.\Illuminate\Support\Js::from($url).' })' : null"
        :x-tooltip="$shortcut ? '{ content: '.\Illuminate\Support\Js::from(__('Shortcut: :keys', ['keys' => $shortcut])).', theme: $store.theme }' : null"
    >
        {{ Agents::name() }}
    </x-filament::button>
@endif
