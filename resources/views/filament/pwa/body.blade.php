<script>
    // Niente zoom con pinch (iOS ignora user-scalable) né con doppio tocco.
    ['gesturestart', 'gesturechange', 'gestureend'].forEach((type) => document.addEventListener(type, (event) => event.preventDefault(), { passive: false }));
    document.addEventListener('touchmove', (event) => { if (event.touches.length > 1) event.preventDefault(); }, { passive: false });

    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => navigator.serviceWorker.register('{{ asset('admin-sw.js') }}', { scope: '/admin' }).catch(() => {}));
    }
</script>
