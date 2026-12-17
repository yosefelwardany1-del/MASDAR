{{-- S5 1.5, 1.8 and the meeting (computer, Android, iOS): the system installs on a phone's home
     screen. The service worker keeps only the offline page (public/sw.js). --}}
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="#1f3b5c">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="MASDAR">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="apple-touch-icon" href="/images/icons/apple-touch-icon.png">
<link rel="icon" type="image/png" sizes="192x192" href="/images/icons/icon-192.png">
<script>if ('serviceWorker' in navigator) { window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {})); }</script>
