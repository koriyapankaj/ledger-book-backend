<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · Ledger Book</title>
    <style>
        :root { --bg: #f5f5f5; --card: #fff; --text: #171717; --muted: #6b6b6b; --line: #e0e0e0; --main: #171717; --on-main: #fafafa; --bad: #b91c1c; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0a0a0a; --card: #141414; --text: #fafafa; --muted: #a3a3a3; --line: #2e2e2e; --main: #fafafa; --on-main: #171717; --bad: #f87171; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--text); font: 16px/1.5 system-ui, sans-serif; }
        main { width: 100%; max-width: 400px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 24px; }
        .brand { margin: 0 0 16px; font-weight: 700; color: var(--muted); }
        h1 { margin: 0 0 8px; font-size: 22px; line-height: 1.3; }
        p { margin: 0 0 16px; }
        ul { margin: 0 0 16px; padding-left: 20px; }
        .muted { color: var(--muted); font-size: 14px; }
        .error { color: var(--bad); font-size: 14px; }
        label { display: block; margin: 0 0 6px; font-size: 14px; font-weight: 600; }
        input { width: 100%; margin: 0 0 16px; padding: 10px 12px; font: inherit; color: inherit; background: transparent; border: 1px solid var(--line); border-radius: 8px; }
        button { width: 100%; min-height: 44px; padding: 10px 16px; font: inherit; font-weight: 600; cursor: pointer; border-radius: 8px; border: 1px solid var(--line); background: transparent; color: inherit; }
        button.main { background: var(--main); border-color: var(--main); color: var(--on-main); }
        button.link { width: auto; min-height: 0; padding: 0; border: 0; font-weight: 400; font-size: 14px; color: var(--muted); text-decoration: underline; }
        :focus-visible { outline: 2px solid #3b82f6; outline-offset: 2px; }
        .row { display: flex; gap: 12px; margin-bottom: 16px; }
        .row form { flex: 1; }
        .or { text-align: center; margin: 16px 0; }
        #google { display: flex; justify-content: center; min-height: 44px; }
    </style>
</head>
<body>
<main>
    <p class="brand">Ledger Book</p>
    @yield('content')
</main>
</body>
</html>
