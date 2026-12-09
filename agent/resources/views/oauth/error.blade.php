<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Authorization error') }}</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        .card { max-width: 480px; margin: 64px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 28px; }
        h1 { font-size: 18px; margin: 0 0 8px; }
        code { background: #f3f4f6; padding: 1px 6px; border-radius: 4px; font-size: 13px; }
        p { color: #374151; font-size: 14px; }
    </style>
</head>
<body>
    <div class="card">
        <h1>{{ __('Authorization error') }}</h1>
        <p><code>{{ $error }}</code></p>
        <p>{{ $description }}</p>
    </div>
</body>
</html>
