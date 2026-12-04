<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $site['app_name'] }}</title>
    <link rel="icon" href="{{ $site['favicon_url'] ?? asset('favicon.ico') }}">
    <script @if ($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ $cspNonce }}" @endif>window.__SITE__ = {{ \Illuminate\Support\Js::from($site) }};</script>
    @vite(['resources/js/app.js'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
