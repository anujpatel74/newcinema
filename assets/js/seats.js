/**
 * CINEMA BOOKING - Interactive Seat Layout & Real-Time Price Calculation
 */

document.addEventListener('DOMContentLoaded', () => {
    const seatGrid = document.getElementById('seatGrid');
    if (!seatGrid) return;

    const showId = seatGrid.getAttribute('data-show-id');
    const regularPrice = parseFloat(seatGrid.getAttribute('data-regular-price') || 0);
    const premiumPrice = parseFloat(seatGrid.getAttribute('data-premium-price') || 0);
    const reclinerPrice = parseFloat(seatGrid.getAttribute('data-recliner-price') || 0);
    const convenienceFee = parseFloat(seatGrid.getAttribute('data-fee') || 35.00);

    const maxSeats = 8;
    let selectedSeats = new Map();

    const selectedCountEl = document.getElementById('selectedSeatCount');
    const selectedListEl = document.getElementById('selectedSeatList');
    const subtotalEl = document.getElementById('summarySubtotal');
    const feeEl = document.getElementById('summaryFee');
    const taxEl = document.getElementById('summaryTax');
    const grandTotalEl = document.getElementById('summaryGrandTotal');
    const checkoutBtn = document.getElementById('btnProceedToPayment');
    const hiddenSeatsInput = document.getElementById('hiddenSelectedSeats');
    const windowPreviewEl = document.getElementById('seatWindowPreview');

    // Restore guest-selected seats saved across login redirect (if still available)
    try {
        const restoredRaw = seatGrid.getAttribute('data-restored-seat-ids');
        const restoredIds = restoredRaw ? JSON.parse(restoredRaw) : [];
        if (Array.isArray(restoredIds)) {
            restoredIds.slice(0, maxSeats).forEach(rid => {
                const seatElem = document.querySelector(`.seat[data-seat-id="${parseInt(rid, 10)}"]`);
                if (seatElem && !seatElem.classList.contains('booked') && !seatElem.classList.contains('selected')) {
                    const seatId = seatElem.getAttribute('data-seat-id');
                    const seatCode = seatElem.getAttribute('data-seat-code');
                    const seatType = seatElem.getAttribute('data-seat-type');
                    let price = regularPrice;
                    if (seatType === 'premium') price = premiumPrice;
                    if (seatType === 'recliner') price = reclinerPrice;
                    seatElem.classList.add('selected');
                    selectedSeats.set(seatId, { id: seatId, code: seatCode, type: seatType, price: price });
                }
            });
        }
    } catch (e) {
        console.warn('Could not parse restored seat selection:', e);
    }

    // Sync live booked/held seats from server
    async function syncBookedSeats() {
        try {
            const resp = await fetch(`backend/seat-process.php?action=get_booked_seats&show_id=${encodeURIComponent(showId)}`);
            if (resp.ok) {
                const data = await resp.json();
                if (data.success && Array.isArray(data.booked_seat_ids)) {
                    data.booked_seat_ids.forEach(seatId => {
                        const seatElem = document.querySelector(`.seat[data-seat-id="${seatId}"]`);
                        if (seatElem) {
                            seatElem.classList.add('booked');
                            seatElem.classList.remove('selected');
                            seatElem.setAttribute('title', 'Reserved / Booked');
                            selectedSeats.delete(seatId.toString());
                        }
                    });
                    updateSummary();
                }
            }
        } catch (err) {
            console.warn('Could not sync live booked seats:', err);
        }
    }

    syncBookedSeats();

    // Seat selection click handler
    seatGrid.addEventListener('click', (e) => {
        const seat = e.target.closest('.seat');
        if (!seat || seat.classList.contains('booked')) return;

        const seatId = seat.getAttribute('data-seat-id');
        const seatCode = seat.getAttribute('data-seat-code');
        const seatType = seat.getAttribute('data-seat-type');

        if (seat.classList.contains('selected')) {
            seat.classList.remove('selected');
            selectedSeats.delete(seatId);
        } else {
            if (selectedSeats.size >= maxSeats) {
                if (typeof window.showCinemaToast === 'function') {
                    window.showCinemaToast(`Maximum ${maxSeats} seats allowed per booking.`, 'warning');
                } else {
                    alert(`You can select a maximum of ${maxSeats} seats per booking.`);
                }
                return;
            }

            let price = regularPrice;
            if (seatType === 'premium') price = premiumPrice;
            if (seatType === 'recliner') price = reclinerPrice;

            seat.classList.add('selected');
            selectedSeats.set(seatId, {
                id: seatId,
                code: seatCode,
                type: seatType,
                price: price
            });
        }

        updateSummary();
    });

    // Live calculation matching backend rules
    function updateSummary() {
        const count = selectedSeats.size;
        if (selectedCountEl) selectedCountEl.textContent = count;

        let subtotal = 0;
        const codes = [];
        const seatDataToSubmit = [];

        selectedSeats.forEach(seat => {
            subtotal += seat.price;
            codes.push(seat.code);
            seatDataToSubmit.push({
                id: seat.id,
                code: seat.code,
                type: seat.type,
                price: seat.price
            });
        });

        const tax = subtotal > 0 ? (subtotal * 0.18) : 0;
        const currentFee = count > 0 ? convenienceFee : 0;
        const grandTotal = subtotal > 0 ? (subtotal + currentFee + tax) : 0;

        if (selectedListEl) {
            if (codes.length === 0) {
                selectedListEl.innerHTML = '<span class="text-secondary small fst-italic">No seats selected yet</span>';
            } else {
                const fragment = document.createDocumentFragment();
                codes.forEach(code => {
                    const badge = document.createElement('span');
                    badge.className = 'badge-gold-soft px-2 py-1 me-1 mb-1';
                    badge.textContent = String(code);
                    fragment.appendChild(badge);
                });
                selectedListEl.replaceChildren(fragment);
            }
        }

        if (subtotalEl) subtotalEl.textContent = '₹' + subtotal.toFixed(2);
        if (feeEl) feeEl.textContent = '₹' + currentFee.toFixed(2);
        if (taxEl) taxEl.textContent = '₹' + tax.toFixed(2);
        if (grandTotalEl) grandTotalEl.textContent = '₹' + grandTotal.toFixed(2);

        if (hiddenSeatsInput) {
            hiddenSeatsInput.value = JSON.stringify(seatDataToSubmit);
        }

        if (checkoutBtn) {
            if (count > 0) {
                checkoutBtn.removeAttribute('disabled');
                checkoutBtn.innerHTML = `<i class="bi bi-lock-fill"></i> Lock ${count} Seat(s) &bull; ₹${grandTotal.toFixed(2)}`;
            } else {
                checkoutBtn.setAttribute('disabled', 'disabled');
                checkoutBtn.innerHTML = 'Select Seats to Proceed';
            }
        }
    }

    // Subtle visual session timer countdown while picking seats (10:00 window reminder)
    let sessionSeconds = 600;
    if (windowPreviewEl) {
        setInterval(() => {
            if (selectedSeats.size === 0) return;
            sessionSeconds = Math.max(0, sessionSeconds - 1);
            const m = Math.floor(sessionSeconds / 60);
            const s = sessionSeconds % 60;
            windowPreviewEl.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
        }, 1000);
    }
});
