/**
 * CINEMA BOOKING - Hero Showcase Slider Controller (Pure Vanilla JavaScript)
 * Simple, readable, accessible carousel supporting:
 * - Autoplay with hover & tab-visibility pause
 * - Manual prev/next arrows & gold dot indicators
 * - Mobile touch swipe & keyboard arrow keys
 * - Respects prefers-reduced-motion
 */

document.addEventListener('DOMContentLoaded', () => {
    const slider = document.getElementById('heroShowcaseSlider');
    if (!slider) return;

    const slides = Array.from(slider.querySelectorAll('.hero-slide'));
    if (slides.length === 0) return;

    const dots = Array.from(slider.querySelectorAll('.hero-dot'));
    const prevBtn = slider.querySelector('.hero-nav-prev');
    const nextBtn = slider.querySelector('.hero-nav-next');
    const counterActive = slider.querySelector('.hero-slide-counter .active-num');

    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const INTERVAL_MS = 6500;

    let currentIndex = 0;
    let autoplayTimer = null;
    let isHovering = false;
    let touchStartX = 0;
    let touchStartY = 0;

    function goToSlide(newIndex) {
        if (slides.length <= 1) return;

        const targetIndex = (newIndex + slides.length) % slides.length;
        if (targetIndex === currentIndex) return;

        slides[currentIndex].classList.remove('is-active');
        if (dots[currentIndex]) dots[currentIndex].classList.remove('is-active');

        currentIndex = targetIndex;

        slides[currentIndex].classList.add('is-active');
        if (dots[currentIndex]) dots[currentIndex].classList.add('is-active');

        if (counterActive) {
            counterActive.textContent = String(currentIndex + 1).padStart(2, '0');
        }
    }

    function nextSlide() { goToSlide(currentIndex + 1); }
    function prevSlide() { goToSlide(currentIndex - 1); }

    function startAutoplay() {
        stopAutoplay();
        if (prefersReducedMotion || slides.length <= 1 || document.hidden || isHovering) return;
        autoplayTimer = setInterval(nextSlide, INTERVAL_MS);
    }

    function stopAutoplay() {
        if (autoplayTimer) {
            clearInterval(autoplayTimer);
            autoplayTimer = null;
        }
    }

    if (nextBtn) nextBtn.addEventListener('click', () => { nextSlide(); startAutoplay(); });
    if (prevBtn) prevBtn.addEventListener('click', () => { prevSlide(); startAutoplay(); });

    dots.forEach((dot, idx) => {
        dot.addEventListener('click', () => {
            goToSlide(idx);
            startAutoplay();
        });
    });

    slider.addEventListener('mouseenter', () => { isHovering = true; stopAutoplay(); });
    slider.addEventListener('mouseleave', () => { isHovering = false; startAutoplay(); });

    slider.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowRight') { e.preventDefault(); nextSlide(); startAutoplay(); }
        else if (e.key === 'ArrowLeft') { e.preventDefault(); prevSlide(); startAutoplay(); }
    });

    slider.addEventListener('touchstart', (e) => {
        if (!e.changedTouches || !e.changedTouches.length) return;
        touchStartX = e.changedTouches[0].screenX;
        touchStartY = e.changedTouches[0].screenY;
        stopAutoplay();
    }, { passive: true });

    slider.addEventListener('touchend', (e) => {
        if (!e.changedTouches || !e.changedTouches.length) return;
        const deltaX = e.changedTouches[0].screenX - touchStartX;
        const deltaY = e.changedTouches[0].screenY - touchStartY;
        if (Math.abs(deltaX) > 45 && Math.abs(deltaX) > Math.abs(deltaY)) {
            deltaX < 0 ? nextSlide() : prevSlide();
        }
        startAutoplay();
    }, { passive: true });

    document.addEventListener('visibilitychange', () => {
        document.hidden ? stopAutoplay() : startAutoplay();
    });

    startAutoplay();
});
