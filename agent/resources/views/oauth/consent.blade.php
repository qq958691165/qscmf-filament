<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Authorize :client', ['client' => $clientName]) }}</title>
    <style>
        :root { color-scheme: light dark; }
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        .card { width: min(560px, calc(100% - 32px)); margin: 48px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.06); overflow: hidden; }
        .head { padding: 24px 24px 10px; }
        .head h1 { font-size: 19px; line-height: 1.35; margin: 0 0 7px; overflow-wrap: anywhere; }
        .head p { margin: 0; color: #4b5563; font-size: 14px; line-height: 1.5; }
        .body { padding: 12px 24px 24px; }
        .section { margin-top: 18px; padding-top: 18px; border-top: 1px solid #e5e7eb; }
        .section h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; margin: 0 0 10px; }
        .account { display: flex; gap: 12px; align-items: center; min-width: 0; }
        .avatar { display: grid; place-items: center; flex: 0 0 40px; width: 40px; height: 40px; border-radius: 50%; background: #e0e7ff; color: #3730a3; font-weight: 700; }
        .identity { min-width: 0; }
        .identity strong { display: block; font-size: 15px; overflow-wrap: anywhere; }
        .identity span { display: block; margin-top: 2px; color: #6b7280; font-size: 13px; overflow-wrap: anywhere; }
        .scope { display: flex; gap: 12px; align-items: flex-start; padding: 10px 0; }
        .scope + .scope { border-top: 1px solid #f3f4f6; }
        .scope-icon { display: grid; place-items: center; flex: 0 0 26px; width: 26px; height: 26px; border-radius: 6px; background: #ecfdf5; color: #047857; font-size: 13px; font-weight: 700; }
        .scope.write .scope-icon { background: #fff7ed; color: #c2410c; }
        .scope.offline .scope-icon { background: #eff6ff; color: #1d4ed8; }
        .scope strong { display: block; font-size: 14px; }
        .scope p { margin: 3px 0 0; color: #6b7280; font-size: 13px; line-height: 1.45; }
        .scope.off { opacity: .55; }
        .notice { margin: 18px 0 0; padding: 12px 14px; border-radius: 8px; background: #f9fafb; color: #4b5563; font-size: 13px; line-height: 1.5; }
        .actions { display: flex; flex-direction: row-reverse; gap: 10px; margin-top: 22px; }
        button { min-height: 40px; font-size: 14px; padding: 9px 18px; border-radius: 8px; border: 1px solid transparent; cursor: pointer; }
        .approve { background: #2563eb; color: #fff; }
        .approve:hover { background: #1d4ed8; }
        .deny { background: #fff; color: #374151; border-color: #d1d5db; }
        .deny:hover { background: #f9fafb; }
        .badge { display: inline-block; font-size: 12px; background: #eef2ff; color: #4338ca; border-radius: 999px; padding: 2px 10px; margin-left: 6px; vertical-align: middle; }
        @media (prefers-color-scheme: dark) {
            body { background: #111827; color: #f9fafb; }
            .card { background: #1f2937; border-color: #374151; }
            .head p, .section h2, .identity span, .scope p, .notice { color: #9ca3af; }
            .section, .scope + .scope { border-color: #374151; }
            .avatar { background: #312e81; color: #c7d2fe; }
            .scope-icon { background: #064e3b; color: #a7f3d0; }
            .scope.write .scope-icon { background: #7c2d12; color: #fed7aa; }
            .scope.offline .scope-icon { background: #172554; color: #bfdbfe; }
            .notice { background: #111827; }
            .deny { background: transparent; color: #e5e7eb; border-color: #4b5563; }
            .deny:hover { background: #374151; }
        }
        @media (max-width: 480px) {
            .card { width: 100%; margin: 0; min-height: 100vh; border: 0; border-radius: 0; }
            .head { padding-top: 28px; }
            .actions { flex-direction: column; }
            button { width: 100%; }
        }
    </style>
</head>
<body>
    <main class="card">
        <header class="head">
            <h1>
                {{ __('Authorize :client', ['client' => $clientName]) }}
                @if ($isFirstParty)
                    <span class="badge">{{ __('Verified app') }}</span>
                @endif
            </h1>
            <p>{{ __(':client wants to access your account via :host.', ['client' => $clientName, 'host' => $redirectHost]) }}</p>
        </header>

        <div class="body">
            <section class="section" aria-labelledby="account-heading">
                <h2 id="account-heading">{{ __('Current account') }}</h2>
                <div class="account">
                    <div class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($accountName, 0, 1)) }}</div>
                    <div class="identity">
                        <strong>{{ $accountName }}</strong>
                        @if ($accountEmail !== null)
                            <span>{{ $accountEmail }}</span>
                        @endif
                    </div>
                </div>
            </section>

            <section class="section" aria-labelledby="scope-heading">
                <h2 id="scope-heading">{{ __('Requested access') }}</h2>
                <div @class(['scope', 'off' => ! $wantsRead])>
                    <span class="scope-icon" aria-hidden="true">R</span>
                    <div>
                        <strong>{{ __('Read access') }}</strong>
                        <p>{{ $wantsRead ? __('This client can use read-only tools your role allows.') : __('Read access was not requested.') }}</p>
                    </div>
                </div>
                <div @class(['scope', 'write', 'off' => ! $wantsWrite])>
                    <span class="scope-icon" aria-hidden="true">W</span>
                    <div>
                        <strong>{{ __('Write access') }}</strong>
                        <p>
                            @if ($wantsWrite)
                                {{ __('Write access lets this client use write tools your role allows. It cannot use read-only tools unless read access is also requested.') }}
                            @else
                                {{ __('Write access was not requested.') }}
                            @endif
                        </p>
                    </div>
                </div>
                @if ($willIssueRefreshToken)
                    <div class="scope offline">
                        <span class="scope-icon" aria-hidden="true">O</span>
                        <div>
                            <strong>{{ __('Offline access') }}</strong>
                            <p>{{ __('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => $refreshTokenTtlDays]) }}</p>
                        </div>
                    </div>
                @endif
            </section>

            <form method="POST" action="{{ $action }}">
                @csrf
                <input type="hidden" name="consent_nonce" value="{{ $consentNonce }}">
                <input type="hidden" name="client_id" value="{{ $clientId }}">
                <input type="hidden" name="redirect_uri" value="{{ $redirectUri }}">
                <input type="hidden" name="response_type" value="code">
                <input type="hidden" name="code_challenge" value="{{ $codeChallenge }}">
                <input type="hidden" name="code_challenge_method" value="{{ $codeChallengeMethod }}">
                <input type="hidden" name="scope" value="{{ $scopeString }}">
                @if ($state !== null)
                    <input type="hidden" name="state" value="{{ $state }}">
                @endif

                <p class="notice">
                    {{ __('Permissions match your current account role and are limited by this read/write request.') }}
                    {{ __('Confirmation snapshots every tool your current role allows within these scopes; later role reductions still apply, and newly allowed tools require a new authorization.') }}
                </p>

                <div class="actions">
                    <button class="approve" type="submit" name="decision" value="approve">{{ __('Authorize') }}</button>
                    <button class="deny" type="submit" name="decision" value="deny">{{ __('Deny') }}</button>
                </div>
            </form>
        </div>
    </main>
</body>
</html>
