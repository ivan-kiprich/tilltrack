# Simple Inventory & Sales Tracker - User Stories

## Overview

This document contains user stories for the Simple Inventory & Sales Tracker, a web app for a small mobile accessories shop (~200 products: chargers, cables, covers, earphones, etc.) to replace a notebook and Excel sheet for tracking stock, recording sales, and monitoring daily revenue and profit.

**Tech Stack:** Laravel, Filament, MySQL. Must work well on both laptop and mobile browsers (primary use: owner's phone at the counter).

**User Types:**

- **Owner** - Shop owner; full access to products, stock, sales, reports, and settings
- **Staff** - Single staff member; can record sales and look up products, but cannot see purchase prices or profit, edit prices, or access the dashboard/reports

**Key Decisions:**

- Stock increases only through a "Receive Stock" action or a manual adjustment, and every change is logged
- Only the Owner can void sales or refund items; stock is restored automatically
- Low-stock threshold is a global default (e.g. 5) with an optional per-product override; alerts are in-app only
- Each sale line stores the selling price and purchase price at the time of sale, so later price changes do not alter historical revenue or profit

---

## 1. Authentication & Access

### US-1.1: User Login

**As an** Owner or Staff
**I want to** log in with my email and password
**So that** only authorized people can use the shop system

**Acceptance Criteria:**

- [ ] Login form accepts email and password
- [ ] Invalid credentials show an appropriate error message
- [ ] Login attempts are throttled after repeated failures
- [ ] "Remember me" option keeps the session on the counter phone
- [ ] Owner is redirected to the Dashboard after login
- [ ] Staff is redirected to the New Sale screen after login
- [ ] Deactivated accounts cannot log in
- [ ] There is no public registration page

**Expected Result:** User is authenticated and lands on the screen appropriate for their role.

---

### US-1.2: Password Reset

**As an** Owner or Staff
**I want to** reset my password if I forget it
**So that** I can regain access to the system

**Acceptance Criteria:**

- [ ] "Forgot password" link on login page
- [ ] User enters email address
- [ ] Password reset link sent to email (valid for 60 minutes)
- [ ] User can set new password via reset link
- [ ] Confirmation message shown after successful reset

**Expected Result:** User receives reset email and can set a new password.

---

### US-1.3: Manage Staff Account

**As an** Owner
**I want to** create and manage the staff member's account
**So that** my staff can record sales without having my login

**Acceptance Criteria:**

- [ ] Owner can create a staff user with: name, email, password
- [ ] Owner can edit staff name and email
- [ ] Owner can reset the staff member's password
- [ ] Owner can deactivate/reactivate the staff account
- [ ] Staff accounts are always created with the "staff" role
- [ ] Owner cannot deactivate their own account
- [ ] Staff cannot access user management

**Expected Result:** Owner controls who has staff access to the system.

---

### US-1.4: Role-Based Access Restrictions

**As an** Owner
**I want** staff access to be limited to selling and product lookup
**So that** my purchase prices, profit, and pricing stay private and protected

**Acceptance Criteria:**

- [ ] Staff can access only: New Sale screen, product lookup, own profile
- [ ] Staff cannot see purchase price or profit anywhere (lists, forms, product details, sale confirmation)
- [ ] Staff cannot create, edit, delete, or import products
- [ ] Staff cannot change prices or quantities directly
- [ ] Staff cannot access Dashboard, sales history, stock-in, stock adjustments, categories, users, or settings
- [ ] Staff cannot void or refund sales
- [ ] Restricted pages/actions are hidden from staff navigation AND blocked server-side (direct URL returns 403)

**Expected Result:** Staff can do their job at the counter without seeing or changing sensitive business data.

---

### US-1.5: Profile Management

**As an** Owner or Staff
**I want to** update my name, email, and password
**So that** my account details stay current and secure

**Acceptance Criteria:**

- [ ] User can edit name and email
- [ ] User can change password (current password required)
- [ ] Email must remain unique in the system

**Expected Result:** User's account details are updated.

---

## 2. Category & Product Management

### US-2.1: Manage Categories

**As an** Owner
**I want to** maintain a list of product categories
**So that** products are grouped consistently for searching and reporting

**Acceptance Criteria:**

- [ ] Owner can add, rename, and delete categories (e.g. Chargers, Cables, Covers, Earphones)
- [ ] Category name must be unique
- [ ] List shows number of products per category
- [ ] A category that still has products cannot be deleted (clear message shown)

**Expected Result:** Owner has a clean, controlled list of categories to assign to products.

---

### US-2.2: Add Product

**As an** Owner
**I want to** add a new product
**So that** it can be tracked in stock and sold

**Acceptance Criteria:**

- [ ] Form collects:
    - Name (required)
    - Category (required, selected from managed list)
    - Purchase price (required, ≥ 0)
    - Selling price (required, ≥ 0)
    - Initial quantity (required, integer ≥ 0)
    - Low-stock threshold override (optional; uses global default when empty)
- [ ] Warning shown if selling price is lower than purchase price
- [ ] Product name must be unique within its category
- [ ] Initial quantity is recorded as the first entry in the stock movement log
- [ ] Form is usable on a phone screen

**Expected Result:** New product appears in the product list with its starting stock.

---

### US-2.3: Edit Product

**As an** Owner
**I want to** edit a product's details
**So that** names, categories, and prices stay accurate

**Acceptance Criteria:**

- [ ] Owner can edit: name, category, purchase price, selling price, low-stock threshold override
- [ ] Quantity is NOT editable directly on this form — it changes only via sales, Receive Stock, or Stock Adjustment (link provided)
- [ ] Price changes apply to future sales only; past sales keep their original prices and profit
- [ ] Same validation as Add Product

**Expected Result:** Product details are updated without corrupting stock history or past sales.

---

### US-2.4: Delete / Archive Product

**As an** Owner
**I want to** remove products I no longer sell
**So that** my product list stays clean

**Acceptance Criteria:**

- [ ] Owner is asked to confirm before removing
- [ ] Product with no sales or stock history is permanently deleted
- [ ] Product with sales history is archived (hidden from lists and New Sale screen) instead of deleted, so sales history and reports remain correct
- [ ] Owner can view archived products and restore them
- [ ] Bulk archive/delete available from product list

**Expected Result:** Unused products disappear from daily use while historical data stays intact.

---

### US-2.5: Browse, Search & Filter Products

**As an** Owner
**I want to** find products quickly by name or category
**So that** I can check details and stock without scrolling through 200 items

**Acceptance Criteria:**

- [ ] Product list shows: name, category, purchase price, selling price, quantity in stock, low-stock indicator
- [ ] Search by product name (partial match, case-insensitive)
- [ ] Filter by category
- [ ] Filter "Low stock only" and "Out of stock only"
- [ ] Sort by name, quantity, selling price
- [ ] Pagination
- [ ] List is readable on mobile (key columns only on small screens)
- [ ] Search/filter state is kept in the URL

**Expected Result:** Owner can locate any product within seconds on phone or laptop.

---

### US-2.6: Product Lookup (Staff)

**As a** Staff member
**I want to** look up a product's price and availability
**So that** I can answer customers' questions at the counter

**Acceptance Criteria:**

- [ ] Read-only product list with: name, category, selling price, quantity in stock, low/out-of-stock indicator
- [ ] Purchase price and profit are never shown
- [ ] Search by name and filter by category (same behaviour as US-2.5)
- [ ] No create/edit/delete/import actions available

**Expected Result:** Staff can answer "do we have it and how much is it?" without seeing sensitive data.

---

### US-2.7: Import Products from Excel/CSV

**As an** Owner
**I want to** import my existing products from an Excel or CSV file
**So that** I don't have to re-enter ~200 products by hand

**Acceptance Criteria:**

- [ ] Accepts .xlsx and .csv files
- [ ] Downloadable template file with expected columns: name, category, purchase price, selling price, quantity (optional: SKU, low-stock threshold)
- [ ] Owner can map file columns to product fields if headers differ
- [ ] Matching rule: match existing product by SKU when provided, otherwise by name (case-insensitive)
    - Match found → product is updated
    - No match → new product is created
- [ ] Categories that don't exist yet are created automatically
- [ ] Quantity changes caused by import are recorded in the stock movement log (reason: "Import")
- [ ] Each row is validated (required fields, numeric prices, integer quantity ≥ 0)
- [ ] Invalid rows are skipped without stopping the whole import
- [ ] Summary shown after import: created / updated / failed counts
- [ ] Failed rows can be downloaded with the error reason for correction

**Expected Result:** Existing product list is loaded into the system and can be re-imported safely to apply updates.

---

## 3. Stock Management

### US-3.1: Receive Stock (Stock-In)

**As an** Owner
**I want to** record new goods arriving from suppliers
**So that** stock counts increase correctly and I have a record of deliveries

**Acceptance Criteria:**

- [ ] "Receive Stock" screen where owner selects one or more products and enters quantity received for each
- [ ] Product selection supports search by name (and category filter)
- [ ] Optional per-line updated purchase price (updates product's purchase price for future sales)
- [ ] Optional note (e.g. supplier name, invoice number)
- [ ] Quantity must be a positive integer
- [ ] On save, each product's quantity increases immediately
- [ ] Each line is recorded in the stock movement log with type "Stock-in", date/time, user, and note
- [ ] Usable on a phone screen

**Expected Result:** Stock is increased and the delivery is recorded in stock history.

---

### US-3.2: Manual Stock Adjustment

**As an** Owner
**I want to** correct stock counts for damage, loss, or counting errors
**So that** the system matches what is actually on the shelf

**Acceptance Criteria:**

- [ ] Owner can adjust a product's quantity up or down
- [ ] Owner can enter either the change amount (+/-) or the actual counted quantity
- [ ] Reason is required (select: Damaged, Lost/Stolen, Count correction, Other + free-text note)
- [ ] Resulting quantity cannot be negative
- [ ] Adjustment is recorded in the stock movement log with before/after quantities, user, reason, and date/time

**Expected Result:** Stock count is corrected with a clear audit trail of why it changed.

---

### US-3.3: View Stock Movement History

**As an** Owner
**I want to** see every change to a product's stock
**So that** I can understand and verify how the current count was reached

**Acceptance Criteria:**

- [ ] History available per product and as a global list
- [ ] Each entry shows: date/time, product, type (Initial, Stock-in, Sale, Void, Refund, Adjustment, Import), quantity change (+/-), resulting quantity, user, note/reason
- [ ] Sale/Void/Refund entries link to the related sale
- [ ] Filter by product, type, and date range
- [ ] History entries cannot be edited or deleted

**Expected Result:** Owner has a complete, tamper-proof record of all stock changes.

---

## 4. Sales Recording

### US-4.1: New Sale Screen

**As an** Owner or Staff
**I want to** quickly record a sale by selecting products and quantities
**So that** I can serve customers fast at the counter

**Acceptance Criteria:**

- [ ] "New Sale" is one tap away from any screen (prominent button/menu item)
- [ ] Product search by name with instant results; category filter available
- [ ] Only active (non-archived) products with stock > 0 can be added
- [ ] Each added line shows: product name, unit selling price, quantity, line total
- [ ] Quantity can be increased/decreased with +/- buttons or typed in
- [ ] Adding the same product again increases its quantity instead of creating a duplicate line
- [ ] Lines can be removed before completing the sale
- [ ] Quantity cannot exceed available stock (clear message shown)
- [ ] Running sale total is always visible
- [ ] Staff cannot change the unit price
- [ ] Optimized for one-handed phone use (large touch targets, no horizontal scrolling)

**Expected Result:** A sale can be entered in a few taps on a phone.

---

### US-4.2: Complete Sale & Show Total

**As an** Owner or Staff
**I want to** complete the sale and see its total
**So that** I know how much to charge the customer

**Acceptance Criteria:**

- [ ] "Complete Sale" requires at least one line
- [ ] Summary shows: items, quantities, unit prices, line totals, and grand total
- [ ] On completion the sale is saved with: sale number, date/time, user who recorded it, lines, total
- [ ] Each sale line stores the selling price and purchase price at the time of sale
- [ ] Confirmation screen shows the sale number and total, with a "New Sale" button to start the next one
- [ ] Staff confirmation screen does not show profit or purchase prices
- [ ] Double-submitting (e.g. double tap) does not create duplicate sales

**Expected Result:** Sale is recorded and the total amount is clearly shown.

---

### US-4.3: Automatic Stock Decrease

**As an** Owner
**I want** stock to decrease automatically when a sale is recorded
**So that** my stock counts are always up to date without manual work

**Acceptance Criteria:**

- [ ] On sale completion, each product's quantity decreases by the sold quantity
- [ ] Stock check and decrease happen atomically — if any product lacks sufficient stock (e.g. sold simultaneously on another device), the whole sale is rejected with a clear message and nothing is saved
- [ ] Each decrease is recorded in the stock movement log with type "Sale" and a link to the sale
- [ ] Low-stock indicators update immediately after the sale

**Expected Result:** Stock counts always reflect what has been sold.

---

### US-4.4: Void a Sale

**As an** Owner
**I want to** void a sale that was entered by mistake
**So that** revenue and stock figures stay correct

**Acceptance Criteria:**

- [ ] "Void" action available on a sale's detail page (Owner only)
- [ ] Owner must confirm and enter a reason
- [ ] Sale status changes to "Voided"; the sale record is kept, not deleted
- [ ] All quantities from the sale are returned to stock, logged as type "Void"
- [ ] Voided sales are excluded from dashboard totals and profit
- [ ] Voided sales remain visible in sales history with a "Voided" badge, reason, who voided it and when
- [ ] A voided sale cannot be voided again or refunded

**Expected Result:** Mistaken sale is cancelled, stock restored, and reports corrected, with an audit trail.

---

### US-4.5: Refund Returned Items

**As an** Owner
**I want to** record items a customer returns
**So that** stock and revenue reflect the return

**Acceptance Criteria:**

- [ ] "Refund" action available on a sale's detail page (Owner only)
- [ ] Owner selects which lines and quantities are returned (partial refunds allowed)
- [ ] Cannot refund more than was originally sold (minus previous refunds)
- [ ] Option "Return to stock" (default on); can be unchecked for defective items
- [ ] Refund amount is calculated from the original sale prices
- [ ] Reason is required
- [ ] Returned-to-stock quantities are logged as type "Refund"
- [ ] Refunded amounts are deducted from revenue and profit for the refund date
- [ ] Sale shows status "Partially refunded" or "Refunded"

**Expected Result:** Returns are recorded accurately in both stock and financial figures.

---

## 5. Low Stock Alerts

### US-5.1: Configure Low-Stock Threshold

**As an** Owner
**I want to** set when a product counts as "running low"
**So that** alerts match how fast each product sells

**Acceptance Criteria:**

- [ ] Global default threshold in settings (default: 5)
- [ ] Each product can optionally override the global threshold
- [ ] A product is "low stock" when quantity is at or below its effective threshold, and "out of stock" at 0
- [ ] Changing the global threshold immediately affects all products without an override

**Expected Result:** Low-stock detection reflects the owner's preferences per product.

---

### US-5.2: Highlight Low-Stock Products

**As an** Owner
**I want** products that are running low to stand out
**So that** I reorder before a customer asks for something I don't have

**Acceptance Criteria:**

- [x] Product list highlights low-stock products (e.g. amber badge) and out-of-stock products (e.g. red badge)
- [ ] Dashboard widget lists low/out-of-stock products, lowest quantity first, with a link to Receive Stock
- [ ] Navigation shows a count badge of low-stock and out-of-stock products
- [ ] Staff product lookup and New Sale screen also show low/out-of-stock indicators
- [ ] Alerts are in-app only (no email/SMS)

**Expected Result:** Owner can see at a glance which products need restocking.

---

## 6. Dashboard & Reports (Owner)

### US-6.1: Today's Sales Summary

**As an** Owner
**I want to** see today's totals on a dashboard
**So that** I know at the end of the day how much I sold and earned

**Acceptance Criteria:**

- [ ] Dashboard shows for today:
    - Total sales (revenue)
    - Total profit (revenue − cost, using prices stored on each sale line)
    - Number of sales
    - Number of items sold
- [ ] Voided sales excluded; refunds deducted
- [ ] Comparison with yesterday (e.g. +12%)
- [ ] "Today" uses the shop's configured timezone
- [ ] Dashboard is Owner-only and readable on a phone (cards stack vertically)

**Expected Result:** Owner sees today's revenue and profit instantly.

---

### US-6.2: Top-Selling Products

**As an** Owner
**I want to** see which products sell the most
**So that** I know what to keep in stock and reorder first

**Acceptance Criteria:**

- [ ] Dashboard widget shows top 5–10 products by quantity sold
- [ ] Each entry shows: product name, quantity sold, revenue, profit
- [ ] Period selector: Today, Last 7 days, This month
- [ ] Voided sales excluded; refunded quantities deducted

**Expected Result:** Owner can identify best-selling products for a chosen period.

---

### US-6.3: Sales History Filtered by Date

**As an** Owner
**I want to** view past sales filtered by date
**So that** I can review what was sold on any day or period

**Acceptance Criteria:**

- [ ] Sales list shows: sale number, date/time, recorded by, number of items, total, profit, status
- [ ] Filter by date range with quick presets (Today, Yesterday, This week, This month, Custom)
- [ ] Filter by status (Completed, Voided, Refunded) and by user (Owner/Staff)
- [ ] Totals row for filtered results: revenue, profit, number of sales
- [ ] Newest sales first; paginated
- [ ] Owner-only

**Expected Result:** Owner can review sales and totals for any date or period.

---

### US-6.4: View Sale Details

**As an** Owner
**I want to** open an individual sale
**So that** I can check exactly what was sold and take corrective action if needed

**Acceptance Criteria:**

- [ ] Shows: sale number, date/time, recorded by, status
- [ ] Line items with: product, quantity, unit selling price, unit purchase price, line total, line profit
- [ ] Grand total and total profit
- [ ] Void/refund history with reasons, user, and date
- [ ] Void and Refund actions available (see US-4.4, US-4.5)

**Expected Result:** Owner has full visibility into any single sale.

---

## 7. Settings

### US-7.1: Manage Shop Settings

**As an** Owner
**I want to** configure basic shop settings
**So that** the app matches how my shop works

**Acceptance Criteria:**

- [ ] Shop name (shown in app header)
- [ ] Currency symbol and format
- [ ] Timezone (used for "today" and date filters)
- [ ] Global low-stock threshold (default 5)
- [ ] Owner-only

**Expected Result:** Owner can customize the app without code changes.

---

## 8. Additional Features (Nice-to-Have / Low Priority)

### US-8.1: Discount per Sale

**As an** Owner or Staff
**I want to** apply a discount to a sale
**So that** I can give customers a better price when negotiating

**Acceptance Criteria:**

- [ ] Discount can be a fixed amount or a percentage of the sale total
- [ ] Discount cannot exceed the sale total
- [ ] Sale shows subtotal, discount, and final total
- [ ] Profit calculations use the discounted total
- [ ] Optional: owner setting for maximum discount staff may give

---

### US-8.2: SKU / Barcode Lookup

**As an** Owner or Staff
**I want to** find products by SKU or by scanning their barcode
**So that** adding items to a sale is faster and error-free

**Acceptance Criteria:**

- [ ] Products have an optional unique SKU/barcode field (editable by Owner, included in import)
- [ ] Product search and New Sale search match SKU as well as name
- [ ] New Sale screen offers a "Scan" button using the phone camera; a scanned code adds the product to the sale
- [ ] Unknown code shows a "product not found" message

---

## Appendix: User Story Status

| ID     | Story                            | Priority | Status  |
| ------ | -------------------------------- | -------- | ------- |
| US-1.1 | User Login                       | High     | Pending |
| US-1.2 | Password Reset                   | Medium   | Pending |
| US-1.3 | Manage Staff Account             | High     | Pending |
| US-1.4 | Role-Based Access Restrictions   | High     | Pending |
| US-1.5 | Profile Management               | Low      | Pending |
| US-2.1 | Manage Categories                | High     | Pending |
| US-2.2 | Add Product                      | High     | Pending |
| US-2.3 | Edit Product                     | High     | Pending |
| US-2.4 | Delete / Archive Product         | Medium   | Pending |
| US-2.5 | Browse, Search & Filter Products | High     | Pending |
| US-2.6 | Product Lookup (Staff)           | High     | Pending |
| US-2.7 | Import Products from Excel/CSV   | High     | Pending |
| US-3.1 | Receive Stock (Stock-In)         | High     | Pending |
| US-3.2 | Manual Stock Adjustment          | Medium   | Pending |
| US-3.3 | Stock Movement History           | Medium   | Pending |
| US-4.1 | New Sale Screen                  | High     | Pending |
| US-4.2 | Complete Sale & Show Total       | High     | Pending |
| US-4.3 | Automatic Stock Decrease         | High     | Pending |
| US-4.4 | Void a Sale                      | Medium   | Pending |
| US-4.5 | Refund Returned Items            | Medium   | Pending |
| US-5.1 | Configure Low-Stock Threshold    | Medium   | Pending |
| US-5.2 | Highlight Low-Stock Products     | High     | Pending |
| US-6.1 | Today's Sales Summary            | High     | Pending |
| US-6.2 | Top-Selling Products             | High     | Pending |
| US-6.3 | Sales History Filtered by Date   | High     | Pending |
| US-6.4 | View Sale Details                | Medium   | Pending |
| US-7.1 | Manage Shop Settings             | Low      | Pending |
| US-8.1 | Discount per Sale                | Low      | Pending |
| US-8.2 | SKU / Barcode Lookup             | Low      | Pending |
