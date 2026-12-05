/**
 * CINEMA BOOKING - Customer Dashboard Tab Filtering & Booking Detail Modal
 */
document.addEventListener('DOMContentLoaded', () => {
    const tabBtns = document.querySelectorAll('.booking-tab-btn');
    const cards = document.querySelectorAll('.booking-history-card');
    const emptyBox = document.getElementById('bookingsTabEmpty');
    const bookingsPanel = document.getElementById('bookingsPanel');
    const settingsPanel = document.getElementById('settingsPanel');
    const tabRoot = document.getElementById('bookingsTabContainer');

    function switchTab(tab) {
        tabBtns.forEach(b => b.classList.toggle('active', b.getAttribute('data-booking-tab') === tab));

        if (tab === 'settings') {
            if (bookingsPanel) bookingsPanel.classList.add('d-none');
            if (settingsPanel) settingsPanel.classList.remove('d-none');
            return;
        }

        if (settingsPanel) settingsPanel.classList.add('d-none');
        if (bookingsPanel) bookingsPanel.classList.remove('d-none');

        let count = 0;
        cards.forEach(card => {
            const isUp = card.getAttribute('data-is-upcoming') === '1';
            const isCan = card.getAttribute('data-is-cancelled') === '1';
            let show = false;
            if (tab === 'history') show = true;
            else if (tab === 'upcoming') show = isUp;
            else if (tab === 'cancelled') show = isCan;

            card.style.display = show ? '' : 'none';
            if (show) count++;
        });

        if (emptyBox) emptyBox.classList.toggle('d-none', count > 0);
    }

    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            switchTab(btn.getAttribute('data-booking-tab'));
        });
    });

    const initialTab = tabRoot ? (tabRoot.getAttribute('data-initial-tab') || 'history') : 'history';
    switchTab(initialTab);

    const detailModalEl = document.getElementById('bookingDetailModal');
    const detailModal = (detailModalEl && typeof bootstrap !== 'undefined') ? new bootstrap.Modal(detailModalEl) : null;
    document.querySelectorAll('.btn-view-booking-detail').forEach(btn => {
        btn.addEventListener('click', () => {
            const d = JSON.parse(btn.getAttribute('data-booking') || '{}');
            document.getElementById('mdRef').textContent = d.reference || '-';
            document.getElementById('mdMovie').textContent = d.movie_title || '-';
            document.getElementById('mdTheatre').textContent = (d.theatre_name || '') + (d.theatre_addr ? ' — ' + d.theatre_addr : '');
            document.getElementById('mdShowtime').textContent = d.show_datetime || '-';
            document.getElementById('mdScreen').textContent = d.screen || '-';
            document.getElementById('mdSeats').textContent = d.seats || '-';
            document.getElementById('mdStatus').textContent = d.status || '-';
            document.getElementById('mdSubtotal').textContent = d.subtotal || '-';
            document.getElementById('mdFee').textContent = d.fee || '-';
            document.getElementById('mdTax').textContent = d.tax || '-';
            document.getElementById('mdTotal').textContent = d.grand_total || '-';
            document.getElementById('mdVia').textContent = d.payment_via || '-';
            document.getElementById('mdPayRef').textContent = d.payment_ref || '-';
            if (detailModal) detailModal.show();
        });
    });
});
