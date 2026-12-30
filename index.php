<?php
require_once 'includes/auth.php';
require_once 'includes/company_helper.php';
require_once 'includes/db_connect.php';
$company = getCompanyInfo($pdo);
$companyLogoPath = getCompanyLogoPath($company);
$companyName = trim((string) ($company['company_name'] ?? '')) ?: 'Gods Firm Ltd';

if (isLoggedIn()) {
    // Redirect based on role
    if (hasRole('admin')) {
        header('Location: admin/dashboard.php');
    } elseif (hasRole('sales_agent')) {
        header('Location: worker/sales.php');
    } elseif (hasRole('production_manager')) {
        header('Location: production_manager/dashboard.php');
    } elseif (hasRole('worker')) {
        header('Location: worker/dashboard.php');
    } else {
        header('Location: customer/dashboard.php');
    }
    exit();
}
// If not logged in, show the landing page (no redirect)
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($companyName); ?> - Roofing Sheets &amp; Building Materials</title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo filemtime(__DIR__ . '/css/style.css'); ?>">
    <style>
        body.landing-page {
            background: #f7f8fb;
            color: #17233c;
            font-family: Arial, sans-serif;
        }

        .landing-page .nav {
            height: 74px;
            margin: 0;
            padding: 0;
            background: #17233c;
            border-bottom: 1px solid #17233c;
            color: #ffffff;
            box-shadow: 0 2px 10px rgba(24, 34, 58, 0.18);
            z-index: 20;
        }

        .landing-page .nav .container {
            max-width: 1180px;
            height: 74px;
            margin: 0 auto;
            padding: 0 20px;
            flex-wrap: nowrap;
        }

        .landing-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 210px;
        }

        .landing-brand img {
            width: 44px !important;
            height: 44px !important;
            border-radius: 8px;
            object-fit: contain !important;
        }

        .landing-brand h1 {
            max-width: 180px;
            margin: 0;
            color: #ffffff;
            font-size: 20px;
            line-height: 1.05;
        }

        .landing-page .nav-links {
            align-items: center;
            margin-left: auto;
        }

        .landing-page .nav-links li {
            margin: 0 0 0 6px;
        }

        .landing-page .landing-mobile-actions {
            display: none;
        }

        .landing-page .landing-mobile-close {
            display: none;
        }

        .landing-page .nav-links a {
            display: inline-flex;
            min-height: 40px;
            align-items: center;
            padding: 8px 15px;
            border-radius: 6px;
            color: #ffffff;
            font-weight: 700;
        }

        .landing-page .nav-links a:hover,
        .landing-page .nav-links a:focus {
            background: #fff4c9;
            color: #17233c;
        }

        .landing-page .hamburger span {
            width: 24px;
            height: 3px;
            margin: 2px 0;
            border-radius: 3px;
            background: #ffffff;
        }

        .landing-page .hero {
            min-height: 430px;
            padding: 64px 0;
            background:
                linear-gradient(90deg, rgba(248, 250, 252, 0.98) 0%, rgba(248, 250, 252, 0.92) 39%, rgba(248, 250, 252, 0.2) 66%, rgba(248, 250, 252, 0.05) 100%),
                url("uploads/products/dfe94630465cde80fa58c280bf187b2b.png") center right / cover no-repeat;
            color: #17233c;
            text-align: left;
        }

        .landing-page .hero .container {
            max-width: 1180px;
            margin: 0 auto;
            padding: 0 20px;
        }

        .landing-page .hero h1 {
            max-width: 620px;
            margin: 0 0 16px;
            color: #17233c;
            font-size: clamp(38px, 5vw, 58px);
            line-height: 1.02;
            letter-spacing: -1.5px;
        }

        .landing-page .hero p {
            max-width: 560px;
            margin: 0 0 28px;
            color: #3f4a5f;
            font-size: 17px;
            line-height: 1.55;
        }

        .landing-page .cta-buttons {
            display: flex;
            max-width: 700px;
            justify-content: flex-start;
            gap: 8px;
            flex-wrap: wrap;
        }

        .landing-page .cta-buttons .btn {
            min-height: 44px;
            border-radius: 7px;
            box-shadow: 0 7px 18px rgba(20, 37, 70, 0.12) !important;
        }

        .landing-page .cta-buttons .btn-primary,
        .landing-page .cta-buttons .btn-secondary {
            background: #f8b500 !important;
            color: #17233c !important;
        }

        .landing-page .cta-buttons .btn:not(.btn-primary):not(.btn-secondary):not(.admin-login):not(.boss-login):not(.secretary-login):not(.employee-login):not(.production-login):not(.production-sales-login):not(.branch-login) {
            background: #17233c !important;
        }

        .landing-page .cta-buttons .admin-login {
            background: #28a745 !important;
            color: #ffffff !important;
        }

        .landing-page .cta-buttons .boss-login {
            background: #6f42c1 !important;
            color: #ffffff !important;
        }

        .landing-page .cta-buttons .secretary-login {
            background: #fd7e14 !important;
            color: #ffffff !important;
        }

        .landing-page .cta-buttons .employee-login {
            background: #ffc107 !important;
            color: #17233c !important;
        }

        .landing-page .cta-buttons .production-login {
            background: #17a2b8 !important;
            color: #ffffff !important;
        }

        .landing-page .cta-buttons .production-sales-login {
            background: #6c757d !important;
            color: #ffffff !important;
        }

        .landing-page .cta-buttons .branch-login {
            background: #0d6efd !important;
            color: #ffffff !important;
        }

        .landing-page .features {
            padding: 38px 20px 42px;
            background: #ffffff;
        }

        .landing-page .features .container {
            max-width: 1180px;
            margin: 0 auto;
            padding: 0;
        }

        .landing-page .features h2 {
            display: table;
            margin: 0 auto 24px;
            color: #17233c;
            font-size: 26px;
        }

        .landing-page .features h2::before,
        .landing-page .features h2::after {
            content: "";
            display: inline-block;
            width: 52px;
            height: 2px;
            margin: 0 12px 7px 12px;
            background: #f8b500;
        }

        .landing-page .features-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            max-width: 1180px;
            margin: 0 auto;
        }

        .landing-page .feature-card {
            min-height: 240px;
            padding: 24px 22px;
            border: 1px solid #edf0f5;
            border-radius: 12px;
            background: #ffffff;
            box-shadow: 0 8px 24px rgba(24, 34, 58, 0.08);
            text-align: center;
        }

        .landing-page .feature-card:nth-child(1) {
            background:
                linear-gradient(180deg, rgba(255,255,255,0.05), #fff 72%),
                url("uploads/products/dfe94630465cde80fa58c280bf187b2b.png") center 36% / cover no-repeat;
        }

        .landing-page .feature-card:nth-child(2) {
            background:
                linear-gradient(180deg, rgba(255,255,255,0.05), #fff 72%),
                url("uploads/products/c3c71a51a1cdf925116b5586ef944451.png") center 36% / cover no-repeat;
        }

        .landing-page .feature-card:nth-child(3) {
            background:
                linear-gradient(180deg, rgba(255,255,255,0.05), #fff 72%),
                url("uploads/products/3e3f20d6a25c6b60d6a79206424d0fed.png") center 36% / cover no-repeat;
        }

        .landing-page .feature-card h3 {
            margin: 170px 0 6px;
            color: #17233c;
            font-size: 18px;
        }

        .landing-page .feature-card p {
            margin: 0;
            color: #626b7a;
            font-size: 14px;
        }

        .landing-page .store-activities {
            max-width: 1180px;
            margin: 22px auto 0;
            padding: 24px 28px;
            border: 1px solid #edf0f5;
            border-radius: 12px;
            background: #f7f9fc;
            box-shadow: none;
        }

        .landing-page .store-activities h3 {
            margin: 0 0 12px;
            color: #17233c;
        }

        .landing-page .store-activities ul {
            columns: 2;
            column-gap: 40px;
            margin: 0;
            padding-left: 20px;
            line-height: 1.9;
        }

        .landing-page .about {
            padding: 44px 20px;
            background: #f7f8fb;
        }

        .landing-page .about .container {
            max-width: 1180px;
            margin: 0 auto;
            padding: 0;
        }

        .landing-page .about h2 {
            margin-bottom: 18px;
            color: #17233c;
            text-align: center;
        }

        .landing-page .about .container > div {
            max-width: 800px !important;
            margin: 0 auto !important;
            padding: 24px 28px;
            border: 1px solid #edf0f5;
            border-radius: 12px;
            background: #ffffff;
            line-height: 1.7;
        }

        .landing-page footer {
            background: #17233c !important;
            border-top: 4px solid #f8b500;
        }

        @media (max-width: 900px) {
            .landing-page .hero {
                min-height: 390px;
                background:
                    linear-gradient(90deg, rgba(248, 250, 252, 0.97) 0%, rgba(248, 250, 252, 0.82) 58%, rgba(248, 250, 252, 0.2) 100%),
                    url("uploads/products/dfe94630465cde80fa58c280bf187b2b.png") 58% center / cover no-repeat;
            }

            .landing-page .features-grid {
                grid-template-columns: repeat(3, minmax(220px, 1fr));
                overflow-x: auto;
                padding-bottom: 8px;
            }

            .landing-page .store-activities ul {
                columns: 1;
            }
        }

        @media (max-width: 900px) {
            .landing-page .nav {
                height: 68px;
                z-index: 1200;
            }

            .landing-page .nav .container {
                height: 68px;
                padding: 0 14px;
            }

            .landing-page .hamburger {
                position: fixed !important;
                top: 50% !important;
                left: 0 !important;
                right: auto !important;
                z-index: 1302 !important;
                display: flex !important;
                width: 32px !important;
                height: 58px !important;
                align-items: center;
                justify-content: center;
                border: 1px solid #343a40 !important;
                border-left: 0 !important;
                border-radius: 0 6px 6px 0;
                background: #212529 !important;
                color: #ffffff !important;
                transform: translateY(-50%) !important;
                box-shadow: 2px 0 8px rgba(0, 0, 0, 0.35);
            }

            .landing-page .hamburger span {
                display: none;
            }

            .landing-page .hamburger .menu-icon {
                display: block !important;
                color: #ffffff;
                font-size: 22px;
                font-weight: 800;
                line-height: 1;
            }

            .landing-brand {
                min-width: 0;
            }

            .landing-brand h1 {
                max-width: 150px;
                font-size: 17px;
            }

            .landing-page .nav-links {
                position: fixed;
                z-index: 1199;
                top: 0;
                right: auto;
                bottom: 0;
                left: 0;
                width: min(270px, 86vw);
                height: 100dvh;
                overflow-y: auto;
                align-items: stretch;
                margin: 0;
                padding: 20px 0;
                background: #ffffff;
                border-right: 1px solid #e5e7eb;
                box-shadow: 4px 0 16px rgba(0, 0, 0, 0.3);
                display: none;
            }

            .landing-page .nav-links.active {
                display: flex;
            }

            .landing-page .nav-links a {
                color: #414754;
            }

            .landing-page .nav-links li {
                width: 100%;
                margin: 0;
            }

            .landing-page .landing-mobile-close {
                display: flex;
                justify-content: flex-end;
            }

            .landing-page .landing-mobile-close button {
                width: auto;
                min-height: 36px;
                padding: 6px 10px;
                border: 1px solid rgba(255, 255, 255, 0.55);
                border-radius: 6px;
                background: transparent;
                color: #ffffff;
                font: inherit;
                font-weight: 700;
            }

            .landing-page .nav-links li a {
                width: 100%;
                min-height: 44px;
                justify-content: flex-start;
                padding: 12px 20px;
                border-bottom: 1px solid #f1f2f4;
                border-radius: 0;
                text-align: left;
            }

            .landing-page .landing-mobile-actions {
                display: grid;
                gap: 8px;
                width: 100%;
                padding: 12px 20px 0;
            }

            .landing-page .landing-mobile-actions a {
                width: 100%;
                min-height: 42px;
                background: #f8b600 !important;
                color: #20242d !important;
                border: 0;
                border-radius: 6px;
                white-space: normal;
                text-align: center;
                justify-content: center;
            }

            .landing-page .cta-buttons {
                display: none;
            }

            .landing-page .hero {
                min-height: 430px;
                padding: 52px 0;
                background:
                    linear-gradient(180deg, rgba(248, 250, 252, 0.98) 0%, rgba(248, 250, 252, 0.88) 64%, rgba(248, 250, 252, 0.48) 100%),
                    url("uploads/products/dfe94630465cde80fa58c280bf187b2b.png") center / cover no-repeat;
            }

            .landing-page .hero h1 {
                max-width: 520px;
                font-size: 40px;
            }

            .landing-page .hero p {
                max-width: 500px;
            }

            .landing-page .features h2::before,
            .landing-page .features h2::after {
                width: 28px;
            }
        }

        @media (max-width: 480px) {
            .landing-brand img {
                width: 38px !important;
                height: 38px !important;
            }

            .landing-brand h1 {
                max-width: 120px;
                font-size: 14px;
            }

            .landing-page .hero {
                min-height: 480px;
                padding: 42px 0;
            }

            .landing-page .hero h1 {
                font-size: 34px;
            }

            .landing-page .hero p {
                font-size: 15px;
            }

            .landing-page .cta-buttons .btn {
                width: 100%;
                padding: 8px 10px;
                font-size: 13px;
            }

            .landing-page .features {
                padding: 30px 14px;
            }

            .landing-page .features h2 {
                font-size: 21px;
            }

            .landing-page .features h2::before,
            .landing-page .features h2::after {
                display: none;
            }

            .landing-page .store-activities {
                padding: 20px 18px;
            }
        }
    </style>
</head>
<body class="landing-page">
    <div class="buildmart-utility-bar">
        <div>Delivery &amp; Building Services</div>
        <div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div>
    </div>
    <nav class="nav">
        <div class="container">
            <div class="landing-brand">
                <img src="<?php echo htmlspecialchars($companyLogoPath); ?>" alt="Company logo">
                <h1><?php echo htmlspecialchars($companyName); ?></h1>
            </div>
            <button class="hamburger" aria-label="Open menu">
                <span class="menu-icon">&gt;</span>
            </button>
            <ul class="nav-links">
                <li><a href="#features">Features</a></li>
                <li><a href="#about">About</a></li>
                <li><a href="login.php">Login</a></li>
                
            </ul>
        </div>
    </nav>

    <section class="hero">
        <div class="container">
            <h1>Welcome to <?php echo htmlspecialchars($companyName); ?></h1>
            <p>Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials. Visit us at Meta Quarters (behind crystal hotel) or call +237 674 290 419 / 652 462 625 / 673 689 292.</p>
            <div class="cta-buttons">
                
                <a href="login.php" class="btn btn-secondary">Customer Login</a>
                <a href="login.php" class="btn admin-login">Admin Login</a>
                <a href="login.php" class="btn boss-login">BOSS (CEO) Login</a>
                <a href="login.php" class="btn secretary-login">Secretary Login</a>
                <a href="login.php" class="btn employee-login">Employee Login</a>
                <a href="login.php" class="btn production-login">Production Manager</a>
                <a href="login.php" class="btn production-sales-login">Production / Sales Delivery Manager</a>
                <a href="branch/login.php" class="btn branch-login">Branch Login</a>
                <a href="setup_download.php" class="btn btn-primary">Download the App</a>
            </div>
        </div>
    </section>

    <section id="features" class="features">
        <div class="container">
            <h2>Our Products &amp; Services</h2>
            <div class="features-grid">
                <div class="feature-card">
                    <h3>Roofing Sheets</h3>
                    <p>Roofing sheets available in different qualities and thicknesses.</p>
                </div>
                <div class="feature-card">
                    <h3>Roofing Accessories</h3>
                    <p>Accessories for roofing projects, with a choice of qualities and thicknesses.</p>
                </div>
                <div class="feature-card">
                    <h3>Building Materials</h3>
                    <p>Building materials for your construction needs.</p>
                </div>
            </div>
            <div class="store-activities">
                <h3>What We Do</h3>
                <ul>
                    <li>Supply roofing sheets in a range of qualities and thicknesses.</li>
                    <li>Provide roofing accessories for building and roof repair projects.</li>
                    <li>Supply building materials for construction and renovation.</li>
                    <li>Help customers find suitable products for their project needs.</li>
                    <li>Process customer purchases and provide receipts.</li>
                    <li>Track product stock and replenish supplies through supplier purchases.</li>
                </ul>
            </div>
        </div>
    </section>

    <section id="about" class="about">
        <div class="container">
            <h2>About <?php echo htmlspecialchars($companyName); ?></h2>
            <div style="max-width: 800px; margin: 0 auto; text-align: left;">
                <p><?php echo htmlspecialchars($companyName); ?> deals in roofing sheets, accessories of all qualities and thickness, and building materials.</p>
                <?php if (!empty($company['address'])): ?>
                    <p><strong>Address:</strong> <?php echo nl2br(htmlspecialchars($company['address'])); ?></p>
                <?php endif; ?>
                <?php if (!empty($company['contact_info'])): ?>
                    <p><strong>Contact:</strong> <?php echo htmlspecialchars($company['contact_info']); ?></p>
                <?php endif; ?>
                <?php if (!empty($company['registration_name'])): ?>
                    <p><strong>Registered Name:</strong> <?php echo htmlspecialchars($company['registration_name']); ?></p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <footer style="background-color: #343a40; color: white; text-align: center; padding: 30px 0;">
        <div class="container">
            <p>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($companyName); ?>. All rights reserved.</p>
        </div>
    </footer>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const hamburger = document.querySelector('.hamburger');
            const navLinks = document.querySelector('.nav-links');
            const heroActions = document.querySelector('.landing-page .cta-buttons');

            if (hamburger && navLinks) {
                const syncMobileActions = function() {
                    const existing = navLinks.querySelector('.landing-mobile-actions');
                    if (window.matchMedia('(max-width: 900px)').matches) {
                        if (!existing && heroActions) {
                            const actions = document.createElement('li');
                            actions.className = 'landing-mobile-actions';

                            heroActions.querySelectorAll('a').forEach(function(link) {
                                actions.appendChild(link.cloneNode(true));
                            });

                            navLinks.appendChild(actions);
                        }
                    } else if (existing) {
                        existing.remove();
                        hamburger.classList.remove('active');
                        navLinks.classList.remove('active');
                        hamburger.querySelector('.menu-icon').textContent = '>';
                        hamburger.setAttribute('aria-label', 'Open menu');
                    }
                };

                syncMobileActions();
                window.addEventListener('resize', syncMobileActions);

                hamburger.addEventListener('click', function() {
                    const isOpen = navLinks.classList.toggle('active');
                    hamburger.classList.toggle('active', isOpen);
                    hamburger.querySelector('.menu-icon').textContent = isOpen ? '<' : '>';
                    hamburger.setAttribute('aria-label', isOpen ? 'Close menu' : 'Open menu');
                });

                document.addEventListener('keydown', function(event) {
                    if (event.key === 'Escape') {
                        hamburger.classList.remove('active');
                        navLinks.classList.remove('active');
                        hamburger.querySelector('.menu-icon').textContent = '>';
                        hamburger.setAttribute('aria-label', 'Open menu');
                    }
                });

                // Close menu when clicking outside
                document.addEventListener('click', function(event) {
                    if (!hamburger.contains(event.target) && !navLinks.contains(event.target)) {
                        hamburger.classList.remove('active');
                        navLinks.classList.remove('active');
                        hamburger.querySelector('.menu-icon').textContent = '>';
                        hamburger.setAttribute('aria-label', 'Open menu');
                    }
                });
            }
        });
    </script>

    <style>
        @media (max-width: 768px) {
            footer {
                padding: 20px 0;
            }
        }

        @media (max-width: 480px) {
            footer {
                padding: 10px 0;
            }

            footer p {
                font-size: 14px;
            }
        }
    </style>
</body>
</html>
