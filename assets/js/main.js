/**
 * CINEMA BOOKING - Global UI JavaScript (Lightweight Vanilla JS)
 * Navbar scroll transition, Trailer modal, Carousel arrows, Subtle reveals & Toasts.
 */

document.addEventListener('DOMContentLoaded', () => {
    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // 1. Transparent Navbar over Hero -> Solid on Scroll
    const navbar = document.querySelector('.cinematic-navbar');
    function syncNavbarScroll() {
        if (!navbar) return;
        navbar.classList.toggle('scrolled', window.scrollY > 36);
    }
    if (navbar) {
        syncNavbarScroll();
        window.addEventListener('scroll', syncNavbarScroll, { passive: true });
    }

    // 2. Bootstrap Tooltips
    if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
        [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
            .map(el => new bootstrap.Tooltip(el));
    }

    // 3. Trailer Video Modal (YouTube Embed + Dynamic Title + Clean Reset on Close)
    const trailerModal = document.getElementById('trailerModal');
    if (trailerModal) {
        const trailerIframe = document.getElementById('trailerVideoFrame');
        const trailerTitleEl = document.getElementById('trailerModalTitleText');

        trailerModal.addEventListener('show.bs.modal', (event) => {
            const button = event.relatedTarget;
            const videoUrl = button ? (button.getAttribute('data-trailer-url') || '') : '';
            const movieTitle = button ? (button.getAttribute('data-movie-title') || '') : '';

            if (trailerTitleEl) {
                trailerTitleEl.textContent = movieTitle ? `${movieTitle} — Official Trailer` : 'Official Movie Trailer';
            }

            if (videoUrl && trailerIframe) {
                let embedUrl = videoUrl;
                const ytMatch = videoUrl.match(/(?:youtu\.be\/|youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/))([A-Za-z0-9_-]{11})/);
                if (ytMatch && ytMatch[1]) {
                    embedUrl = `https://www.youtube.com/embed/${ytMatch[1]}?autoplay=1&rel=0`;
                }
                trailerIframe.src = embedUrl;
            }
        });

        trailerModal.addEventListener('hidden.bs.modal', () => {
            if (trailerIframe) trailerIframe.src = '';
        });
    }

    // 4. Trending Carousel Horizontal Buttons
    const trendingTrack = document.getElementById('trendingCarouselTrack');
    const trendingPrev = document.getElementById('trendingPrevBtn');
    const trendingNext = document.getElementById('trendingNextBtn');
    if (trendingTrack && trendingPrev && trendingNext) {
        const scrollStep = () => Math.max(240, Math.floor(trendingTrack.clientWidth * 0.72));
        trendingPrev.addEventListener('click', () => {
            trendingTrack.scrollBy({ left: -scrollStep(), behavior: prefersReducedMotion ? 'auto' : 'smooth' });
        });
        trendingNext.addEventListener('click', () => {
            trendingTrack.scrollBy({ left: scrollStep(), behavior: prefersReducedMotion ? 'auto' : 'smooth' });
        });
    }

    // 5. Lightweight Section Fade-in (IntersectionObserver + CSS)
    const revealEls = document.querySelectorAll('[data-reveal]');
    if (!prefersReducedMotion && 'IntersectionObserver' in window) {
        const io = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-revealed');
                    io.unobserve(entry.target);
                }
            });
        }, { threshold: 0.08 });
        revealEls.forEach(el => io.observe(el));
    } else {
        revealEls.forEach(el => el.classList.add('is-revealed'));
    }

    // 6. Auto-dismiss flash alerts
    document.querySelectorAll('.cinematic-alert').forEach(alertEl => {
        setTimeout(() => {
            if (typeof bootstrap !== 'undefined' && bootstrap.Alert) {
                const bsAlert = bootstrap.Alert.getOrCreateInstance(alertEl);
                if (bsAlert) bsAlert.close();
            }
        }, 6000);
    });
});

window.showCinemaToast = function (message, type = 'gold') {
    const container = document.getElementById('cinemaToastContainer');
    if (!container) return;

    const iconMap = {
        gold: 'bi-stars text-gold',
        success: 'bi-check-circle-fill text-success',
        warning: 'bi-exclamation-circle-fill text-warning',
        danger: 'bi-exclamation-triangle-fill text-danger'
    };

    const toast = document.createElement('div');
    toast.className = 'cinema-toast';
    toast.innerHTML = `<i class="bi ${iconMap[type] || iconMap.gold} fs-5"></i><span class="flex-grow-1">${message}</span>`;
    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.25s ease';
        setTimeout(() => toast.remove(), 260);
    }, 3600);
};
