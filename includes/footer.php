</main>

<!-- Global Toast Notification Container -->
<div class="cinema-toast-container no-print" id="cinemaToastContainer" aria-live="polite" aria-atomic="true"></div>

<!-- CINEMA BOOKING Global Footer -->
<footer id="footerContact" class="cinematic-footer pt-5 pb-4 mt-5">
    <div class="container">
        <div class="row g-4 mb-4">
            <!-- Brand Column -->
            <div class="col-lg-4 col-md-6">
                <div class="footer-brand d-flex align-items-center mb-3">
                    <a href="<?= base_url('index.php') ?>" class="text-decoration-none">
                        <img src="<?= asset_url('images/cinema-logo.png') ?>" alt="CINEMA BOOKING" class="footer-logo-img">
                    </a>
                </div>
                <p class="text-secondary small pe-lg-4">
                    CINEMA BOOKING delivers luxury multiplex reservations with IMAX Laser projection, Dolby Atmos acoustics, motorized VIP recliners, and instant QR boarding passes.
                </p>
                <div class="d-flex gap-2 footer-social mt-3">
                    <a href="<?= base_url('movies.php') ?>" class="social-icon" aria-label="Instagram" title="Instagram"><i class="bi bi-instagram"></i></a>
                    <a href="<?= base_url('movies.php?status=now_showing') ?>" class="social-icon" aria-label="YouTube" title="YouTube"><i class="bi bi-youtube"></i></a>
                    <a href="<?= base_url('theatres.php') ?>" class="social-icon" aria-label="X Twitter" title="X / Twitter"><i class="bi bi-twitter-x"></i></a>
                    <a href="<?= base_url('my-bookings.php') ?>" class="social-icon" aria-label="Facebook" title="Facebook"><i class="bi bi-facebook"></i></a>
                </div>
            </div>

            <!-- Movies Column -->
            <div class="col-lg-2 col-md-3 col-6">
                <h6 class="footer-heading">Explore</h6>
                <ul class="list-unstyled footer-links">
                    <li><a href="<?= base_url('movies.php?status=now_showing') ?>">Now Showing</a></li>
                    <li><a href="<?= base_url('movies.php?status=coming_soon') ?>">Coming Soon</a></li>
                    <li><a href="<?= base_url('movies.php?genre=Action') ?>">Action & Sci-Fi</a></li>
                    <li><a href="<?= base_url('movies.php?genre=Drama') ?>">Drama & Thriller</a></li>
                    <li><a href="<?= base_url('theatres.php') ?>">Multiplex Theatres</a></li>
                </ul>
            </div>

            <!-- Quick Links (No public admin text link) -->
            <div class="col-lg-2 col-md-3 col-6">
                <h6 class="footer-heading">Reservations</h6>
                <ul class="list-unstyled footer-links">
                    <li><a href="<?= base_url('booking.php') ?>">Book Tickets</a></li>
                    <li><a href="<?= base_url('my-bookings.php') ?>">My Bookings</a></li>
                    <li><a href="<?= base_url('theatres.php') ?>">Find Cinemas</a></li>
                    <li><a href="<?= base_url('login.php') ?>">Sign In</a></li>
                    <li><a href="<?= base_url('register.php') ?>">Create Account</a></li>
                </ul>
            </div>

            <!-- Concierge Contact & Verified Gateway -->
            <div class="col-lg-4 col-md-6">
                <h6 class="footer-heading">Contact &amp; Concierge</h6>
                <ul class="list-unstyled footer-links mb-3">
                    <li class="text-secondary small"><i class="bi bi-envelope text-gold me-2"></i>concierge@cinemabooking.in</li>
                    <li class="text-secondary small"><i class="bi bi-telephone text-gold me-2"></i>+91 22 4000 1800 (10:00 AM – 11:00 PM)</li>
                    <li class="text-secondary small"><i class="bi bi-geo-alt text-gold me-2"></i>Mumbai &bull; Delhi NCR &bull; Bengaluru</li>
                </ul>
                <div class="p-3 rounded bg-surface border border-secondary border-opacity-25">
                    <div class="d-flex align-items-center justify-content-between text-secondary fs-xs mb-2">
                        <span><i class="bi bi-shield-check text-gold me-1"></i>Razorpay Verified Checkout</span>
                        <span class="badge-gold-soft">INR ₹</span>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <span class="badge-dark-clean">UPI QR / VPA</span>
                        <span class="badge-dark-clean">RuPay &amp; Cards</span>
                        <span class="badge-dark-clean">NetBanking</span>
                    </div>
                </div>
            </div>
        </div>

        <hr class="border-secondary border-opacity-25 my-4">

        <div class="row align-items-center">
            <div class="col-md-6 text-center text-md-start mb-2 mb-md-0">
                <p class="text-secondary small mb-1">&copy; <?= date('Y') ?> CINEMA BOOKING. All rights reserved.</p>
                <div class="d-flex align-items-center justify-content-center justify-content-md-start gap-2 mt-1">
                    <img src="<?= asset_url('images/tmdb-logo.svg') ?>" alt="TMDB Logo" style="height: 11px; opacity: 0.7;">
                    <span class="text-secondary fs-xs" style="font-size: 0.68rem;">
                        This product uses the TMDB API but is not endorsed or certified by TMDB.
                    </span>
                </div>
            </div>
            <div class="col-md-6 text-center text-md-end d-flex align-items-center justify-content-center justify-content-md-end gap-2">
                <span class="badge-gold-soft">
                    <i class="bi bi-stars me-1"></i> Neon Premiere Multiplex
                </span>
                <span class="badge-dark-clean">
                    <i class="bi bi-lock-fill me-1 text-gold"></i> Secure Sessions
                </span>
                <a href="<?= base_url('admin/index.php') ?>" target="_blank" rel="noopener noreferrer" class="footer-stealth-icon ms-1" aria-label="Cinema Reel">
                    <i class="bi bi-camera-reels"></i>
                </a>
            </div>
        </div>
    </div>
</footer>

<!-- Global Official Trailer Video Modal -->
<div class="modal fade" id="trailerModal" tabindex="-1" aria-labelledby="trailerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content bg-surface border border-gold">
            <div class="modal-header border-secondary border-opacity-25">
                <h5 class="modal-title text-white" id="trailerModalLabel">
                    <i class="bi bi-play-circle text-gold me-2"></i><span id="trailerModalTitleText">Official Movie Trailer</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <div class="ratio ratio-16x9 bg-black">
                    <iframe id="trailerVideoFrame" src="" title="Movie Trailer" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Bootstrap 5.3.3 Bundle with Popper -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>

<!-- Global Main JS -->
<script src="<?= asset_url('js/main.js') ?>"></script>

<!-- Smart Movie Search & TMDB JS -->
<script src="<?= asset_url('js/movie-search.js') ?>"></script>

<?php if (isset($extraJs)): ?>
    <?= $extraJs ?>
<?php endif; ?>

</body>
</html>
