# GrocerEase v2 — E-Commerce Enterprise Suite

Welcome to **GrocerEase v2**, a modern, secure, and production-grade rewrite of the legacy GrocerEase e-commerce platform. Built with **Laravel 13 / PHP 8.3**, this application elevates the original procedural PHP site into a secure, modular, service-oriented architecture designed to handle high transaction volumes with sub-second response times.

---

## 🏛️ Architecture & System Design

GrocerEase v2 employs a **Service-Repository Pattern** to decouple database mutations, third-party payment gateways, and image processing from controller endpoints. This ensures that application controllers remain thin and testable, while business logic is fully isolated.

```mermaid
graph TD
    Client[Web Client] -->|Routes| WebController[Controllers]
    WebController -->|Eager Load| Model[Eloquent Models]
    WebController -->|Use Cases| Service[Services Layer]
    Service -->|Database Transaction| DB[(SQLite/Postgres)]
    Service -->|API Clients| Payment[eSewa & Khalti Gateways]
    Service -->|Cloud Storage Driver| S3[Cloudflare R2 / Spaces]
```

### Key Technical Achievements by Stage

#### 🔐 Stage 3: Enterprise Auth Guarding & Middleware
*   **Legacy Flaw**: The original admin area had no authentication layer—URLs were exposed to any visitor.
*   **V2 Solution**: Fully rewritten authentication flow using secure hashing (BCrypt) with distinct roles.
*   *Security Features*: `AdminMiddleware` guards every `/admin/*` route: guests are redirected to `/login`, and logged-in non-admin users get a plain `403 Access denied.` response (no account details are shown).

#### 📦 Stage 4: High-Performance Product Catalog
*   **Legacy Flaw**: Direct database query injections, missing URL slugs, and manual pagination calculations.
*   **V2 Solution**: Implemented a comprehensive search & dynamic filtration engine inside `ProductService`.
*   *Key Features*: Supports category filters, brand filters, min/max price boundaries, and raw keyword wildcard searches. Supports SEO-friendly slugs using `Str::slug`.

#### 🛒 Stage 5: Session-Cart Engine with Automatic Merging
*   **Legacy Flaw**: Cart association relied entirely on the user's IP address (a severe security vulnerability).
*   **V2 Solution**: Designed a session-based state machine via `CartService`.
*   *Cart Sync*: 
    - **Guests**: Associated using a secure session-stored UUID (`session('cart_id')`).
    - **Authenticated Users**: Mapped directly to `user_id` in the database.
    - **Automatic Reconciliation**: On login, guest items are automatically transferred and merged into the user's persistent cart, deduplicating products and enforcing strict stock-quantity limits.

#### 💳 Stage 6: Atomic Checkout & Double-Spend Prevention
*   **Legacy Flaw**: Prone to overselling due to race conditions during parallel transactions.
*   **V2 Solution**: Implemented strict transactional atomicity inside `OrderService::placeOrder`.
*   *Concurrency Protection*: Runs inside `DB::transaction()` and loads every product in the cart with `lockForUpdate()` (`SELECT ... FOR UPDATE`) before checking and decrementing stock, so concurrent checkouts cannot oversell the same item. Line-item pricing is snapshotted from the locked product rows, and checkout aborts with an exception if any product has insufficient stock. (SQLite, used locally and in tests, ignores row locks; the lock takes effect on PostgreSQL/MySQL.)

#### 💸 Stage 7: Dual Nepal-Payment Gateway Integrations
*   **eSewa (v2)**: Payment requests are signed with HMAC-SHA256 and sent via an auto-submitting form in `esewa_redirect.blade.php`. On the callback, `PaymentService::verifyEsewa()` checks that every signed field is present, compares the signature with `hash_equals()`, and then requires eSewa's transaction status API to return `COMPLETE`. If the status API is unreachable or returns an error, the payment is rejected. `PaymentController` additionally requires the signed `total_amount` to equal the stored pending payment amount before marking the order paid.
*   **Khalti**: Payments are initiated through Khalti's ePayment API. On return, the Khalti lookup API must report `Completed` and its `total_amount` (in paisa) must equal the stored payment amount x 100; otherwise the payment is marked `failed`.
*   *Configuration*: Gateway keys are read from `config/services.php` (`ESEWA_SECRET_KEY`, `KHALTI_SECRET_KEY`). There are no hard-coded fallback secrets; if a key is missing, initiation fails and every callback is rejected.
*   *Reliability*: Fully logged payment tracking maps states (`pending` → `completed`/`failed`) ensuring reliable auditing.

#### 📊 Stage 8: Rich Admin Dashboard & Intervention Image Processor
*   **Dashboard**: Full business insight showing aggregate revenue (from paid orders), transaction metrics, product stats, and low-stock alarms (`stock_quantity < 5`).
*   **Image Optimization**: Leverages the `Intervention Image` library (v3) to intercept multi-image file uploads, instantly scales them down to `800x800` (preserving aspect ratio), and saves them using the custom driver.
*   **Order Management**: Full data table with range-based date filters and dynamic, zero-reload AJAX order status transition validation.

#### ☁️ Stage 9: S3/R2 Storage Decoupling & Importer Command
*   **Cloud Decoupling**: Installed S3 Flysystem driver to serve files out-of-box from Cloudflare R2 or DigitalOcean Spaces. Dynamic URL resolution resolves to `Storage::disk(config('filesystems.default'))->url($path)` seamlessly.
*   **Artisan Importer**: Wrote a high-performance console migration utility `php artisan grocerease:migrate-images` which scans and transfers legacy files from the old project, uploads them to the active storage disk, and updates DB mappings.

