<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
      x-data="{
          darkMode: localStorage.getItem('darkMode') !== null ? localStorage.getItem('darkMode') === 'true' : true,
          toggleTheme() {
              this.darkMode = !this.darkMode;
              localStorage.setItem('darkMode', this.darkMode);
              document.documentElement.classList.toggle('dark', this.darkMode);
          }
      }"
      x-init="if (darkMode) document.documentElement.classList.add('dark');"
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>Bridge &amp; Roof — Bank Payment &amp; BRS</title>
        <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}">

        <script>
            if (localStorage.getItem('darkMode') !== null ? localStorage.getItem('darkMode') === 'true' : true) {
                document.documentElement.classList.add('dark');
            }
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <link rel="stylesheet" href="{{ asset('css/payment-dashboard.css') }}?v={{ filemtime(public_path('css/payment-dashboard.css')) }}">
    </head>
    <body class="font-sans antialiased auth-body">
        <div class="auth-shell">
            <aside class="auth-hero" aria-label="Bridge & Roof Portal">
                <div class="auth-hero-orb auth-hero-orb-1" aria-hidden="true"></div>
                <div class="auth-hero-orb auth-hero-orb-2" aria-hidden="true"></div>
                <div class="auth-hero-inner auth-hero-minimal">
                    <a href="{{ url('/') }}" class="auth-logo-card" aria-label="Bridge & Roof Home">
                        <img src="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}" alt="Bridge & Roof Co. (India) Ltd.">
                    </a>

                    <div class="auth-hero-copy">
                        <h1>Bank Payment &amp;<br>Reconciliation Portal</h1>
                        <span class="auth-hero-rule" aria-hidden="true"></span>
                        <p class="auth-hero-sub">Bridge &amp; Roof Co. (India) Ltd.</p>
                    </div>

                    <div class="auth-hero-foot">
                        <span>A Government of India Enterprise</span>
                    </div>
                </div>
            </aside>

            <main class="auth-panel">
                <div class="auth-mobile-brand">
                    <img src="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}" alt="Bridge & Roof Co. (India) Ltd.">
                    <span>Bank Payment &amp; Reconciliation Portal</span>
                </div>

                <div class="auth-card">
                    {{ $slot }}
                </div>

                <p class="auth-legal">Authorized Personnel Only</p>
            </main>
        </div>
    </body>
</html>
