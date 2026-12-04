        </main>
    </div>

    <!-- Bootstrap 5.3.3 Bundle with Popper -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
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

                // Create footer pagination container cleanly beneath table-responsive
                const wrapper = table.closest('.table-responsive');
                const pagerBar = document.createElement('div');
                pagerBar.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-3 border-top border-secondary border-opacity-25';
                pagerBar.innerHTML = `<span class="text-secondary fs-xs table-count-label"></span><ul class="pagination pagination-sm admin-pagination mb-0"></ul>`;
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

                    allRows.forEach(r => r.style.display = 'none');
                    matched.slice(startIdx, endIdx).forEach(r => r.style.display = '');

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
                                a.textContent = p;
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
        });
    </script>
</body>
</html>
