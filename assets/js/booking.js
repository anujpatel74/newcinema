/**
 * CINEMA BOOKING - Combined Status + Genre + Language Filtering & Date Pills
 */

document.addEventListener('DOMContentLoaded', () => {
    const statusBtns = document.querySelectorAll('.movie-status-btn');
    const genreBtns = document.querySelectorAll('.movie-genre-btn');
    const langBtns = document.querySelectorAll('.movie-lang-btn');
    const movieCards = document.querySelectorAll('.filterable-movie-col');
    const emptyNotice = document.getElementById('catalogFilterEmpty');
    const resetBtn = document.getElementById('btnResetCatalogFilters');

    const activeFilters = {
        status: document.querySelector('.movie-status-btn.active')?.getAttribute('data-filter-status') || 'all',
        genre: document.querySelector('.movie-genre-btn.active')?.getAttribute('data-filter-genre') || 'all',
        language: document.querySelector('.movie-lang-btn.active')?.getAttribute('data-filter-lang') || 'all'
    };

    function applyCombinedFilters() {
        if (movieCards.length === 0) return;
        let visible = 0;

        movieCards.forEach(card => {
            const cStatus = (card.getAttribute('data-status') || '').toLowerCase();
            const cGenre = (card.getAttribute('data-genre') || '').toLowerCase();
            const cLang = (card.getAttribute('data-language') || '').toLowerCase();

            const okStatus = activeFilters.status === 'all' || cStatus === activeFilters.status.toLowerCase();
            const okGenre = activeFilters.genre === 'all' || cGenre.includes(activeFilters.genre.toLowerCase());
            const okLang = activeFilters.language === 'all' || cLang === activeFilters.language.toLowerCase();

            const match = okStatus && okGenre && okLang;
            card.style.display = match ? '' : 'none';
            if (match) visible++;
        });

        if (emptyNotice) {
            emptyNotice.classList.toggle('d-none', visible > 0);
        }
    }

    statusBtns.forEach(btn => {
        btn.addEventListener('click', function () {
            statusBtns.forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            activeFilters.status = this.getAttribute('data-filter-status') || 'all';
            applyCombinedFilters();
        });
    });

    genreBtns.forEach(btn => {
        btn.addEventListener('click', function () {
            genreBtns.forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            activeFilters.genre = this.getAttribute('data-filter-genre') || 'all';
            applyCombinedFilters();
        });
    });

    langBtns.forEach(btn => {
        btn.addEventListener('click', function () {
            langBtns.forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            activeFilters.language = this.getAttribute('data-filter-lang') || 'all';
            applyCombinedFilters();
        });
    });

    if (resetBtn) {
        resetBtn.addEventListener('click', () => {
            document.querySelector('[data-filter-status="all"]')?.click();
            document.querySelector('[data-filter-genre="all"]')?.click();
            document.querySelector('[data-filter-lang="all"]')?.click();
        });
    }

    // Date pills navigation fallback (when static tabs are used without href)
    const datePills = document.querySelectorAll('.date-pill');
    datePills.forEach(pill => {
        pill.addEventListener('click', function (e) {
            if (!this.getAttribute('href')) {
                e.preventDefault();
                datePills.forEach(p => p.classList.remove('active'));
                this.classList.add('active');

                const selectedDate = this.getAttribute('data-date');
                document.querySelectorAll('.date-showtimes-group').forEach(group => {
                    group.style.display = (group.getAttribute('data-date') === selectedDate) ? 'block' : 'none';
                });
            }
        });
    });
});
