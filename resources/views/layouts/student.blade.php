<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    @yield('head')
    <title>@yield('title', 'Ikhtibar') · Sekolah Dai</title>
    @vite(['resources/css/exam.css', 'resources/js/exam.js'])
</head>
<body>
    @yield('body')
</body>
</html>
