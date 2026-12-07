/**
 * CINEMA BOOKING - Client-Side Digital Pass PNG Renderer
 */
document.addEventListener('DOMContentLoaded', () => {
    const dlBtn = document.getElementById('btnDownloadTicket');
    if (!dlBtn) return;

    let pass = {};
    try {
        pass = JSON.parse(dlBtn.getAttribute('data-ticket-pass') || '{}');
    } catch (e) {
        return;
    }

    dlBtn.addEventListener('click', () => {
        const canvas = document.createElement('canvas');
        canvas.width = 960;
        canvas.height = 520;
        const ctx = canvas.getContext('2d');

        // Obsidian & Deep Purple Pass Background
        ctx.fillStyle = '#07060D';
        ctx.fillRect(0, 0, canvas.width, canvas.height);

        ctx.fillStyle = '#161028';
        ctx.fillRect(24, 24, 912, 472);

        ctx.strokeStyle = '#A855F7';
        ctx.lineWidth = 2;
        ctx.strokeRect(24, 24, 912, 472);

        // Header Band
        ctx.fillStyle = '#100B1E';
        ctx.fillRect(26, 26, 908, 86);

        ctx.fillStyle = '#D8B4FE';
        ctx.font = '700 28px sans-serif';
        ctx.fillText('CINEMA BOOKING  •  DIGITAL PASS', 56, 78);

        ctx.fillStyle = '#22D3EE';
        ctx.font = '700 18px monospace';
        ctx.fillText(pass.booking_reference || '', 710, 76);

        // Movie & Details
        ctx.fillStyle = '#F5F2EA';
        ctx.font = '700 32px sans-serif';
        ctx.fillText(pass.movie_title || '', 56, 170);

        ctx.fillStyle = '#A6A9B0';
        ctx.font = '500 20px sans-serif';
        ctx.fillText(pass.theatre_screen || '', 56, 208);

        ctx.fillStyle = '#E7D5A5';
        ctx.font = '600 22px monospace';
        ctx.fillText(pass.show_datetime || '', 56, 258);

        ctx.fillStyle = '#A6A9B0';
        ctx.font = '500 18px sans-serif';
        ctx.fillText('SEATS RESERVED:', 56, 315);
        ctx.fillStyle = '#F5F2EA';
        ctx.font = '700 26px monospace';
        ctx.fillText(pass.seat_codes || '', 56, 350);

        ctx.fillStyle = '#A6A9B0';
        ctx.font = '500 17px sans-serif';
        ctx.fillText('GUEST: ' + (pass.user_name || ''), 56, 412);
        ctx.fillText('PAYMENT REF: ' + (pass.payment_ref || '') + '   •   PAID: ' + (pass.grand_total_formatted || ''), 56, 444);

        const triggerDownload = () => {
            const link = document.createElement('a');
            link.download = pass.download_filename || 'CINEMA-PASS.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
            if (typeof window.showCinemaToast === 'function') {
                window.showCinemaToast('Digital boarding pass downloaded!', 'success');
            }
        };

        const qrImg = document.getElementById('ticketQrImg');
        if (qrImg && qrImg.complete && qrImg.naturalWidth > 0) {
            try {
                ctx.fillStyle = '#FFFFFF';
                ctx.fillRect(720, 290, 164, 164);
                ctx.drawImage(qrImg, 730, 300, 144, 144);
                triggerDownload();
            } catch (err) {
                triggerDownload();
            }
        } else {
            triggerDownload();
        }
    });

    if (dlBtn.getAttribute('data-auto-download') === '1') {
        setTimeout(() => dlBtn.click(), 650);
    }
});
