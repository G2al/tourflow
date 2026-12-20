{{-- PWA del pannello: installabile su Android/iOS/desktop, avvio scuro, niente zoom. --}}
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#09090B">
<meta name="color-scheme" content="dark light">
<meta name="application-name" content="Queen Travel">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Queen Travel">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="format-detection" content="telephone=no">
<link rel="manifest" href="{{ asset('admin.webmanifest') }}">
<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('pwa/favicon-32.png') }}">
<link rel="icon" type="image/png" sizes="16x16" href="{{ asset('pwa/favicon-16.png') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('pwa/apple-touch-icon.png') }}">
@foreach ([
    [1320, 2868, 3], [1206, 2622, 3], [1290, 2796, 3], [1179, 2556, 3], [1284, 2778, 3], [1170, 2532, 3],
    [1125, 2436, 3], [1242, 2688, 3], [828, 1792, 2], [1242, 2208, 3], [750, 1334, 2], [640, 1136, 2],
    [2048, 2732, 2], [2064, 2752, 2], [1668, 2388, 2], [1640, 2360, 2], [1668, 2224, 2], [1620, 2160, 2],
    [1536, 2048, 2], [1488, 2266, 2],
] as [$w, $h, $dpr])
<link rel="apple-touch-startup-image" media="screen and (device-width: {{ $w / $dpr }}px) and (device-height: {{ $h / $dpr }}px) and (-webkit-device-pixel-ratio: {{ $dpr }}) and (orientation: portrait)" href="{{ asset("pwa/splash/splash-{$w}x{$h}.png") }}">
@endforeach
<style>
    html { background-color: #09090B; -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
    html:not(.dark) { background-color: #fff; }
    html, body { touch-action: manipulation; overscroll-behavior-y: none; -webkit-tap-highlight-color: transparent; }
    /* Sotto i 16px iOS ingrandisce la pagina al focus dei campi. */
    @media (max-width: 1024px) { input, select, textarea { font-size: 16px !important; } }
    /* App installata: la barra di stato è trasparente, quindi barra in alto e menu
       lasciano lo spazio di orario, Dynamic Island e notch (fuori dall'app vale 0). */
    .fi-topbar { padding-top: env(safe-area-inset-top); min-height: calc(var(--topbar-height, 4rem) + env(safe-area-inset-top)); }
    .fi-sidebar-header { padding-top: env(safe-area-inset-top); height: auto; min-height: calc(var(--topbar-height, 4rem) + env(safe-area-inset-top)); }
    .fi-sidebar-nav { padding-bottom: calc(env(safe-area-inset-bottom) + 1rem); }
    .fi-simple-layout, .fi-main-ctn { padding-bottom: env(safe-area-inset-bottom); }
    .fi-topbar { padding-left: max(1rem, env(safe-area-inset-left)); padding-right: max(1rem, env(safe-area-inset-right)); }
    .fi-sidebar { padding-left: env(safe-area-inset-left); }
</style>
