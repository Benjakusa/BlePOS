document.addEventListener('DOMContentLoaded', () => {
    const loader = document.querySelector('.lake-loader');
    const body = document.body;
    if (!loader || !body.classList.contains('login-intro')) return;

    const finish = () => {
        if (body.classList.contains('intro-done')) return;
        body.classList.add('intro-done');
        try { sessionStorage.setItem('lakeIntroPlayed', '1'); } catch (_) {}
        window.setTimeout(() => loader.remove(), 350);
    };

    let alreadyPlayed = false;
    try {
        if (loader.dataset.resetStorage === '1') sessionStorage.removeItem('lakeIntroPlayed');
        alreadyPlayed = sessionStorage.getItem('lakeIntroPlayed') === '1';
    } catch (_) {}
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || alreadyPlayed) {
        finish();
        return;
    }

    const timer = window.setTimeout(finish, 10000);
    const skip = () => {
        window.clearTimeout(timer);
        finish();
    };
    loader.querySelector('.lake-skip')?.addEventListener('click', skip, { once: true });
    document.addEventListener('keydown', skip, { once: true });
    window.addEventListener('pointerdown', skip, { once: true, passive: true });
    window.addEventListener('scroll', skip, { once: true, passive: true });
});
