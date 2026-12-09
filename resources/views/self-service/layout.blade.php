<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') — Remote PC</title>
    <link rel="shortcut icon" href="/assets/images/cortendesk-sm.svg">
    <link rel="stylesheet" href="/assets/vendor/remixicon/remixicon.css">
    <style>
        :root { color-scheme: dark; }
        * { box-sizing: border-box; }
        html, body { margin: 0; min-height: 100%; background: #111418; color: #e8e8e8;
            font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .ss-wrap { max-width: 640px; margin: 0 auto; padding: 32px 16px; }
        .ss-brand { display: flex; align-items: center; gap: 10px; margin-bottom: 24px; color: #aab; font-size: 14px; }
        .ss-brand img { width: 28px; height: 28px; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        .ss-sub { color: #9aa3ad; margin: 0 0 24px; font-size: 14px; word-break: break-all; }
        .ss-card { display: flex; align-items: center; gap: 14px; padding: 16px; margin-bottom: 12px; min-height: 64px;
            background: #1b2027; border: 1px solid #2a313a; border-radius: 10px; color: inherit; text-decoration: none; }
        a.ss-card:hover, a.ss-card:focus-visible { border-color: #4b7bec; outline: none; }
        .ss-card > i { font-size: 28px; color: #8fa3bf; }
        .ss-card .ss-name { font-weight: 600; }
        .ss-card .ss-meta { color: #9aa3ad; font-size: 13px; }
        .ss-card .ss-go { margin-left: auto; font-size: 22px; color: #8fa3bf; }
        .ss-badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; margin-left: 6px; }
        .ss-on { background: #12361f; color: #5fd08a; }
        .ss-off { background: #2a2d33; color: #9aa3ad; }
        .ss-busy { background: #3a2a12; color: #f0b45a; }
        div.ss-card { opacity: .75; }
        .ss-msg { text-align: center; padding-top: 12vh; }
        .ss-msg > i { font-size: 48px; color: #8fa3bf; }
        .ss-foot { color: #6f7884; font-size: 12px; margin-top: 32px; }
    </style>
    @stack('head')
</head>
<body>
@yield('body')
</body>
</html>
