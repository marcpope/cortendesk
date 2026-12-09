@php
    $rdVer = @filemtime(public_path('rdclient/app.js')) ?: time();
@endphp
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-rd-theme-pref="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $deviceName }} — Remote PC</title>
    <link rel="shortcut icon" href="/assets/images/cortendesk-sm.svg">
    <link rel="stylesheet" href="/assets/vendor/remixicon/remixicon.css">
    <link rel="stylesheet" href="/rdclient/app.css?v={{ $rdVer }}">
    <style>
        html, body { height: 100%; margin: 0; overflow: hidden; background: #000; }
        #rd-root { height: 100vh; height: 100dvh; }
        #cd-my-error { display: none; position: fixed; inset: 0; align-items: center; justify-content: center;
            color: #e8e8e8; font: 16px/1.5 system-ui, sans-serif; text-align: center; padding: 24px; }
        #cd-my-error.on { display: flex; }
        #cd-my-error img { display: block; margin: 0 auto 16px; }
        #cd-my-error a { color: #8fb4ff; }
    </style>
</head>
<body>
    <div id="cd-my-error" role="alert">
        <div>
            <img src="/rdclient/logo.png" alt="" width="48" height="48">
            <p id="cd-my-error-text">Could not start the remote session.</p>
            @if ($hasList)<p><a href="/my">Back to my PCs</a></p>@endif
        </div>
    </div>
    <div id="rd-root">
        <div id="rd-toolbar"></div>
        <div id="rd-viewport">
            <canvas id="rd-canvas"></canvas>
            <div id="rd-stats"></div>
            <div id="rd-overlay"></div>
        </div>
    </div>

    <script>
        (function () {
            var device = @json($device->rustdesk_id);
            var fail = function (message) {
                if (message) document.getElementById('cd-my-error-text').textContent = message;
                document.getElementById('rd-root').style.display = 'none';
                document.getElementById('cd-my-error').classList.add('on');
            };
            fetch('/my/start', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ device: device })
            }).then(function (r) {
                return r.json().catch(function () { return {}; }).then(function (body) {
                    return r.ok ? body : Promise.reject(body.error || '');
                });
            }).then(function (info) {
                var c = info.client;
                window.__RD__ = {
                    peerId: c.peerId,
                    serverKeyB64: c.serverKeyB64,
                    wsIdUrl: c.wsIdUrl,
                    wsRelayUrl: c.wsRelayUrl,
                    myId: c.myId,
                    myName: c.myName,
                    signalToken: c.signalToken || '',
                    webrtc: c.webrtc || null,
                    version: @json(config('cortendesk.api_version')),
                    messages: @json($messages),
                    workerUrl: '/rdclient/session.worker.js?v={{ $rdVer }}',
                    // Unattended: the worker asks /my/password for this
                    // device's h1 when the device sends its login challenge.
                    addressBook: { url: '/my/password', csrfToken: '', available: true, session: info.session },
                    // The self-service client never opens a terminal and asks
                    // the device to lock when the session ends.
                    policy: { terminal: false, lockAfterSessionEnd: true },
                    share: {
                        token: '',
                        session: info.session,
                        label: info.device_name,
                        deviceName: info.device_name,
                        expiresAt: info.expires_at,
                        pingSeconds: info.ping_seconds,
                        pingUrl: '/my/ping',
                        endUrl: '/my/end',
                        csrfToken: '',
                        selfService: true,
                        help: 'Your PC signs you in automatically. Press the arrow to connect again.',
                        refusedMessage: 'The PC did not accept the sign-in. Contact IT.',
                        endedMessage: 'This remote session has ended. Reload the page to connect again.'
                    }
                };
                document.title = info.device_name + ' — Remote PC';
                return import('/rdclient/app.js?v={{ $rdVer }}');
            }).catch(function (message) { fail(typeof message === 'string' ? message : ''); });
        })();
    </script>
</body>
</html>
