<?php // Shared <head> extras: app install metadata and the light/dark theme. Include right after the Bootstrap CSS. ?>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" href="favicon.ico" sizes="16x16 32x32 48x48">
    <link rel="icon" type="image/png" href="favicon-32.png" sizes="32x32">
    <link rel="apple-touch-icon" href="icon-180.png">
    <meta name="theme-color" content="#212529">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <!-- Home-screen app on iPhone: draw the page under the status bar (navbar pads itself below) instead of a light bar fading over it -->
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Golf Tracker">
    <script>
        // Apply the saved theme before the page paints, so there's no light flash in dark mode
        (function () {
            var theme = 'light';
            try { theme = localStorage.getItem('golf-theme') || 'light'; } catch (e) {}
            document.documentElement.setAttribute('data-bs-theme', theme);
        })();
        // Install the service worker that keeps the offline scoring page on the phone (HTTPS only)
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('sw.js').catch(function () {});
        }
    </script>
    <style>
        .albatross { color: #664d03; }

        /* Safe areas (viewport-fit=cover): all zero in a normal browser tab.
           Dark behind the status bar and when pulling down past the top of the page */
        html { background-color: #212529; }
        .navbar { padding-top: calc(0.5rem + env(safe-area-inset-top)); }
        body { padding-left: env(safe-area-inset-left); padding-right: env(safe-area-inset-right); min-height: 100vh; }
        /* Keep the Save/Next bar above the iPhone home indicator */
        .sticky-bottom { padding-bottom: calc(1rem + env(safe-area-inset-bottom)) !important; }
    </style>
