# Installation – DESH Business Branch Module

## 1. Back up first

1. Back up the entire `desh_business` project folder.
2. Export the existing `desh_business` MySQL database.
3. Test the module on a copy/staging installation before production.

## 2. Copy the files

Extract this package into your existing project root so the folders merge:

- Copy `branch/` into `C:\laragon\www\desh_business\branch\`
- Copy `admin/branches.php` into `C:\laragon\www\desh_business\admin\branches.php`
- Keep `sql/central_branch_tables.sql` temporarily for the next step.

Do not replace existing files.

## 3. Add the central registry tables

Using phpMyAdmin or HeidiSQL, select the existing `desh_business` database and import:

`sql/central_branch_tables.sql`

This adds only `branches`, `branch_users`, and `branch_access_log`. It does not alter existing business tables.

## 4. Add the branch portal link

Open `admin/dashboard.php`. Add a link/card in the dashboard markup:

```php
<div class="card">
  <h3>Branch Management</h3>
  <p>Create branches, manage branch staff and monitor branch activity.</p>
  <a class="btn btn-primary" href="branches.php">Manage Branches</a>
  <a class="btn btn-secondary" href="../branch/portal.php">Open Branch Portal</a>
</div>
```

Optionally add a navigation link in `includes/header.php` inside the Admin Panel menu:

```php
<li><a href="branches.php">🏢 Branch Management</a></li>
<li><a href="../branch/portal.php">↔ Branch Application</a></li>
```

Only central admins/bosses can use these endpoints; server-side checks enforce this.

## 5. Configure MySQL privileges

The MySQL account in `config/database.php` must be allowed to:
- create databases,
- create tables,
- read the main database's table definitions,
- create tables in each branch database.

Laragon's local `root` account commonly has these privileges. For a hosted environment, use a dedicated database account with only the required privileges. If it cannot create databases/tables, the branch creation page will show a clear error.

## 6. Create the first branch

1. Sign in to the existing main application as `admin` or `boss_ceo`.
2. Visit `http://desh_business.test/admin/branches.php`.
3. Create a branch with a name and branch code.
4. Create its first `branch_boss` or `branch_admin` account.
5. Sign out of the main application if you want to test staff login.
6. Open `http://desh_business.test/branch/login.php` and sign in with the branch account.

Central office can open `branch/portal.php`, select a branch, and enter it without using branch staff credentials.

## 7. Test the separation

- Create a test product in the branch.
- Record a branch sale and collect a payment.
- Confirm the branch dashboard reflects the transaction.
- Confirm the main-office products/sales have not changed.
- Sign in as a branch sales agent and verify that branch expenses/product administration are blocked.
- Try opening a different branch by changing the URL branch ID. Branch staff must be redirected; they cannot select another branch.

## 8. Notes / limitations of this first integration package

- Branches have independent databases and independent operational records.
- Production tables/pages are excluded from branch operation.
- Branch product catalogue begins empty. This package does not synchronize or transfer stock from the main office.
- This starter includes product/stock management, sales, cashier payments, expenses and branch staff administration.
- Advanced modules from the main application (complex debt workflows, order fulfilment, assets, detailed payroll, report exports, supplier/purchase workflows, customer self-service and custom business rules) are not automatically ported by this starter package. They should be migrated module-by-module after reviewing each module's dependencies.
- Central office can view branch activity summaries and enter a branch. A consolidated cross-branch financial report and automatic inter-branch stock transfer are not included yet.
- The main login/OTP flow is not changed. Central admins/bosses use the added Branch Management / Branch Portal links after login.
- The schema cloning routine excludes production-related tables and clones table structures only. Foreign-key constraints and triggers are not copied by MySQL `CREATE TABLE LIKE`.

## 9. Rollback

Remove the added `branch/` directory and `admin/branches.php`, then drop only the three new central tables (`branch_access_log`, `branch_users`, `branches`) if you are certain no branch data needs to be retained. Drop each branch database separately only after exporting it. Never drop the original `desh_business` database.
