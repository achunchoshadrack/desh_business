# DESH Business – Branch Module (Integration Package)

This package is an **add-on** for the uploaded DESH Business Management System. It does not overwrite or modify the main application. It adds a central branch registry, separate MySQL databases per branch, branch login, role isolation, and starter branch operations.

## Important compatibility note

The uploaded project uses PHP + PDO/MySQL, `config/database.php`, `includes/auth.php`, and these actual role names: `admin`, `boss_ceo`, `secretary`, `production_manager`, `production_sales_delivery_manager`, `worker`, and `customer`.

This module is designed around that structure. It intentionally does **not** copy or expose production tables in branch databases. It clones the structure (not data) of the main database's non-production base tables when a branch is created. MySQL `CREATE TABLE ... LIKE` copies columns and indexes, but does not copy foreign-key constraints or triggers. The branch starter pages therefore validate data in PHP and use transactions. Before live deployment, test against a backup and review any custom triggers/constraints your installation uses.

## Contents

- `admin/branches.php` – central-office branch registry and branch-user management page.
- `branch/portal.php` – main-office boss/admin branch selection.
- `branch/enter.php` – authorized central-office entry into a branch.
- `branch/login.php` – branch staff login.
- `branch/logout.php` – branch session logout.
- `branch/dashboard.php` – branch dashboard.
- `branch/products.php` – branch product and stock management.
- `branch/sales.php` – branch sales recording and history.
- `branch/cashier.php` – payment collection for branch sales.
- `branch/expenses.php` – branch expense recording and list.
- `branch/includes/bootstrap.php` – branch database/session/role guard.
- `sql/central_branch_tables.sql` – central database migration.
- `INSTALLATION.md` – installation and testing steps.

## Roles and access model

Central-office `admin` and `boss_ceo` accounts can open the branch portal and enter any active branch. `secretary` is not granted cross-branch access by this package.

Branch staff accounts are stored centrally in `branch_users`, but their branch business data is stored in that branch's own database. A branch staff account is tied to one branch only. Branch roles:
- `branch_boss`
- `branch_admin`
- `sales_agent`
- `cashier`

Branch boss/admin can access branch products, sales, cashier and expenses. Sales agents can record/view branch sales. Cashiers can access sales and cashier. Branch staff cannot enter the main application through this module or select another branch.

The existing main-office login remains unchanged. After logging into the main application, a central admin/boss can open `branch/portal.php` (the installation guide shows how to add a dashboard link).

## Database behavior

A branch database is named automatically, e.g. `desh_business_branch_001`. It is created on the same MySQL server using the main application's configured MySQL credentials. Tables are cloned from the main database structure without copying main-office records. All production-related tables are excluded.

The branch database does not receive main-office product, sales, customer, supplier or employee data. Add branch-specific records in the branch application. Product transfers from the main office are deliberately not automated in this first module, to avoid accidental stock duplication or cross-database inconsistencies.

## Security

- Branch entry checks the authenticated central role.
- Branch staff are authenticated against password hashes in the central database.
- Branch sessions are bound to a single branch ID.
- Branch database names are loaded from the central registry, not accepted from URL parameters.
- Branch operations use prepared statements and CSRF tokens.
- Do not expose `branch/includes/bootstrap.php` or `admin/branches.php` without the existing application's authentication and access-control protections.
- Use HTTPS in production.
