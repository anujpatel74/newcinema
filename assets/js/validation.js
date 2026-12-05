/**
 * CINEMA BOOKING - Client-Side Registration & Auth Validation
 */

document.addEventListener('DOMContentLoaded', () => {
    // Password Confirmation Match on Registration
    const regForm = document.getElementById('registerForm');
    if (regForm) {
        const pass = document.getElementById('password');
        const confirmPass = document.getElementById('confirmPassword');
        const errorMsg = document.getElementById('passMatchError');

        regForm.addEventListener('submit', (e) => {
            if (pass && confirmPass && pass.value !== confirmPass.value) {
                e.preventDefault();
                if (errorMsg) {
                    errorMsg.classList.remove('d-none');
                } else {
                    alert('Passwords do not match. Please verify.');
                }
                confirmPass.focus();
            }
        });
    }
});

