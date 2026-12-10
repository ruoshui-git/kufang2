<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-kufang-theme="jade">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <title>Kufang</title>
        @vite('resources/js/app.ts')
        <x-inertia::head />
    </head>
    <body>
        <x-inertia::app />
    </body>
</html>
