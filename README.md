# Desh Business Management System

A comprehensive web-based business management system built with PHP, MySQL, HTML, CSS, and JavaScript.

## Features

### Admin Features
- **Product Management**: Add, edit, delete products with pricing and inventory tracking
- **Supplier Management**: Manage suppliers and their contact information
- **Purchase Management**: Record purchases from suppliers and update inventory
- **Sales Management**: View sales transactions and manage customer orders
- **Worker Management**: Manage employees and their information
- **Inventory Management**: Track product stock levels and locations
- **Production Management**: Manage production processes from available materials
- **Financial Reports**: Generate income statements and balance sheets
- **User Management**: Manage system users and roles

### Customer Features
- **Product Browsing**: View available products with prices and stock
- **Order Placement**: Place orders for products online
- **Order History**: View past orders and receipts
- **Account Management**: Manage personal account information

### Employee Features
- **Sales Recording**: Record in-store sales transactions with customer details
- **Sales History**: View recent sales transactions and performance
- **Profile Management**: Update personal information and change password
- **Dashboard**: Overview of sales performance and quick actions

## Technology Stack

- **Backend**: PHP 7+
- **Database**: MySQL
- **Frontend**: HTML5, CSS3, JavaScript
- **Email**: PHPMailer for notifications
- **Server**: Laragon (Windows) / Apache with PHP and MySQL

## Installation

### Windows desktop app (Electron)

The Electron desktop app opens the hosted application at
`https://business.shadowsupplyglobal.com/desh_business/`. It requires an
internet connection and does not install or run the PHP/MySQL server locally.

To build the Windows installer from this folder:

1. Install Node.js 22.12 or later.
2. Run `npm install`.
3. Download Microsoft's latest x64 Visual C++ 2015-2022 Redistributable from
   `https://aka.ms/vs/17/release/vc_redist.x64.exe` and save it as
   `build/prerequisites/VC_redist.x64.exe`.
4. Run `npm run dist`.
5. Install `release/DeshBusiness-Setup-1.0.0.exe`.

The installer creates Start Menu and desktop shortcuts. Same-site application
pages stay inside the app; off-site HTTP(S) links open in the default browser.
The installer also bundles Microsoft's x64 Visual C++ 2015-2022 Redistributable
and installs it when it is not already present.

### Local server installation (Laragon)

1. **Prerequisites**:
   - Laragon with Apache, PHP, and MySQL installed on the computer
   - PHP 7.4 or higher with PDO MySQL enabled
   - MySQL 5.7 or higher

2. **Setup**:
   - Copy the project folder to the computer
   - Double-click `setup-laragon.bat` and approve the Windows administrator prompt. It detects Laragon, copies the project into `www` if needed, configures Apache for HTTP on `localhost`, validates Apache, restarts it, and opens the installer
   - If Laragon is installed in a non-standard folder, enter its path when asked
   - Start MySQL in Laragon if it is not already running
   - Enter the MySQL connection details and choose an administrator username, email, and password
   - The installer creates the database and application tables, then saves the connection in `config/database.php`
   - Sign in using the administrator credentials you chose; the installer does not create a default password

3. **Configuration**:
   - To change the database connection later, edit `config/database.php`
   - Configure email settings in `includes/mailer.php` for notifications

4. **Access the Application**:
   - Main site: `http://localhost`
   - Admin login with the credentials created during setup
   - Customer registration available on the login page

Use these steps on each laptop or desktop. The setup configures Apache to serve the project on `http://localhost`, backs up changed hosts and vhost files, does not overwrite an existing project when copying, and reports conflicts instead of replacing unrelated Apache configuration. The database installer is restricted to the computer hosting the project, does not drop existing tables, and locks itself after saving the database configuration. Remove `install.php` after a successful installation.

### Laragon HTTPS

The click-to-run setup serves the local `.test` hostname over HTTPS. Its local
certificate is trusted only on the Windows user account that ran setup; run the
setup separately on every computer that hosts the project.

## Database Schema

The system uses the following main tables:
- `users`: User accounts and roles
- `products`: Product catalog
- `suppliers`: Supplier information
- `purchases`: Purchase transactions
- `inventory`: Stock tracking
- `workers`: Employee information
- `sales`: Sales transactions
- `orders`: Customer orders
- `order_items`: Order line items
- `payments`: Worker payments
- `production`: Production records
- `supplies`: Supply chain tracking
- `receipts`: Customer receipts
- `financial_reports`: Generated reports

## Usage

### For Administrators
1. Login with admin credentials
2. Use the dashboard to overview business metrics
3. Manage products, suppliers, and inventory
4. Process orders and manage sales
5. Generate financial reports
6. Manage workers and payments

### For Customers
1. Register a new account or login
2. Browse available products
3. Place orders for desired products
4. View order history and receipts
5. Manage account information

### For Employees
1. Login with employee credentials provided by admin
2. Record sales transactions for walk-in customers
3. View recent sales and performance metrics
4. Update personal profile and password
5. Access sales dashboard for quick actions

## Security Features

- Password hashing with bcrypt
- Session-based authentication
- Role-based access control
- Input sanitization and prepared statements
- CSRF protection on forms

## Email Notifications

The system sends email notifications for:
- Order confirmations to customers
- New order alerts to administrators
- Password reset (if implemented)

Configure SMTP settings in `includes/mailer.php` to enable email functionality.

## File Structure

```
desh_business/
├── index.php              # Main entry point
├── login.php              # User login
├── register.php           # Customer registration
├── logout.php             # Logout script
├── setup_database.php     # Database setup script
├── admin/                 # Admin pages
├── customer/              # Customer pages
├── worker/                # Employee pages
├── includes/              # Shared includes
├── css/                   # Stylesheets
├── js/                    # JavaScript files
├── images/                # Static images
├── PHPMailer/             # Email library
└── README.md             # This file
```

## Contributing

1. Fork the repository
2. Create a feature branch
3. Make your changes
4. Test thoroughly
5. Submit a pull request

## License

This project is open source and available under the MIT License.

### Software activation keys

Administrators can generate a signed activation key from the browser at `tools/issue_license.php` after signing in. The first issuance creates an RSA signing keypair. The private key is stored outside the web project under the web server user's application-data directory (or `~/.config/desh-business` where `APPDATA` is unavailable); the matching public key is saved as `config/license_public.pem`. Keep a secure backup of the private key: losing it prevents issuing further keys, and replacing it invalidates keys signed by the previous one. The issuer remains available from the CLI: `php tools/issue_license.php YYYY-MM-DD "Licensed To"`. `DESH_LICENSE_PRIVATE_KEY` can select an existing private key stored outside the web project.

## Support

For support or questions, please contact the development team or create an issue in the repository.