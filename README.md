# GrocerEase v2 — E-Commerce Enterprise Suite

[![CI](https://github.com/Rabin-Mishra/grocerease-v2/actions/workflows/ci.yml/badge.svg)](https://github.com/Rabin-Mishra/grocerease-v2/actions/workflows/ci.yml)

Welcome to **GrocerEase v2**, a modern, secure, and production-grade rewrite of the legacy GrocerEase e-commerce platform. Built with **Laravel 13 / PHP 8.3**, this application elevates the original procedural PHP site into a secure, modular, service-oriented architecture.

## 🌐 Live demo

**URL:** **https://grocerease-92e7a.containers.snapdeploy.app**

Hosted on SnapDeploy's free tier (Docker container, ARM64, 512 MB). The demo sleeps after 15 minutes without visitors, so the first page can take up to a minute to load.

- **Try:** browse and search, add items to the cart as a guest, press **Use demo customer account** on the login page (the cart is kept), check out, and pay in the eSewa sandbox (the payment page links to eSewa's official test credentials). (Khalti is supported in the code but not enabled on the live demo.) Cancel a payment and use **Pay now** on the order page to retry.
- **Disabled:** the whole admin area (`/admin` answers 404), real payments, and e-mail.
- **Data resets** on every restart, including after the demo has been asleep. All visitors share the demo account, so please don't enter real personal details.

---

## 🏛️ Architecture & System Design

GrocerEase v2 uses a **service layer** (`app/Services`, on top of Eloquent models; there are no repository classes) to decouple database mutations, third-party payment gateways, and image processing from controller endpoints. This ensures that application controllers remain thin and testable, while business logic is fully isolated.

```mermaid
graph TD
    Client[Web Client] -->|Routes| WebController[Controllers]
    WebController -->|Eager Load| Model[Eloquent Models]
    WebController -->|Use Cases| Service[Services Layer]
    Service -->|Database Transaction| DB[(SQLite/Postgres)]
    Service -->|API Clients| Payment[eSewa & Khalti Gateways]
    Service -->|Cloud Storage Driver| S3[Cloudflare R2 / AWS S3]
```

The storefront and admin UI are server-rendered Blade views styled with **Bootstrap 5.3 from a CDN**. The Vite/Tailwind build only serves Laravel's unused `welcome` page, so the Docker image does not include it.

### Key Technical Achievements by Stage

#### 🔐 Stage 3: Enterprise Auth Guarding & Middleware
*   **Legacy Flaw**: The original admin area had no authentication layer—URLs were exposed to any visitor.
*   **V2 Solution**: Fully rewritten authentication flow using secure hashing (BCrypt) with distinct roles.
*   *Security Features*: `AdminMiddleware` guards every `/admin/*` route: guests are redirected to `/login`, and logged-in non-admin users get a plain `403 Access denied.` response (no account details are shown).

#### 📦 Stage 4: High-Performance Product Catalog
*   **Legacy Flaw**: Direct database query injections, missing URL slugs, and manual pagination calculations.
*   **V2 Solution**: Implemented a comprehensive search & dynamic filtration engine inside `ProductService`.
*   *Key Features*: Supports category filters, brand filters, min/max price boundaries, and case-insensitive keyword search (`ILIKE` on PostgreSQL). Supports SEO-friendly slugs using `Str::slug`.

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
*   **Khalti**: Payments are initiated through Khalti's ePayment API (integer paisa), and the customer is sent to the `payment_url` it returns. On return, the Khalti lookup API must report `Completed` and its `total_amount` (in paisa) must equal the stored payment amount x 100; otherwise the payment is marked `failed`.
*   *Configuration*: Gateway keys are read from `config/services.php` (`ESEWA_SECRET_KEY`, `KHALTI_SECRET_KEY`). There are no hard-coded fallback secrets; if a key is missing, initiation fails and every callback is rejected.
*   *Unpaid orders*: `orders:release-unpaid` cancels eSewa/Khalti orders that are still unpaid after 30 minutes (`UNPAID_ORDER_TIMEOUT_MINUTES`) and returns the items to stock. A payment that arrives later is recorded as `refund_due`.
*   *Reliability*: Fully logged payment tracking maps states (`pending` → `completed`/`failed`) ensuring reliable auditing.

#### 📊 Stage 8: Rich Admin Dashboard & Intervention Image Processor
*   **Dashboard**: Full business insight showing aggregate revenue (from paid orders), transaction metrics, product stats, and low-stock alarms (`stock_quantity < 5`).
*   **Image Optimization**: Leverages the `Intervention Image` library (v3) to intercept multi-image file uploads, instantly scales them down to `800x800` (preserving aspect ratio), and saves them using the custom driver.
*   **Order Management**: Full data table with range-based date filters and dynamic, zero-reload AJAX status changes. Transitions are validated on the server, and cancelling returns the items to stock.

#### ☁️ Stage 9: S3/R2 Storage Decoupling & Importer Command
*   **Cloud Decoupling**: Installed S3 Flysystem driver to serve files out-of-box from Cloudflare R2 (`r2` disk) or AWS S3 (`s3` disk). Dynamic URL resolution resolves to `Storage::disk(config('filesystems.default'))->url($path)` seamlessly.
*   **Artisan Importer**: Wrote a high-performance console migration utility `php artisan grocerease:migrate-images` which scans and transfers legacy files from the old project, uploads them to the active storage disk, and updates DB mappings. It is only needed for databases imported from the legacy site: the seeder already references the 37 product images in this repository.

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
### ☁️ Infrastructure as code (reference)

`terraform/` (VPC, EC2, RDS PostgreSQL, S3) and `ansible/` (server hardening, Docker setup, deploy playbook) describe a production-style AWS setup. They are a reference design and are **not** used by the live demo, which runs as a single container on SnapDeploy (see [DEPLOY.md](DEPLOY.md)).

**With Docker Compose** (development stack: app, Redis, Mailpit):
```bash
docker compose -f docker-compose.dev.yml up --build   # http://localhost:8000
```
The production-style `docker-compose.yml` (app, PostgreSQL, Redis) also exists and requires `APP_KEY` and database variables to be set. See [DEPLOY.md](DEPLOY.md) for that and for the free demo deployment.

**Tests**:
```bash
php artisan test
```

---

## 🛡️ Security

| Control | Where | Tests |
|---|---|---|
| Admin area only for admins: guests go to `/login`, others get a plain 403 | `AdminMiddleware` | [SecurityTest](tests/Feature/SecurityTest.php) |
| `is_admin` cannot be mass-assigned or set at registration | `User` | [AdminFlagTest](tests/Feature/AdminFlagTest.php) |
| Rate limits (429): login/registration 5/min per IP and account plus 20/min per IP, checkout and payment start 10/min per user, callbacks 30/min per IP | `AppServiceProvider` | [RateLimitTest](tests/Feature/RateLimitTest.php) |
| Cart items can only be changed by their owner | `CartService` | [SecurityTest](tests/Feature/SecurityTest.php) |
| Stock is checked and changed under row locks in one transaction, and restocked at most once | `OrderService` | [AdminOrderStatusTest](tests/Feature/AdminOrderStatusTest.php), [ReleaseUnpaidOrdersTest](tests/Feature/ReleaseUnpaidOrdersTest.php) |
| eSewa: signed fields, HMAC (`hash_equals()`), status API and amount must all match, otherwise the payment is rejected | `PaymentService` | [SecurityTest](tests/Feature/SecurityTest.php) |
| Khalti: lookup must be `Completed` with the exact amount in paisa; customers are only redirected to `khalti.com` | `PaymentService` | [SecurityTest](tests/Feature/SecurityTest.php), [KhaltiInitiateTest](tests/Feature/KhaltiInitiateTest.php) |
| Payments start only for the owner's unpaid order, and callbacks settle only the owner's order | `PaymentController` | [PaymentInitiationRulesTest](tests/Feature/PaymentInitiationRulesTest.php), [SecurityTest](tests/Feature/SecurityTest.php) |
| Internal errors are logged, not shown | `CheckoutController` | [CheckoutErrorTest](tests/Feature/CheckoutErrorTest.php) |
| Content-Security-Policy without inline scripts, SRI hashes for CDN files | `docker/nginx-security-headers.conf` | [ContentSecurityPolicyTest](tests/Feature/ContentSecurityPolicyTest.php) |
| Production refuses `APP_DEBUG=true`, uses secure cookies, and trusts proxy headers only if configured | `AppServiceProvider`, `config/` | [ProductionSafetyTest](tests/Feature/ProductionSafetyTest.php) |
| nginx runs only `index.php` and hides dotfiles, databases and logs | `docker/nginx.conf.template` | checked by hand |
| Demo mode: no admin, sandbox payments only | `DemoMode`, `HideAdminInDemo` | [DemoModeTest](tests/Feature/DemoModeTest.php) |

No secrets are stored in the code: gateway keys come from the environment, and seed passwords come from `SEED_*_PASSWORD` or are generated and printed once. The tests also run against PostgreSQL 16 in CI.

---

## 🕵️ Troubleshooting & Errors Logging

If you encounter any unexpected application issues, Laravel stores full stack traces in:
📂 **`/storage/logs/`**

- **Primary Error Logs File**: `storage/logs/laravel.log`
- *Pro-tip*: You can tail live errors via console: `tail -f storage/logs/laravel.log`
