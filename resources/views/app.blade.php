<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'CA-POS') }}</title>
        <meta name="description" content="Offline-ready point-of-sale and inventory for Philippine MSMEs, from stores and cafes to eateries, pharmacies, salons, and bulk goods shops.">
        <meta property="og:site_name" content="CA-POS">
        <meta property="og:type" content="website">
        <meta property="og:image" content="{{ asset('images/social-preview.svg') }}">
        <meta name="twitter:card" content="summary_large_image">
        <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
        <link rel="canonical" href="{{ url()->current() }}">

        @routes
        @vite(['resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @guest
            <div
                role="status"
                style="box-sizing: border-box; width: 100%; padding: 10px 16px; border-bottom: 1px solid #f59e0b; background: #fef3c7; color: #78350f; text-align: center; font-size: 14px; line-height: 1.5; overflow-wrap: anywhere;"
            >
                Notice: Candera POS is not yet officially launched. This is a preview/demo site only — accounts and data entered here may be reset anytime.
            </div>
        @endguest
        @inertia
    </body>
</html>
