<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Authorize :client', ['client' => $clientName]) }}</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        .card { max-width: 560px; margin: 48px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.06); overflow: hidden; }
        .head { padding: 24px 24px 8px; }
        .head h1 { font-size: 18px; margin: 0 0 6px; }
        .head p { margin: 0; color: #4b5563; font-size: 14px; }
        .body { padding: 8px 24px 24px; }
        .group { margin: 18px 0; }
        .group h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; margin: 0 0 8px; }
        label.tool { display: flex; gap: 10px; align-items: flex-start; padding: 8px 10px; border: 1px solid #e5e7eb; border-radius: 8px; margin-bottom: 8px; cursor: pointer; }
        label.tool input { margin-top: 3px; }
        .tool .meta { font-size: 13px; }
        .tool .meta strong { display: block; font-weight: 600; }
        .tool .meta span { color: #6b7280; }
        .muted { color: #6b7280; font-size: 13px; }
        .actions { display: flex; gap: 12px; justify-content: flex-end; margin-top: 22px; }
        button { font-size: 14px; padding: 9px 18px; border-radius: 8px; border: 1px solid transparent; cursor: pointer; }
        .approve { background: #2563eb; color: #fff; }
        .deny { background: #fff; color: #374151; border-color: #d1d5db; }
        .badge { display: inline-block; font-size: 12px; background: #eef2ff; color: #4338ca; border-radius: 999px; padding: 2px 10px; margin-left: 6px; }
        fieldset:disabled label.tool { opacity: .5; }
        label.all { border-style: dashed; }
    </style>
</head>
<body>
    <div class="card">
        <div class="head">
            <h1>
                {{ __('Authorize :client', ['client' => $clientName]) }}
                @if ($isFirstParty)
                    <span class="badge">{{ __('Verified app') }}</span>
                @endif
            </h1>
            <p>{{ __(':client wants to access your account via :host.', ['client' => $clientName, 'host' => $redirectHost]) }}</p>
        </div>
        <div class="body">
            @php
                // 只翻译展示：提交的 scope / decision / allow_all / tools 一律用原值。
                $scopeLabels = [
                    'read' => __('read scope'),
                    'write' => __('write scope'),
                    'offline_access' => __('offline access scope'),
                ];
            @endphp
            <p class="muted">
                {{ __('Requested scopes') }}:
                {{ implode(', ', array_map(static fn (string $scope): string => $scopeLabels[$scope] ?? $scope, $scopes)) }}
            </p>

            <form method="POST" action="{{ $action }}">
                @csrf
                <input type="hidden" name="client_id" value="{{ $clientId }}">
                <input type="hidden" name="redirect_uri" value="{{ $redirectUri }}">
                <input type="hidden" name="response_type" value="code">
                <input type="hidden" name="code_challenge" value="{{ $codeChallenge }}">
                <input type="hidden" name="code_challenge_method" value="{{ $codeChallengeMethod }}">
                <input type="hidden" name="scope" value="{{ $scopeString }}">
                @if (! empty($state))
                    <input type="hidden" name="state" value="{{ $state }}">
                @endif

                @if (! empty($readTools))
                    <div class="group">
                        <h2>{{ __('Read-only tools this client may use') }}</h2>
                        @unless ($wantsRead)
                            <p class="muted">{{ __('Read access was not requested, so read-only tools cannot be granted for this client.') }}</p>
                        @endunless
                        <fieldset @unless ($wantsRead) disabled @endunless style="border:0;padding:0;margin:0;">
                            @foreach ($readTools as $name => $meta)
                                <label class="tool">
                                    <input type="checkbox" name="tools[]" value="{{ $name }}" @checked($wantsRead)>
                                    <span class="meta">
                                        <strong>{{ $meta['title'] }}</strong>
                                        <span>{{ $meta['description'] }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </fieldset>
                    </div>
                @endif

                @if (! empty($writeTools))
                    <div class="group">
                        <h2>{{ __('Write tools') }}</h2>
                        @unless ($wantsWrite)
                            <p class="muted">{{ __('Write access was not requested, so write tools cannot be granted for this client.') }}</p>
                        @endunless
                        <fieldset @unless ($wantsWrite) disabled @endunless style="border:0;padding:0;margin:0;">
                            @foreach ($writeTools as $name => $meta)
                                {{-- Write tools are never pre-selected: the person must opt in explicitly. --}}
                                <label class="tool">
                                    <input type="checkbox" name="tools[]" value="{{ $name }}">
                                    <span class="meta">
                                        <strong>{{ $meta['title'] }}</strong>
                                        <span>{{ $meta['description'] }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </fieldset>
                    </div>
                @endif

                <div class="group">
                    <label class="tool all">
                        <input type="checkbox" name="allow_all" value="1">
                        <span class="meta">
                            @if ($wantsRead && ! $wantsWrite)
                                <strong>{{ __('Allow every read-only tool my role permits') }}</strong>
                            @elseif (! $wantsRead && $wantsWrite)
                                <strong>{{ __('Allow every write tool my role permits') }}</strong>
                            @else
                                <strong>{{ __('Allow every tool my role permits') }}</strong>
                            @endif
                            <span>{{ __('When checked, this client may use every tool your role allows within the scopes above, including ones added later.') }}</span>
                        </span>
                    </label>
                </div>

                <p class="muted">{{ __('The client only receives the tools you tick here, or every tool your role permits if you choose that above. You can revoke access at any time.') }}</p>

                <div class="actions">
                    <button class="deny" type="submit" name="decision" value="deny">{{ __('Deny') }}</button>
                    <button class="approve" type="submit" name="decision" value="approve">{{ __('Authorize') }}</button>
                </div>
            </form>
        </div>
    </div>
</body>
</html>
