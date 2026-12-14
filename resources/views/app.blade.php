<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app(\App\Platform\Localization\LanguagePacks::class)->projection(app()->getLocale())['direction'] }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = @json($appearance ?? 'system');

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        <meta name="application-name" content="{{ $installationBrand['name'] }}">
        <meta name="description" content="{{ $installationBrand['description'] }}">
        <meta name="robots" content="noindex,nofollow,noarchive">
        <meta property="og:site_name" content="{{ $installationBrand['name'] }}">
        <meta property="og:title" content="{{ $installationBrand['name'] }}">
        <meta property="og:description" content="{{ $installationBrand['description'] }}">
        <link rel="icon" href="{{ $installationBrand['favicon_url'] }}" type="{{ $installationBrand['favicon_type'] }}">


        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @if($installationBrand['css'])<style id="installation-brand-tokens">{!! $installationBrand['css'] !!}</style>@endif
        <x-inertia::head>
            <title>{{ $installationBrand['name'] }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
        @isset($whatsappContent)
            <template id="whatsapp-content">{!! $whatsappContent !!}</template>
        @endisset
    </body>
</html>
