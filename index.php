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
        .hero {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 100px 0;
            text-align: center;
        }

        .hero h1 {
            font-size: 3em;
            margin-bottom: 20px;
        }

        .hero p {
            font-size: 1.2em;
            margin-bottom: 40px;
            max-width: 600px;
            margin-left: auto;
            margin-right: auto;
        }

        .cta-buttons {
            display: flex;
            justify-content: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .features {
            padding: 80px 0;
            background-color: #f8f9fa;
        }

        .features h2 {
            text-align: center;
            margin-bottom: 50px;
            color: #333;
        }

        .features-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 30px;
            max-width: 1200px;
            margin: 0 auto;
        }

        .feature-card {
            background: white;
            padding: 30px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            text-align: center;
        }

        .feature-card h3 {
            color: #007bff;
            margin-bottom: 15px;
        }

        .store-activities {
            max-width: 900px;
            margin: 40px auto 0;
            padding: 28px 32px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }

        .store-activities h3 {
            margin-top: 0;
            color: #333;
        }

        .store-activities ul {
            margin-bottom: 0;
            padding-left: 24px;
            line-height: 1.8;
        }

        .about {
            padding: 80px 0;
        }

        .about h2 {
            text-align: center;
            margin-bottom: 30px;
        }

        .about-content {
            max-width: 800px;
            margin: 0 auto;
            text-align: center;
            line-height: 1.6;
        }

        @media (max-width: 768px) {
            .hero {
                padding: 60px 0;
            }

            .hero h1 {
                font-size: 2em;
            }

            .hero p {
                font-size: 1.1em;
            }

            .cta-buttons {
                flex-direction: column;
                align-items: center;
                gap: 10px;
            }

            .features {
                padding: 40px 0;
            }

            .features h2 {
                margin-bottom: 30px;
            }

            .features-grid {
                gap: 20px;
            }

            .feature-card {
                padding: 20px;
            }

            .about {
                padding: 40px 0;
            }
        }

        @media (max-width: 480px) {
            .hero {
                padding: 40px 0;
            }

            .hero h1 {
                font-size: 1.5em;
            }

            .hero p {
                font-size: 1em;
            }

            .features {
                padding: 20px 0;
            }

            .about {
                padding: 20px 0;
            }

            .feature-card h3 {
                font-size: 1.1em;
            }
        }
    </style>
</head>
<body>
    <nav class="nav">
        <div class="container">
            <img src="<?php echo htmlspecialchars($companyLogoPath); ?>" alt="Company logo" style="height: 48px; max-width: 120px; object-fit: contain;">
            <h1><?php echo htmlspecialchars($companyName); ?></h1>
            <button class="hamburger" aria-label="Toggle menu">
                <span></span>
                <span></span>
                <span></span>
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
                <a href="login.php" class="btn" style="background-color: #28a745; color: white;">Admin Login</a>
                <a href="login.php" class="btn" style="background-color: #6f42c1; color: white;">BOSS (CEO) Login</a>
                <a href="login.php" class="btn" style="background-color: #fd7e14; color: white;">Secretary Login</a>
                <a href="login.php" class="btn" style="background-color: #ffc107; color: black;">Employee Login</a>
                <a href="login.php" class="btn" style="background-color: #17a2b8; color: white;">Production Manager</a>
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

            if (hamburger && navLinks) {
                hamburger.addEventListener('click', function() {
                    hamburger.classList.toggle('active');
                    navLinks.classList.toggle('active');
                });

                // Close menu when clicking outside
                document.addEventListener('click', function(event) {
                    if (!hamburger.contains(event.target) && !navLinks.contains(event.target)) {
                        hamburger.classList.remove('active');
                        navLinks.classList.remove('active');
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
