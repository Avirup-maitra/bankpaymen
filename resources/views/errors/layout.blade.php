<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('code') — @yield('title') | Bridge &amp; Roof</title>
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}">
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;font-family:Inter,'Segoe UI',system-ui,-apple-system,Roboto,Arial,sans-serif;background:linear-gradient(160deg,#e0ecf7 0%,#cfe0f0 100%);color:#14283e}
        .err-card{width:100%;max-width:520px;background:#fff;border:1px solid #b8cde2;border-top:5px solid #16385c;border-radius:14px;padding:34px 32px 28px;text-align:center;box-shadow:0 16px 40px rgba(16,40,67,.1)}
        .err-logo{height:58px;width:auto;margin:0 auto 14px;display:block;object-fit:contain}
        .err-code{display:inline-block;padding:4px 12px;border-radius:999px;background:#dcebfa;color:#144982;font-size:12.5px;font-weight:800;letter-spacing:.06em;margin-bottom:10px}
        h1{margin:0 0 10px;font-size:24px;font-weight:800;color:#102a46;letter-spacing:-.02em}
        p{margin:0 0 22px;font-size:15px;line-height:1.58;color:#3b546e}
        .err-actions{display:flex;flex-wrap:wrap;gap:10px;justify-content:center}
        .btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 18px;border-radius:8px;font-size:14px;font-weight:700;text-decoration:none;border:1px solid #b8cbe0;background:#f2f6fb;color:#16385c;cursor:pointer;font-family:inherit;min-height:42px}
        .btn:hover{background:#e3edf8}
        .btn.primary{background:#1d5fa7;border-color:#1d5fa7;color:#fff}
        .btn.primary:hover{background:#164b85}
        .err-foot{margin-top:20px;padding-top:14px;border-top:1px solid #e2eaf3;font-size:12px;color:#546c84}
    </style>
</head>
<body>
    <main class="err-card">
        <img class="err-logo" src="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}" alt="Bridge & Roof Co. (India) Ltd.">
        <span class="err-code">ERROR @yield('code')</span>
        <h1>@yield('title')</h1>
        <p>@yield('message')</p>
        <div class="err-actions">
            @yield('actions')
        </div>
        <div class="err-foot">Bridge &amp; Roof Co. (India) Ltd. · Bank Payment &amp; Reconciliation Portal</div>
    </main>
</body>
</html>
