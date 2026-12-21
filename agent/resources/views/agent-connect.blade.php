<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('Agent connection guide') }}</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        .page { max-width: 760px; margin: 40px auto; padding: 0 16px 48px; }
    </style>
</head>
<body>
    <main class="page">
        @include('cmf-agent::connect-guide', [
            'enabled' => $enabled,
            'tenantScoped' => $tenantScoped,
            'mcpUrl' => $mcpUrl,
            'command' => $command,
            'prompt' => $prompt,
            'adminPrompt' => $adminPrompt,
            'baseUrl' => $baseUrl,
            'guideUrl' => $guideUrl,
            'scriptUrl' => $scriptUrl,
            'deviceAuthorizationUrl' => $deviceAuthorizationUrl,
            'verificationUrl' => $verificationUrl,
            'tokenUrl' => $tokenUrl,
        ])
    </main>
</body>
</html>
