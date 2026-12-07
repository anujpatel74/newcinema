/**
 * CINEMA BOOKING - Checkout Timer, Channel Switching, Academic Demo Dispatcher & Razorpay Gateway
 */
document.addEventListener('DOMContentLoaded', function () {
    const appEl = document.getElementById('paymentCheckoutApp');
    if (!appEl) return;

    let cfg = {};
    try {
        cfg = JSON.parse(appEl.getAttribute('data-config') || '{}');
    } catch (e) {
        console.error('Invalid checkout config payload');
        return;
    }

    const alertArea = document.getElementById('paymentAlertArea');
    const timerDisplay = document.getElementById('timerDisplay');
    const summaryTimerDisplay = document.getElementById('summaryTimerDisplay');
    const csrfToken = cfg.csrfToken || '';
    const bookingRef = cfg.bookingRef || '';

    let secondsLeft = parseInt(cfg.timeRemaining || 0, 10);
    let isSubmitting = false;

    const timerInterval = setInterval(function () {
        secondsLeft--;
        if (secondsLeft <= 0) {
            clearInterval(timerInterval);
            if (timerDisplay) timerDisplay.textContent = '00:00';
            if (summaryTimerDisplay) summaryTimerDisplay.textContent = '00:00';
            if (!isSubmitting) {
                showAlert('danger', 'Your 10-minute seat reservation has expired. Redirecting to seat selection...');
                setTimeout(function () {
                    window.location.href = cfg.seatsRedirectUrl || 'movies.php';
                }, 2500);
            }
            return;
        }
        const mins = Math.floor(secondsLeft / 60);
        const secs = secondsLeft % 60;
        const formatted = (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
        if (timerDisplay) timerDisplay.textContent = formatted;
        if (summaryTimerDisplay) summaryTimerDisplay.textContent = formatted;
    }, 1000);

    function showAlert(type, message) {
        if (!alertArea) return;
        const safeType = ['danger', 'success', 'warning', 'info'].includes(type) ? type : 'info';
        const iconClass = safeType === 'danger' ? 'bi-exclamation-triangle-fill' : (safeType === 'success' ? 'bi-check-circle-fill' : 'bi-info-circle-fill');
        const box = document.createElement('div');
        box.className = `alert alert-${safeType} alert-dismissible fade show cinematic-alert mb-3`;
        box.setAttribute('role', 'alert');

        const icon = document.createElement('i');
        icon.className = `bi ${iconClass} me-2`;
        const text = document.createElement('span');
        text.textContent = String(message || '');
        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'btn-close';
        closeBtn.setAttribute('data-bs-dismiss', 'alert');
        closeBtn.setAttribute('aria-label', 'Close');

        box.appendChild(icon);
        box.appendChild(text);
        box.appendChild(closeBtn);
        alertArea.replaceChildren(box);
    }

    // Channel tabs switcher
    const tabs = document.querySelectorAll('.indian-pay-tab');
    const contents = document.querySelectorAll('.pay-tab-content');
    tabs.forEach(tab => {
        tab.addEventListener('click', function () {
            tabs.forEach(t => t.classList.remove('active'));
            contents.forEach(c => c.classList.add('d-none'));
            this.classList.add('active');
            const target = document.getElementById(this.getAttribute('data-tab-target'));
            if (target) target.classList.remove('d-none');
        });
    });

    window.setUpiHandle = function (handle) {
        const inp = document.getElementById('upiVpaInput');
        if (!inp) return;
        const current = (inp.value || 'student').split('@')[0];
        inp.value = current + handle;
        inp.focus();
    };

    // Quick UPI handle pills & Bank OTP autofill button
    document.querySelectorAll('[data-upi-handle]').forEach(btn => {
        btn.addEventListener('click', function () {
            window.setUpiHandle(this.getAttribute('data-upi-handle') || '');
        });
    });
    const autofillOtpBtn = document.getElementById('btnAutofillDemoOtp');
    if (autofillOtpBtn) {
        autofillOtpBtn.addEventListener('click', () => {
            const otpInp = document.getElementById('bankOtpInput');
            if (otpInp) otpInp.value = '123456';
        });
    }

    // Validate Step 4 Customer Details before demo payment
    function getValidatedCustomerDetails() {
        const nameEl = document.getElementById('customerNameInput');
        const emailEl = document.getElementById('customerEmailInput');
        const phoneEl = document.getElementById('customerPhoneInput');
        if (!nameEl && !emailEl && !phoneEl) return {};

        const fullName = (nameEl?.value || '').trim();
        const email = (emailEl?.value || '').trim();
        const phone = (phoneEl?.value || '').trim();
        const phoneDigits = phone.replace(/\D/g, '');

        if (fullName.length < 2) {
            showAlert('warning', 'Please enter your full name (at least 2 characters) under Customer Details.');
            nameEl?.focus();
            return null;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            showAlert('warning', 'Please enter a valid email address under Customer Details.');
            emailEl?.focus();
            return null;
        }
        if (phoneDigits.length < 10 || phoneDigits.length > 15) {
            showAlert('warning', 'Please enter a valid 10-digit mobile number under Customer Details.');
            phoneEl?.focus();
            return null;
        }
        return { customer_name: fullName, customer_email: email, customer_phone: phone };
    }

    // Universal Demo Payment Dispatcher (routes strictly to backend/payment-process.php)
    function submitDemoPayment(payload, triggerBtn, originalHtml, inlineErrorBox = null) {
        if (secondsLeft <= 0 || isSubmitting) return;
        const cust = getValidatedCustomerDetails();
        if (cust === null) return;
        isSubmitting = true;

        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Processing Demo Transaction...';
        }

        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('booking_reference', bookingRef);
        formData.append('is_ajax', '1');
        for (const ck in cust) {
            formData.append(ck, cust[ck]);
        }
        for (const key in payload) {
            formData.append(key, payload[key]);
        }

        fetch(cfg.paymentProcessUrl || 'backend/payment-process.php', {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(data => {
            if (data.success && data.redirect) {
                showAlert('success', data.message || 'Demo booking confirmed! Generating pass...');
                window.location.href = data.redirect;
            } else {
                isSubmitting = false;
                if (triggerBtn) {
                    triggerBtn.disabled = false;
                    triggerBtn.innerHTML = originalHtml;
                }
                const errText = data.message || 'Demo validation failed.';
                if (inlineErrorBox) {
                    inlineErrorBox.textContent = errText;
                    inlineErrorBox.classList.remove('d-none');
                } else {
                    showAlert('danger', errText);
                }
                if (data.redirect) {
                    setTimeout(() => { window.location.href = data.redirect; }, 2200);
                }
            }
        })
        .catch(() => {
            isSubmitting = false;
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.innerHTML = originalHtml;
            }
            showAlert('danger', 'Network error while communicating with backend.');
        });
    }

    // 0. Instant Demo Booking Confirmation Button
    const btnDemoInstantConfirm = document.getElementById('btnDemoInstantConfirm');
    if (btnDemoInstantConfirm) {
        btnDemoInstantConfirm.addEventListener('click', function () {
            const orig = btnDemoInstantConfirm.innerHTML;
            submitDemoPayment({ payment_method: 'demo_instant' }, btnDemoInstantConfirm, orig);
        });
    }

    // 1. UPI Demo Form & QR Simulation
    const upiDemoForm = document.getElementById('upiDemoForm');
    const btnDemoUpiVpa = document.getElementById('btnDemoUpiVpa');
    if (upiDemoForm) {
        upiDemoForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const upiId = (document.getElementById('upiVpaInput')?.value || '').trim();
            if (!/^[a-zA-Z0-9.\-_]{2,64}@[a-zA-Z0-9]{2,32}$/.test(upiId)) {
                showAlert('warning', 'Please enter a valid UPI ID format (e.g. student@okhdfcbank).');
                return;
            }
            submitDemoPayment({ payment_method: 'upi', upi_provider: 'Direct UPI VPA', upi_id: upiId }, btnDemoUpiVpa, 'Pay (DEMO ONLY)');
        });
    }

    const btnSimulateQrDemo = document.getElementById('btnSimulateQrDemo');
    if (btnSimulateQrDemo) {
        btnSimulateQrDemo.addEventListener('click', function () {
            const orig = btnSimulateQrDemo.innerHTML;
            submitDemoPayment(
                { payment_method: 'upi', upi_provider: 'Dynamic QR Scan', upi_id: 'cinemanetwork@icici' },
                btnSimulateQrDemo,
                orig
            );
        });
    }

    // 2. Card Demo Live Preview + Validation + OTP Modal
    const cardInput = document.getElementById('inputCardNumber');
    const cardHolderInput = document.getElementById('inputCardName');
    const cardExpiryInput = document.getElementById('inputCardExpiry');
    const cardDisplay = document.getElementById('displayCardNumber');
    const holderDisplay = document.getElementById('displayCardHolder');
    const expiryDisplay = document.getElementById('displayCardExpiry');
    const networkBadge = document.getElementById('cardNetworkBadge');

    if (cardInput) {
        cardInput.addEventListener('input', (e) => {
            const digits = e.target.value.replace(/\D/g, '').substring(0, 16);
            const formatted = digits.match(/.{1,4}/g)?.join(' ') || digits;
            e.target.value = formatted;
            if (cardDisplay) cardDisplay.textContent = formatted || '•••• •••• •••• ••••';
            if (networkBadge) {
                if (digits.startsWith('4')) networkBadge.textContent = 'Visa';
                else if (digits.startsWith('5')) networkBadge.textContent = 'Mastercard';
                else networkBadge.textContent = 'RuPay';
            }
        });
    }

    if (cardHolderInput && holderDisplay) {
        cardHolderInput.addEventListener('input', (e) => {
            holderDisplay.textContent = e.target.value.toUpperCase() || 'MOVIE GUEST';
        });
    }

    if (cardExpiryInput && expiryDisplay) {
        cardExpiryInput.addEventListener('input', (e) => {
            const v = e.target.value.replace(/\D/g, '').substring(0, 4);
            e.target.value = v.length >= 2 ? v.substring(0, 2) + '/' + v.substring(2) : v;
            expiryDisplay.textContent = e.target.value || 'MM/YY';
        });
    }

    document.getElementById('btnAutofillRuPay')?.addEventListener('click', () => {
        if (!cardInput || !cardExpiryInput) return;
        cardInput.value = '6071 8923 4512 9012';
        if (cardDisplay) cardDisplay.textContent = '6071 8923 4512 9012';
        if (networkBadge) networkBadge.textContent = 'RuPay';
        cardExpiryInput.value = '12/28';
        if (expiryDisplay) expiryDisplay.textContent = '12/28';
        const cvvEl = document.getElementById('inputCardCvv');
        if (cvvEl) cvvEl.value = '123';
    });

    const bankOtpModalEl = document.getElementById('bankOtpModal');
    const bankOtpModal = (bankOtpModalEl && typeof bootstrap !== 'undefined') ? new bootstrap.Modal(bankOtpModalEl) : null;

    document.getElementById('cardDemoForm')?.addEventListener('submit', (e) => {
        e.preventDefault();
        const digits = (cardInput?.value || '').replace(/\D/g, '');
        const expVal = (cardExpiryInput?.value || '').trim();
        const cvvVal = (document.getElementById('inputCardCvv')?.value || '').trim();

        if (digits.length < 13 || digits.length > 19) {
            showAlert('warning', 'Please enter a valid 13–19 digit card number.');
            return;
        }
        if (!/^(0[1-9]|1[0-2])\/\d{2}$/.test(expVal)) {
            showAlert('warning', 'Please enter a valid expiry date in MM/YY format.');
            return;
        }
        if (!/^\d{3,4}$/.test(cvvVal)) {
            showAlert('warning', 'Please enter a valid 3 or 4 digit demo CVV.');
            return;
        }

        const last4 = digits.slice(-4);
        const otpCardDigits = document.getElementById('otpCardDigits');
        const otpModalCardDisplay = document.getElementById('otpModalCardDisplay');
        if (otpCardDigits) otpCardDigits.textContent = last4;
        if (otpModalCardDisplay) otpModalCardDisplay.textContent = (networkBadge?.textContent || 'RuPay') + ' Card (•••• ' + last4 + ')';
        document.getElementById('otpErrorAlert')?.classList.add('d-none');
        if (bankOtpModal) bankOtpModal.show();
    });

    const btnSubmitBankOtp = document.getElementById('btnSubmitBankOtp');
    btnSubmitBankOtp?.addEventListener('click', () => {
        const otpErr = document.getElementById('otpErrorAlert');
        const otpVal = (document.getElementById('bankOtpInput')?.value || '').trim();
        otpErr?.classList.add('d-none');

        if (!/^\d{6}$/.test(otpVal)) {
            if (otpErr) {
                otpErr.textContent = 'Enter a 6-digit Demo OTP (use 123456).';
                otpErr.classList.remove('d-none');
            }
            return;
        }

        submitDemoPayment({
            payment_method: 'card',
            card_number: cardInput.value,
            card_name: cardHolderInput.value,
            otp: otpVal
        }, btnSubmitBankOtp, '<i class="bi bi-check2-circle me-1"></i>Authorize Payment (DEMO ONLY)', otpErr);
    });

    // 3. NetBanking Demo
    let selectedBankName = 'State Bank of India';
    const bankBtns = document.querySelectorAll('.bank-btn');
    const otherBanksSelect = document.getElementById('otherBanksSelect');
    const selectedBankNameEl = document.getElementById('selectedBankName');

    bankBtns.forEach(btn => {
        btn.addEventListener('click', function () {
            bankBtns.forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            if (otherBanksSelect) otherBanksSelect.value = '';
            selectedBankName = this.getAttribute('data-bank');
            if (selectedBankNameEl) selectedBankNameEl.textContent = selectedBankName;
        });
    });

    otherBanksSelect?.addEventListener('change', function () {
        if (this.value) {
            bankBtns.forEach(b => b.classList.remove('active'));
            selectedBankName = this.value;
            if (selectedBankNameEl) selectedBankNameEl.textContent = selectedBankName;
        }
    });

    const btnDemoNetbanking = document.getElementById('btnDemoNetbanking');
    btnDemoNetbanking?.addEventListener('click', () => {
        submitDemoPayment(
            { payment_method: 'netbanking', bank_name: selectedBankName },
            btnDemoNetbanking,
            '<i class="bi bi-box-arrow-up-right me-1"></i> Pay via ' + selectedBankName + ' (DEMO ONLY)'
        );
    });

    // 4. Real Razorpay Checkout Verification (strict HMAC-SHA256)
    const rzpBtn = document.getElementById('btnRazorpayPay');
    const btnRzpText = document.getElementById('btnRzpText');

    rzpBtn?.addEventListener('click', function () {
        if (!cfg.razorpayReady) {
            showAlert('warning', 'Razorpay API credentials are not configured on the server. Use the DEMO ONLY tabs above for classroom demonstration.');
            return;
        }
        if (secondsLeft <= 0 || isSubmitting) return;
        if (typeof window.Razorpay === 'undefined') {
            showAlert('danger', 'Razorpay Checkout SDK could not load (internet connection required). Use the Demo Mode tabs for offline demonstration.');
            return;
        }

        isSubmitting = true;
        rzpBtn.disabled = true;
        if (btnRzpText) {
            btnRzpText.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Launching Razorpay Gateway...';
        }

        const rzpConfig = {
            key: cfg.razorpayKeyId || '',
            amount: parseInt(cfg.amountPaise || 0, 10),
            currency: 'INR',
            name: 'CINEMA BOOKING',
            description: cfg.description || 'Movie Tickets',
            image: cfg.imageUrl || '',
            handler: function (response) {
                showAlert('info', 'Verifying cryptographic Razorpay signature with server...');
                const payload = new FormData();
                payload.append('csrf_token', csrfToken);
                payload.append('booking_reference', bookingRef);
                payload.append('razorpay_payment_id', response.razorpay_payment_id || '');
                payload.append('razorpay_order_id', response.razorpay_order_id || cfg.orderId || '');
                payload.append('razorpay_signature', response.razorpay_signature || '');

                fetch(cfg.razorpayVerifyUrl || 'backend/razorpay-verify.php', { method: 'POST', body: payload })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success && data.redirect) {
                            window.location.href = data.redirect;
                        } else {
                            isSubmitting = false;
                            rzpBtn.disabled = false;
                            if (btnRzpText) btnRzpText.textContent = 'Pay Securely via Razorpay ' + (cfg.isLive ? '' : '(Test Mode)');
                            showAlert('danger', data.message || 'Razorpay signature verification failed.');
                        }
                    })
                    .catch(() => {
                        isSubmitting = false;
                        rzpBtn.disabled = false;
                        if (btnRzpText) btnRzpText.textContent = 'Pay Securely via Razorpay ' + (cfg.isLive ? '' : '(Test Mode)');
                        showAlert('danger', 'Network error while verifying Razorpay payment.');
                    });
            },
            prefill: {
                name: cfg.prefillName || 'Cinema Guest',
                email: cfg.prefillEmail || '',
                contact: ''
            },
            notes: { booking_reference: bookingRef },
            theme: { color: '#A855F7' },
            modal: {
                ondismiss: function () {
                    isSubmitting = false;
                    rzpBtn.disabled = false;
                    if (btnRzpText) btnRzpText.textContent = 'Open Razorpay Checkout Modal';
                    showAlert('warning', 'Razorpay modal closed. Your seats remain locked until the timer expires.');
                }
            }
        };

        if (!cfg.isFallbackTestOrder && cfg.orderId) {
            rzpConfig.order_id = cfg.orderId;
        }

        const rzp = new window.Razorpay(rzpConfig);
        rzp.on('payment.failed', function (resp) {
            isSubmitting = false;
            rzpBtn.disabled = false;
            if (btnRzpText) btnRzpText.textContent = 'Retry Razorpay Checkout';
            showAlert('danger', 'Gateway declined payment: ' + (resp?.error?.description || 'Transaction failed.'));
        });

        rzp.open();
    });
});
