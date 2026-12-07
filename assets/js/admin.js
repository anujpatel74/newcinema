/**
 * CINEMA BOOKING - Admin Portal Operations JS
 * Handles sidebar collapse, alerts, data table pagination/filtering,
 * dashboard analytics charts, and Movie/Theatre/Show modals.
 */
document.addEventListener('DOMContentLoaded', function () {
    // 1. Desktop Collapsible Sidebar Persistence
    const collapseBtn = document.getElementById('sidebarCollapseBtn');
    if (collapseBtn) {
        collapseBtn.addEventListener('click', function () {
            document.body.classList.toggle('sidebar-collapsed');
            const isCollapsed = document.body.classList.contains('sidebar-collapsed');
            localStorage.setItem('cinema_admin_sidebar_collapsed', isCollapsed ? '1' : '0');
        });
    }

    // 2. Auto-dismiss flash alerts
    document.querySelectorAll('.alert').forEach(el => {
        setTimeout(() => {
            if (typeof bootstrap !== 'undefined' && bootstrap.Alert) {
                const bAlert = bootstrap.Alert.getOrCreateInstance(el);
                if (bAlert) bAlert.close();
            }
        }, 6000);
    });

    // 3. Universal Admin Data Table Search, Filter & Pagination Controller
    document.querySelectorAll('.admin-data-table').forEach(table => {
        const tableId = table.id;
        const tbody = table.querySelector('tbody');
        if (!tbody) return;

        const allRows = Array.from(tbody.querySelectorAll('tr')).filter(r => !r.hasAttribute('data-empty-row'));
        if (allRows.length === 0) return;

        const pageSize = parseInt(table.getAttribute('data-page-size') || '10', 10);
        const searchInput = tableId ? document.querySelector(`[data-table-search="#${tableId}"]`) : null;
        const filterSelect = tableId ? document.querySelector(`[data-table-filter="#${tableId}"]`) : null;

        const wrapper = table.closest('.table-responsive');
        const pagerBar = document.createElement('div');
        pagerBar.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-3 border-top border-secondary border-opacity-25';
        pagerBar.innerHTML = '<span class="text-secondary fs-xs table-count-label"></span><ul class="pagination pagination-sm admin-pagination mb-0"></ul>';
        if (wrapper && wrapper.parentNode) {
            wrapper.parentNode.insertBefore(pagerBar, wrapper.nextSibling);
        }

        const countLabel = pagerBar.querySelector('.table-count-label');
        const paginationEl = pagerBar.querySelector('.pagination');
        let currentPage = 1;

        function applyFiltersAndRender() {
            const query = (searchInput ? searchInput.value : '').trim().toLowerCase();
            const filterVal = (filterSelect ? filterSelect.value : '').trim().toLowerCase();

            const matched = allRows.filter(row => {
                const text = row.textContent.toLowerCase();
                const rowStatus = (row.getAttribute('data-filter-val') || '').toLowerCase();
                const matchQ = !query || text.includes(query);
                const matchF = !filterVal || rowStatus === filterVal || text.includes(filterVal);
                return matchQ && matchF;
            });

            const totalPages = Math.max(1, Math.ceil(matched.length / pageSize));
            if (currentPage > totalPages) currentPage = totalPages;

            const startIdx = (currentPage - 1) * pageSize;
            const endIdx = startIdx + pageSize;

            allRows.forEach(r => { r.style.display = 'none'; });
            matched.slice(startIdx, endIdx).forEach(r => { r.style.display = ''; });

            if (countLabel) {
                const showingFrom = matched.length === 0 ? 0 : startIdx + 1;
                const showingTo = Math.min(endIdx, matched.length);
                countLabel.textContent = `Showing ${showingFrom}–${showingTo} of ${matched.length} entries`;
            }

            if (paginationEl) {
                paginationEl.innerHTML = '';
                if (totalPages > 1) {
                    for (let p = 1; p <= totalPages; p++) {
                        const li = document.createElement('li');
                        li.className = `page-item ${p === currentPage ? 'active' : ''}`;
                        const a = document.createElement('a');
                        a.className = 'page-link';
                        a.href = '#';
                        a.textContent = String(p);
                        a.addEventListener('click', (e) => {
                            e.preventDefault();
                            currentPage = p;
                            applyFiltersAndRender();
                        });
                        li.appendChild(a);
                        paginationEl.appendChild(li);
                    }
                }
            }
        }

        if (searchInput) {
            searchInput.addEventListener('input', () => {
                currentPage = 1;
                applyFiltersAndRender();
            });
        }

        if (filterSelect) {
            filterSelect.addEventListener('change', () => {
                currentPage = 1;
                applyFiltersAndRender();
            });
        }

        applyFiltersAndRender();
    });

    // 4. Dashboard Analytics Charts (admin/index.php)
    const revCanvas = document.getElementById('revenueChart');
    const statusCanvas = document.getElementById('statusBreakdownChart');
    if (typeof window.Chart !== 'undefined' && (revCanvas || statusCanvas)) {
        if (revCanvas) {
            let chartLabels = ['No Data'];
            let chartValues = [0];
            try {
                const l = JSON.parse(revCanvas.getAttribute('data-labels') || '[]');
                const v = JSON.parse(revCanvas.getAttribute('data-values') || '[]');
                if (l.length) chartLabels = l;
                if (v.length) chartValues = v;
            } catch (e) {}

            new window.Chart(revCanvas, {
                type: 'bar',
                data: {
                    labels: chartLabels,
                    datasets: [{
                        label: 'Confirmed Revenue (INR)',
                        data: chartValues,
                        backgroundColor: 'rgba(168, 85, 247, 0.72)',
                        borderColor: '#D8B4FE',
                        borderWidth: 1,
                        borderRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { labels: { color: '#A6A9B0', font: { family: 'Inter' } } }
                    },
                    scales: {
                        x: { ticks: { color: '#A6A9B0' }, grid: { color: 'rgba(41, 47, 58, 0.45)' } },
                        y: { ticks: { color: '#A6A9B0' }, grid: { color: 'rgba(41, 47, 58, 0.45)' } }
                    }
                }
            });
        }

        if (statusCanvas) {
            let statusValues = [0, 0, 0, 0, 0];
            try {
                const sv = JSON.parse(statusCanvas.getAttribute('data-status-values') || '[]');
                if (Array.isArray(sv) && sv.length) statusValues = sv;
            } catch (e) {}

            new window.Chart(statusCanvas, {
                type: 'doughnut',
                data: {
                    labels: ['Confirmed', 'Pending', 'Failed', 'Expired', 'Cancelled'],
                    datasets: [{
                        data: statusValues,
                        backgroundColor: ['#2EA043', '#C9A45C', '#D14D54', '#6E7380', '#8E354A'],
                        borderColor: '#171D28',
                        borderWidth: 2
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: { color: '#A6A9B0', boxWidth: 12, padding: 12 }
                        }
                    }
                }
            });
        }
    }

    // 5. Show Screen Filter Initialization (admin/shows.php)
    if (document.getElementById('theatreSelect') && document.getElementById('screenSelect')) {
        window.filterScreens();
    }
});

// Shared global helpers for Admin CRUD Modals (Movies, Theatres, Shows)
window.openCreateModal = function () {
    if (document.getElementById('movieModal')) {
        document.getElementById('modalTitle').textContent = 'Add New Movie';
        document.getElementById('formAction').value = 'create';
        document.getElementById('movieId').value = '';
        document.getElementById('mTitle').value = '';
        document.getElementById('mDesc').value = '';
        document.getElementById('mGenre').value = '';
        document.getElementById('mPoster').value = 'assets/images/poster-placeholder.svg';
        document.getElementById('mBackdrop').value = 'assets/images/oppenheimer_bg.jpg';
        document.getElementById('mTrailer').value = '';
        document.getElementById('mFeatured').checked = false;
    } else if (document.getElementById('theatreModal')) {
        document.getElementById('theatreModalTitle').textContent = 'Add Theatre';
        document.getElementById('theatreFormAction').value = 'create';
        document.getElementById('theatreId').value = '';
        document.getElementById('tName').value = '';
        document.getElementById('tAddress').value = '';
        document.getElementById('tPhone').value = '';
    }
};

window.openEditModalFromBtn = function (btn) {
    if (!btn) return;
    const rawMovie = btn.getAttribute('data-movie');
    if (rawMovie) {
        const movie = JSON.parse(rawMovie);
        const modal = new window.bootstrap.Modal(document.getElementById('movieModal'));
        document.getElementById('modalTitle').textContent = 'Edit Movie: ' + (movie.title || '');
        document.getElementById('formAction').value = 'update';
        document.getElementById('movieId').value = movie.id || '';
        document.getElementById('mTitle').value = movie.title || '';
        document.getElementById('mDesc').value = movie.description || '';
        document.getElementById('mDuration').value = movie.duration_mins || 120;
        document.getElementById('mRelease').value = movie.release_date || '';
        document.getElementById('mCert').value = movie.certificate || 'UA';
        document.getElementById('mRating').value = movie.rating || 8.0;
        document.getElementById('mGenre').value = movie.genre || '';
        document.getElementById('mLang').value = movie.language || 'English';
        document.getElementById('mPoster').value = movie.poster_url || '';
        document.getElementById('mBackdrop').value = movie.backdrop_url || '';
        document.getElementById('mTrailer').value = movie.trailer_url || '';
        document.getElementById('mStatus').value = movie.status || 'now_showing';
        document.getElementById('mFeatured').checked = (parseInt(movie.is_featured, 10) === 1);
        modal.show();
        return;
    }

    const rawTheatre = btn.getAttribute('data-theatre');
    if (rawTheatre) {
        const t = JSON.parse(rawTheatre);
        const modal = new window.bootstrap.Modal(document.getElementById('theatreModal'));
        document.getElementById('theatreModalTitle').textContent = 'Edit Theatre';
        document.getElementById('theatreFormAction').value = 'update';
        document.getElementById('theatreId').value = t.id || '';
        document.getElementById('tCity').value = t.city_id || '';
        document.getElementById('tName').value = t.name || '';
        document.getElementById('tAddress').value = t.address || '';
        document.getElementById('tPhone').value = t.contact_phone || '';
        document.getElementById('tFacilities').value = t.facilities || '';
        modal.show();
    }
};

window.filterScreens = function () {
    const theatreSelect = document.getElementById('theatreSelect');
    const screenSelect = document.getElementById('screenSelect');
    if (!theatreSelect || !screenSelect) return;

    const theatreId = theatreSelect.value;
    const options = screenSelect.querySelectorAll('option');
    let firstMatch = null;
    options.forEach(opt => {
        if (opt.getAttribute('data-theatre') === theatreId) {
            opt.style.display = 'block';
            if (!firstMatch) firstMatch = opt;
        } else {
            opt.style.display = 'none';
        }
    });
    if (firstMatch) {
        screenSelect.value = firstMatch.value;
    }
};