#### 🎨 Stage 10: Smooth Anchor Scroll & High-Contrast Green Footer
*   **Smooth Section Scrolling**: Integrated direct anchor scroll buttons in the main navigation. Clicking on "Categories", "Brands", or "Contact" smoothly navigates the user using native CSS `scroll-behavior: smooth;` layout parameters.
*   **High-Contrast Premium Footer**: Redesigned the developer contact block using a high-visibility, deep brand-green linear gradient. Re-engineered typography using highly legible crisp white (`#ffffff`) and mint-white (`#e8f5e9`) text on top of a dark glassmorphic card overlay (`rgba(0, 0, 0, 0.22)`), yielding perfect readability.

---

## 📂 Key File & Service Map

Below is a roadmap of the critical service and controller configurations:

```
app/
├── Http/
│   ├── Controllers/
│   │   ├── Admin/
│   │   │   ├── DashboardController.php   # Business intelligence metrics
│   │   │   ├── ProductController.php     # Image resizing CRUD
│   │   │   ├── CategoryController.php    # Slugs & Integrity constraints
│   │   │   └── OrderController.php       # AJAX status transitions
│   │   └── PaymentController.php         # Payment gateway endpoint routes
│   └── Middleware/
│       └── AdminMiddleware.php           # Security gatekeeper for admin routes
├── Services/
│   ├── ProductService.php                # High-performance catalog filtering
│   ├── CartService.php                   # Merges guest & authenticated carts
│   ├── OrderService.php                  # Atomic transactional checkout flow
│   └── PaymentService.php                # eSewa v2 signature & Khalti gateway
└── Console/
    └── Commands/
        └── MigrateImages.php             # Bulk legacy image cloud importer
```

---

## 🔗 Route Map & Direct URLs

### 🌐 Public Portal (User Facing)
- **Homepage (Catalog)**: [http://localhost:8000/](http://localhost:8000/)
- **Product Details**: `http://localhost:8000/products/{slug}`
- **Shopping Cart**: [http://localhost:8000/cart](http://localhost:8000/cart)
- **Checkout**: [http://localhost:8000/checkout](http://localhost:8000/checkout)
- **Login / Register**: [http://localhost:8000/login](http://localhost:8000/login)

Live demo currently offline; run locally with Docker Compose or `php artisan serve` (see below).

### 👑 Enterprise Control (Admin Restricted)
*Must log in as an administrator. Local development accounts are created by `database/seeders/DatabaseSeeder.php` using `SEED_ADMIN_PASSWORD` and `SEED_TEST_PASSWORD` from `.env`. Never use seeded accounts in production.*
- **Admin Dashboard**: [http://localhost:8000/admin](http://localhost:8000/admin)
- **Product Management**: [http://localhost:8000/admin/products](http://localhost:8000/admin/products)
- **Category Control**: [http://localhost:8000/admin/categories](http://localhost:8000/admin/categories)
- **Brand Control**: [http://localhost:8000/admin/brands](http://localhost:8000/admin/brands)
- **Order Tracking**: [http://localhost:8000/admin/orders](http://localhost:8000/admin/orders)

---

## ▶️ Running Locally

**With `php artisan serve`** (SQLite by default):
```bash
composer install
cp .env.example .env        # then set SEED_ADMIN_PASSWORD / SEED_TEST_PASSWORD if you want fixed seed passwords
php artisan key:generate
php artisan migrate --seed  # if the seed passwords are empty, the seeder prints generated ones
npm install && npm run build
php artisan serve           # http://localhost:8000
```

**With Docker Compose** (development stack: app, Redis, Mailpit):
```bash
docker compose -f docker-compose.dev.yml up --build   # http://localhost:8000
```
The production-style `docker-compose.yml` (app, PostgreSQL, Redis) also exists and requires `APP_KEY` and database variables to be set.

**Tests**:
```bash
php artisan test
```

---

## 🛡️ Security

Controls implemented in the code:

- **Admin access control**: `AdminMiddleware` redirects guests to `/login` and returns `403 Access denied.` to non-admin users on all `/admin/*` routes.
- **No published credentials**: seed account passwords come from `SEED_ADMIN_PASSWORD` / `SEED_TEST_PASSWORD`, or are randomly generated with `Str::password(16)` and printed once by the seeder.
- **Cart ownership**: `CartService` scopes every cart-item update and removal to the current user's (or guest session's) `cart_id`, so one user cannot modify another user's cart items.
- **Checkout stock locking**: `OrderService::placeOrder()` locks product rows with `lockForUpdate()` inside a database transaction before checking and decrementing stock.
- **Fail-closed payment verification**:
  - eSewa: all signed fields must be present, the HMAC signature is compared with `hash_equals()`, the status API must return `COMPLETE` (errors or timeouts reject the payment), and the signed `total_amount` must match the stored payment amount.
  - Khalti: the lookup API must return `Completed` and `total_amount` (paisa) must equal the stored amount x 100; a wrong amount or a failed lookup (e.g. HTTP 500) leaves the order unpaid. Covered by tests in `tests/Feature/SecurityTest.php`.
- **Payment callback ownership**: `PaymentController::esewaSuccess()` and `khaltiSuccess()` only accept a callback when the payment's order belongs to the logged-in user; otherwise nothing is changed and the user is redirected with an error. Covered by tests in `tests/Feature/SecurityTest.php`.
- **No hard-coded gateway secrets**: keys are read via `config/services.php` from the environment only.

Security regression tests live in `tests/Feature/SecurityTest.php`.

---

## 🕵️ Troubleshooting & Errors Logging

If you encounter any unexpected application issues, Laravel stores full stack traces in:
📂 **`/storage/logs/`**

- **Primary Error Logs File**: `storage/logs/laravel.log`
- *Pro-tip*: You can tail live errors via console: `tail -f storage/logs/laravel.log`
