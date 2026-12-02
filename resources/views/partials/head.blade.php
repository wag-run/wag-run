<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

@if (config('broadcasting.default') === 'reverb' && auth()->check())
    <meta name="wag-reverb" content="{{ json_encode(['key' => config('broadcasting.connections.reverb.key'), 'path' => rtrim(config('broadcasting.connections.reverb.options.path'), '/'), 'port' => config('broadcasting.connections.reverb.browser_port') ? (int) config('broadcasting.connections.reverb.browser_port') : null]) }}" />
@endif

<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
