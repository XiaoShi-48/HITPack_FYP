<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>HITPack Assistant</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    @vite(['resources/css/app.css'])

    <style>
        /* Transparent shell so only the bubble/window are visible inside the host page's iframe. */
        html, body {
            margin: 0;
            padding: 0;
            background: transparent !important;
            overflow: hidden;
        }
    </style>
</head>
<body>
    @include('components.chat-widget')

    <script>
        // The shared chat-widget component calls openLoginModal() for the "Log in" quick reply,
        // which only exists on the full site layout, not here. Open the real login page in a new
        // tab instead of trying to embed the modal — third-party cookies are increasingly blocked
        // inside a cross-origin iframe, so logging in on this domain directly is the reliable path.
        function openLoginModal() {
            window.open('/login', '_blank');
        }

        // Tells the parent page (via the loader script) to resize the iframe to fit the open
        // window, or shrink back to just the bubble when closed — an iframe can't visually grow
        // past its own box, so the host page has to resize the element itself.
        function notifyParent(open) {
            window.parent.postMessage({ hitpackWidget: true, open: open }, '*');
        }

        document.getElementById('chatToggle').addEventListener('click', function () {
            setTimeout(function () {
                notifyParent(document.getElementById('chatWindow').classList.contains('open'));
            }, 0);
        });

        document.getElementById('chatClose').addEventListener('click', function () {
            notifyParent(false);
        });
    </script>
</body>
</html>
