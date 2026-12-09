# Database Schema for Business Management Website

## Overview
This schema supports a comprehensive business management system including product management, inventory, suppliers, purchases, sales, workers, production, orders, payments, and financial reporting.

For a fresh Laragon installation, use `install.php` as the schema initializer. In addition to the tables below, it creates `categories`, `company_settings`, `expenses`, `assets`, `debt_management`, `order_tracking`, `financial_year_opening_balances`, and `software_license`, and includes the application's current user, product, worker, sales, and payment columns.

## Tables

### 1. users
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- username (VARCHAR(50), UNIQUE)
- password (VARCHAR(255))
- email (VARCHAR(100), UNIQUE)
- role (ENUM('admin', 'boss_ceo', 'secretary', 'production_manager', 'worker', 'customer'))
- created_at (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)

### 2. products
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- name (VARCHAR(100))
- description (TEXT)
- price (DECIMAL(10,2))
- category (VARCHAR(50))
- quality (VARCHAR(100), DEFAULT 'good')
- minimum_selling_price (DECIMAL(10,2), DEFAULT 0.00)
- stock_quantity (INT, DEFAULT 0)
- created_at (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)

### 3. suppliers
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- name (VARCHAR(100))
- contact_info (VARCHAR(255))
- address (TEXT)
- created_at (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)

### 4. purchases
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- supplier_id (INT, FOREIGN KEY -> suppliers.id)
- product_id (INT, FOREIGN KEY -> products.id)
- quantity (INT)
- purchase_price (DECIMAL(10,2))
- purchase_date (DATE)

### 5. inventory
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- product_id (INT, FOREIGN KEY -> products.id)
- quantity (INT)
- location (VARCHAR(100))
- last_updated (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)

### 6. workers
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- user_id (INT, FOREIGN KEY -> users.id)
- name (VARCHAR(100))
- position (VARCHAR(50))
- salary (DECIMAL(10,2))
- hire_date (DATE)

### 7. sales
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- sale_order_id (INT, nullable; groups product rows recorded in one sale)
- customer_id (INT, FOREIGN KEY -> users.id)
- product_id (INT, FOREIGN KEY -> products.id)
- quantity (INT)
- sale_price (DECIMAL(10,2))
- sale_date (DATE)

### 8. orders
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- customer_id (INT, FOREIGN KEY -> users.id)
- order_date (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)
- status (ENUM('pending', 'processing', 'shipped', 'delivered', 'cancelled'))
- total_amount (DECIMAL(10,2))

### 9. order_items
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- order_id (INT, FOREIGN KEY -> orders.id)
- product_id (INT, FOREIGN KEY -> products.id)
- quantity (INT)
- price (DECIMAL(10,2))

### 10. payments
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- worker_id (INT, FOREIGN KEY -> workers.id)
- amount (DECIMAL(10,2))
- payment_date (DATE)
- description (TEXT)

### 11. production
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- product_id (INT, FOREIGN KEY -> products.id)
- materials_used (JSON)  // e.g., {"material1": 10, "material2": 5} - kept for backward compatibility
- quantity_produced (INT)
- production_date (DATE)

### 12. production_materials
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- production_id (INT, FOREIGN KEY -> production.id)
- material_id (INT, FOREIGN KEY -> products.id)
- quantity_used (INT)
- created_at (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)

### 13. supplies
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- product_id (INT, FOREIGN KEY -> products.id)
- supplier_id (INT, FOREIGN KEY -> suppliers.id)
- quantity_supplied (INT)
- supply_date (DATE)

### 14. receipts
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- order_id (INT, FOREIGN KEY -> orders.id)
- receipt_content (TEXT)  // HTML or JSON content
- generated_at (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)

### 15. financial_reports
- id (INT, PRIMARY KEY, AUTO_INCREMENT)
- type (ENUM('income_statement', 'balance_sheet'))
- period (VARCHAR(20))  // e.g., '2023-Q1', '2023-09'
- data (JSON)  // Structured financial data
- created_at (TIMESTAMP, DEFAULT CURRENT_TIMESTAMP)

## Relationships
- Users can be admins, workers, or customers
- Products are purchased from suppliers and sold to customers
- Inventory tracks stock levels for products
- Workers are linked to users for authentication
- Sales and orders involve customers (users) and products
- Production uses materials (other products) to create new products
- Production_materials table tracks which materials and quantities are used in each production run, with automatic inventory deduction
- Supplies track product deliveries from suppliers
- Payments are made to workers
- Receipts are generated for orders, purchases, and production runs
- Financial reports aggregate data from various tables

## Indexes
- Add indexes on foreign key columns for performance
- Index on usernames, emails for quick lookups
- Index on dates for time-based queries

## Notes
- Existing installations should sign in as an admin and run `add_sales_order_id.php` once to add the nullable `sales.sale_order_id` column.
- Backup strategy should include all tables