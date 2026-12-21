<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('Confirm CMF device access') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; background: #f3f4f6; color: #111827; }
        .card { max-width: 520px; margin: 56px auto; padding: 28px; background: white; border-radius: 10px; }
        code { font-size: 22px; letter-spacing: .08em; background: #eef2ff; padding: 8px 12px; border-radius: 6px; display: inline-block; }
        button { padding: 10px 18px; border-radius: 6px; cursor: pointer; margin-right: 8px; }
        .approve { background: #2563eb; color: white; border: 0; }
        .notice { color: #4b5563; line-height: 1.6; }
        .error { color: #b91c1c; }
    </style>
</head>
<body>
<main class="card">
    <h1>{{ __('Confirm CMF device access') }}</h1>
    @if (! $found)
        <p class="error">{{ __('This confirmation code was not found. Ask the script to start again.') }}</p>
    @elseif ($expired || $denied)
        <p class="error">{{ $denied ? __('This request was denied. You can close this page.') : __('This confirmation code expired. Ask the script to start again.') }}</p>
    @elseif ($approved)
        <p>{{ __('Approved. Return to your terminal; the script will finish automatically.') }}</p>
    @else
        <p>{{ __(':client asks to access CMF as you.', ['client' => $clientName]) }}</p>
        <p class="notice">{{ __('Confirm that this code matches the one shown by your script. Approving lets that client use CMF tools with your current role. No password or token is needed here.') }}</p>
        <p><code>{{ $userCode }}</code></p>
        <form method="POST" action="{{ route('cmf-agent.oauth.device.submit') }}">
            @csrf
            <input type="hidden" name="user_code" value="{{ $userCode }}">
            <button class="approve" name="decision" value="approve" type="submit">{{ __('Approve') }}</button>
            <button name="decision" value="deny" type="submit">{{ __('Deny') }}</button>
        </form>
    @endif
    @if ($errors->any())
        <p class="error">{{ $errors->first() }}</p>
    @endif
</main>
</body>
</html>
