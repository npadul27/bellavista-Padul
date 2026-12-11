<?php
require_once 'config/db.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bella Vista Dining | Welcome</title>

    <link rel="stylesheet" href="assets/css/style.css">

    <style>
    .nav-links a.btn-primary:hover,
    .btn-primary:hover {
        background: #d69a42;
        color: #000000 !important;
        transform: translateY(-2px);
    }

    .nav-links a.bv-logout-btn {
        color: #dc2626 !important;
        font-weight: 600;
    }
    .nav-links a.bv-logout-btn:hover {
        color: #991b1b !important;
    }

    .about-image {
        width: fit-content;
        max-width: 100%;
        height: fit-content;
        padding: 0;
        margin: 0 auto;
        background: transparent;
        border-radius: 12px;
        overflow: hidden;
        line-height: 0;
    }

    .about-image img {
        display: block;
        width: 100%;
        max-width: 100%;
        height: auto;
        border-radius: 12px;
    }
    </style>
</head>
<body>

    <!-- Navigation Bar -->
    <header class="navbar">
        <div class="container navbar-content">

            <a href="index.php" class="logo">
                BELLA <span>VISTA</span>
            </a>

            <nav class="nav-links">
                <a href="index.php">Home</a>
                <a href="#about">About</a>
                <a href="#services">Services</a>
                <a href="#contact">Contact</a>
                <a href="reserve.php" class="btn btn-primary">
                    Reserve a Table
                </a>
                <a href="logout.php" class="bv-logout-btn">Logout</a>
            </nav>

        </div>
    </header>

    <!-- Hero Section -->
    <section class="hero">
        <div class="container">
            <div class="hero-content">

                <p class="subtitle">WELCOME TO BELLA VISTA DINING</p>

                <h1>Experience Great Food and Memorable Moments</h1>

                <p>
                    Enjoy delicious meals, comfortable dining,
                    and a welcoming atmosphere with family and friends.
                </p>

                <a href="reserve.php" class="btn btn-primary">
                    Book Your Table
                </a>

            </div>
        </div>
    </section>

    <!-- About Section -->
    <section class="section" id="about">
        <div class="container about-content">

            <div>
                <h2>Discover Bella Vista</h2>

                <p>
                    Bella Vista Dining offers a welcoming dining
                    experience inspired by fresh ingredients and
                    carefully prepared dishes.

                    Whether you are dining with family, friends,
                    or colleagues, we aim to make every visit
                    comfortable and memorable.
                </p>
            </div>

            <div class="about-image">
                <img src="assets/images/interior.jpg" alt="Bella Vista Dining Interior">
            </div>

        </div>
    </section>

    <!-- Services Section -->
    <section class="section" id="services">
        <div class="container">

            <div class="section-heading">
                <h2>Our Dining Experience</h2>
                <p>Choose the dining experience that suits your occasion.</p>
            </div>

            <div class="info-card">
                <h3>Table Reservations</h3>
                <p>
                    Reserve your preferred table and dining schedule
                    before visiting our restaurant.
                </p>
            </div>

            <br>

            <div class="info-card">
                <h3>Food Pre-Ordering</h3>
                <p>
                    Browse our menu and select your preferred dishes
                    ahead of your reservation.
                </p>
            </div>

            <br>

            <div class="info-card">
                <h3>Private Dining</h3>
                <p>
                    Enjoy a more private dining experience with
                    our available family and VIP rooms.
                </p>
            </div>

        </div>
    </section>

    <!-- Contact Section -->
    <section class="section" id="contact">
        <div class="container section-heading">
            <h2>Visit Bella Vista</h2>
            <p>
                We are open Tuesday to Sunday, from 10:00 AM to 10:00 PM.
            </p>
            <p>Monday: Closed</p>
        </div>
    </section>

    <!-- Footer -->
    <footer class="footer">
        <div class="container">
            <div class="footer-grid">
                <div class="footer-col">
                    <a href="index.php" class="footer-brand-logo">
                        <span class="footer-brand-mark" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"></path>
                                <path d="M7 2v20"></path>
                                <path d="M21 15V2v0a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"></path>
                            </svg>
                        </span>
                        <span>BELLA <span>VISTA</span></span>
                    </a>
                    <p class="footer-brand-desc">
                        Thoughtful dining, pre-ordered favorites, and private rooms crafted for memorable gatherings.
                    </p>
                </div>

                <div class="footer-col">
                    <h4>Direct Contact</h4>
                    <ul class="footer-contact-list">
                        <li class="footer-contact-item">
                            <span class="footer-icon-badge" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect width="20" height="16" x="2" y="4" rx="2"></rect>
                                    <path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"></path>
                                </svg>
                            </span>
                            <a href="mailto:reservations@bellavistadining.ph">reservations@bellavistadining.ph</a>
                        </li>

                        <li class="footer-contact-item">
                            <span class="footer-icon-badge" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path>
                                </svg>
                            </span>
                            <a href="tel:+639171234567">+63 917 123 4567</a>
                        </li>
                    </ul>
                </div>

                <div class="footer-col">
                    <h4>Social Media</h4>
                    <ul class="footer-contact-list">
                        <li class="footer-contact-item">
                            <span class="footer-icon-badge" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor">
                                    <path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path>
                                </svg>
                            </span>
                            <a href="https://facebook.com" target="_blank" rel="noopener noreferrer">@bellavistadining.ph</a>
                        </li>

                        <li class="footer-contact-item">
                            <span class="footer-icon-badge" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect width="20" height="20" x="2" y="2" rx="5" ry="5"></rect>
                                    <path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path>
                                    <line x1="17.5" x2="17.51" y1="6.5" y2="6.5"></line>
                                </svg>
                            </span>
                            <a href="https://instagram.com" target="_blank" rel="noopener noreferrer">@bellavistadining.ph</a>
                        </li>
                    </ul>
                </div>

            <div class="footer-bottom">
                <p>
                    &copy; <?php echo date("Y"); ?>
                    Bella Vista Dining. All Rights Reserved.
                </p>
                <p>Batangas, Philippines</p>
            </div>
        </div>
    </footer>

    <?php
    $bvShowNotifNav = false;
    include __DIR__ . '/customer_notif.php';
    ?>

</body>
    <script src="assets/js/main.js"></script>

</html>