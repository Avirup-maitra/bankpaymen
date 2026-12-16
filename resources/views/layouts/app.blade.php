@php
    $uiPrefs = auth()->user()?->ui_preferences ?? [];
    $defaultTheme = in_array($uiPrefs['theme'] ?? null, ['light', 'dark'], true) ? $uiPrefs['theme'] : null;
    $defaultSidebarCollapsed = array_key_exists('sidebar_collapsed', $uiPrefs) ? (bool) $uiPrefs['sidebar_collapsed'] : null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
      x-data="{ 
          darkMode: localStorage.getItem('darkMode') !== null ? localStorage.getItem('darkMode') === 'true' : ({{ $defaultTheme === null ? 'window.matchMedia(\'(prefers-color-scheme: dark)\').matches' : ($defaultTheme === 'dark' ? 'true' : 'false') }}),
          toggleTheme() {
              this.darkMode = !this.darkMode;
              localStorage.setItem('darkMode', this.darkMode);
              if (this.darkMode) {
                  document.documentElement.classList.add('dark');
              } else {
                  document.documentElement.classList.remove('dark');
              }
          }
      }"
      x-init="$watch('darkMode', val => val ? document.documentElement.classList.add('dark') : document.documentElement.classList.remove('dark')); if(darkMode) document.documentElement.classList.add('dark');"
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>Bridge &amp; Roof — Bank Payment &amp; BRS</title>
        <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">

        <script>
            if (localStorage.getItem('darkMode') !== null ? localStorage.getItem('darkMode') === 'true' : ({{ $defaultTheme === null ? 'window.matchMedia(\'(prefers-color-scheme: dark)\').matches' : ($defaultTheme === 'dark' ? 'true' : 'false') }})) {
                document.documentElement.classList.add('dark');
            }
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <link rel="stylesheet" href="{{ asset('css/payment-dashboard.css') }}?v={{ filemtime(public_path('css/payment-dashboard.css')) }}">
        <style>
            button, a { transition: all .2s ease; }
            .bg-white, .dark\:bg-gray-800 { box-shadow: 0 4px 14px rgba(0,0,0,.06); }
        </style>
        @stack('styles')
    </head>
    <body class="font-sans antialiased text-gray-900 dark:text-gray-100">
        <div class="min-h-screen bg-gradient-to-br from-slate-50 to-indigo-50 dark:from-gray-900 dark:to-gray-950"
             x-data="{ collapsed: localStorage.getItem('sidebarCollapsed') !== null ? localStorage.getItem('sidebarCollapsed') === 'true' : {{ $defaultSidebarCollapsed === null ? 'false' : ($defaultSidebarCollapsed ? 'true' : 'false') }}, mobileNavOpen: false }"
             @keydown.escape.window="mobileNavOpen = false">
            @include('layouts.navigation')

            <div class="workspace-shell" :class="{'sidebar-collapsed':collapsed}">
            @include('layouts.sidebar')
            <div class="workspace-content">
            <!-- Page Heading -->
            @isset($header)
                <header class="bg-white dark:bg-gray-800 shadow">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            <!-- Page Content -->
            <main>
                {{ $slot }}
            </main>
            </div></div>
        </div>
    </body>
</html>
