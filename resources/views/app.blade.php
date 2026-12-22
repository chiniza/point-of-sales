<!DOCTYPE html>
@php
    $appearance = data_get($page ?? [], 'props.appearance', []);
    $appearanceTheme = ($appearance['theme'] ?? 'classic') === 'modern' ? 'modern' : 'classic';
    $appearanceMode = in_array($appearance['mode'] ?? null, ['light', 'dark', 'system'], true) ? $appearance['mode'] : 'system';
    $appearanceColor = in_array($appearance['color'] ?? null, ['indigo', 'emerald', 'rose', 'amber'], true) ? $appearance['color'] : 'indigo';
    $appearanceFont = in_array($appearance['font'] ?? null, ['inter', 'jakarta', 'system'], true) ? $appearance['font'] : 'inter';
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    @php
        $hasSettings = \Illuminate\Support\Facades\Schema::hasTable('settings');
        $brandName = ($hasSettings ? \App\Models\Setting::get('brand_app_name') : null) ?: config('app.name', 'Tienda');
        $brandColor = $hasSettings ? \App\Models\Setting::get('brand_primary_color', '#0053E2') : '#0053E2';
        $brandFavicon = $hasSettings ? (\App\Models\Setting::get('brand_icon') ?: \App\Models\Setting::get('brand_favicon')) : null;
    @endphp
    <meta name="theme-color" content="{{ $brandColor }}">
    <script>
        (function () {
            var root = document.documentElement;
            root.dataset.appearanceTheme = @json($appearanceTheme);
            root.dataset.appearanceAccount = @json((bool) data_get($page ?? [], 'props.auth.user'));
            root.dataset.appearanceAccountTheme = @json($appearance['theme'] ?? 'classic');
            root.dataset.appearanceMode = @json($appearanceMode);
            root.dataset.appearanceColor = @json($appearanceColor);
            root.dataset.appearanceFont = @json($appearanceFont);
            root.dataset.appearanceDensity = @json($appearance['density'] ?? 'comfortable');
            root.classList.toggle('modern-theme-tokens', @json($appearanceTheme === 'modern'));
            root.dataset.mMode = @json($appearanceMode);
            root.dataset.color = @json($appearanceColor);
            root.dataset.font = @json($appearanceFont);
        })();
    </script>
    <meta name="robots" content="noindex, nofollow">

    @if ($brandFavicon)
        <link rel="icon" href="{{ asset('storage/'.ltrim($brandFavicon, '/')) }}">
    @endif

    <title data-inertia>{{ $brandName }}</title>

    <!-- Fonts - Preconnect for performance -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <!-- Scripts -->
    @routes
    @viteReactRefresh
    @vite('resources/js/app.tsx')
    @inertiaHead
    <style>
        body.dark {
            background-color: rgb(2 6 23);
        }

        body.light {
            background-color: rgb(248 250 252);
        }

        html[data-appearance-theme="modern"][data-appearance-mode="dark"] {
            background-color: #0b1020;
            color-scheme: dark;
        }

        html[data-appearance-theme="modern"][data-appearance-mode="light"] {
            background-color: #f4f6fb;
            color-scheme: light;
        }

        @media (prefers-color-scheme: dark) {
            html[data-appearance-theme="modern"][data-appearance-mode="system"] {
                background-color: #0b1020;
                color-scheme: dark;
            }
        }
    </style>
</head>

<body class="font-sans antialiased bg-slate-50 transition-colors duration-200">
    <script>
        (function setInitialTheme() {
            // Mode preferensi akun menentukan dark/light klasik sebelum React mount;
            // localStorage hanya fallback saat mode "system" tanpa preferensi sistem.
            const mode = document.documentElement.dataset.appearanceMode || 'system';
            const systemDark = window.matchMedia
                && window.matchMedia('(prefers-color-scheme: dark)').matches;

            let darkMode;

            if (mode === 'light') {
                darkMode = false;
            } else if (mode === 'dark') {
                darkMode = true;
            } else {
                const stored = localStorage.getItem('darkMode');
                darkMode = document.documentElement.dataset.appearanceAccount === 'true' || stored === null
                    ? systemDark
                    : stored === 'true';
            }

            if (darkMode) {
                document.body.classList.add('dark');
                document.body.classList.remove('light');
            } else {
                document.body.classList.add('light');
                document.body.classList.remove('dark');
            }
        })();
    </script>
    @inertia
</body>

</html>
