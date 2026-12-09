# Project Directory Structure

```
/desh_business/
├── index.php                    # Main homepage
├── setup-laragon.bat            # Click-to-run Laragon setup for Windows
├── setup-laragon.ps1            # Configures the local HTTPS host and certificate
├── login.php                    # User login page
├── logout.php                   # Logout script
├── register.php                 # User registration (for customers)
├── install.php                  # Local database and administrator setup
├── config/
│   └── database.php             # Generated database configuration (not committed)
├── admin/
│   ├── dashboard.php            # Admin dashboard
│   ├── products.php             # Product management
│   ├── suppliers.php            # Supplier management
│   ├── purchases.php            # Purchase management
│   ├── inventory.php            # Inventory management
│   ├── workers.php              # Worker management
│   ├── production.php           # Production management
│   ├── supplies.php             # Supply management
│   ├── sales.php                # Sales management
│   ├── payments.php             # Worker payments
│   ├── reports.php              # Financial reports
│   └── users.php                # User management
├── customer/
│   ├── dashboard.php            # Customer dashboard
│   ├── products.php             # View available products
│   ├── orders.php               # Place and view orders
│   ├── order_history.php        # Order history
│   └── profile.php              # Customer profile
├── includes/
│   ├── db_connect.php           # Database connection
│   ├── functions.php            # Common functions
│   ├── header.php               # HTML header include
│   ├── footer.php               # HTML footer include
│   ├── auth.php                 # Authentication functions
│   └── mailer.php               # PHPMailer configuration
├── css/
│   ├── style.css                # Main stylesheet
│   ├── admin.css                # Admin-specific styles
│   └── customer.css             # Customer-specific styles
├── js/
│   ├── script.js                # Main JavaScript
│   ├── validation.js            # Form validation
│   └── charts.js                # Chart libraries for reports
├── images/
│   ├── logo.png                 # Company logo
│   ├── products/                # Product images
│   └── icons/                   # UI icons
├── PHPMailer/                   # PHPMailer library (existing)
├── database_schema.md           # Database schema documentation
├── project_structure.md         # This file
└── README.md                    # Project documentation
```

## Directory Explanations

- **Root Level**: Main entry points and authentication
- **admin/**: All admin functionality pages
- **customer/**: Customer-facing pages
- **includes/**: Reusable PHP includes and configurations
- **css/**: Stylesheets for different sections
- **js/**: JavaScript files for interactivity
- **images/**: Static image assets
- **PHPMailer/**: Email functionality library

## Security Considerations
- Admin pages should check for admin role
- Customer pages should check for customer/worker role
- All pages should include authentication checks
- Use prepared statements for database queries
- Sanitize user inputs

## Navigation Flow
- index.php -> login.php (if not logged in)
- login.php -> admin/dashboard.php or customer/dashboard.php (based on role)
- Admin can access all admin pages
- Customers can access customer pages
- Workers can access relevant pages (to be defined)