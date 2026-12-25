# GrocerEase v2: Full Project Analysis

> **Scope.** This document comes from a read-only review of every source, config, infrastructure, test and documentation file in `grocerease-v2/` (196 files, 23 git commits). No project file was changed and no dependency was installed. Statements about runtime behavior come from reading the code. The test suite was **not** run, because `vendor/` is missing and installing it would change the working tree.
>
> **Analysis date:** 2026-12-24 · **Repository:** `origin → github.com/Rabin-Mishra/grocerease-v2` (branch `main`, HEAD `cf44826`)

---

## Table of Contents

1. [Executive Summary](#1-executive-summary)
2. [Technology Stack](#2-technology-stack)
3. [Repository Layout](#3-repository-layout)
4. [System Architecture](#4-system-architecture)
5. [Request Lifecycle](#5-request-lifecycle)
6. [Data Model (Database Schema)](#6-data-model-database-schema)
7. [Route Map & Access Control](#7-route-map--access-control)
8. [Core Business Flows](#8-core-business-flows)
   - 8.1 Catalog & Search
   - 8.2 Cart (guest → user merge)
   - 8.3 Checkout (atomic, row-locked)
   - 8.4 eSewa Payment
   - 8.5 Khalti Payment
   - 8.6 Order & Payment State Machines
   - 8.7 Admin Product & Image Pipeline
   - 8.8 Legacy Image Migration Command
9. [Frontend / Presentation Layer](#9-frontend--presentation-layer)
10. [Dependencies](#10-dependencies)
11. [Configuration & Environment Variables](#11-configuration--environment-variables)
12. [System Requirements (What to Install)](#12-system-requirements-what-to-install)
13. [Running the Project](#13-running-the-project)
14. [Testing](#14-testing)
15. [Deployment & Infrastructure](#15-deployment--infrastructure)
16. [Git History](#16-git-history)
17. [Findings: Bugs, Risks & Gaps](#17-findings-bugs-risks--gaps)
18. [Documentation vs. Code Discrepancies](#18-documentation-vs-code-discrepancies)
19. [Recommendations (Prioritized)](#19-recommendations-prioritized)
20. [Appendix: File Inventory](#20-appendix-file-inventory)

---

## 1. Executive Summary

**GrocerEase v2** is a server-rendered grocery e-commerce web app for the Nepali market. Prices are in NPR ("Rs."), it validates Nepali phone numbers, and it integrates the **eSewa** and **Khalti** payment gateways. It rewrites an older procedural PHP site (`GrocerEase-Website`, referenced but not in this repo) on **Laravel 13 / PHP 8.3**.

| Aspect | Summary |
|---|---|
| **Type** | Monolithic, server-rendered MVC web app (Blade templates, no SPA, no public API) |
| **Domain** | Product catalog → cart → checkout → online/COD payment → order tracking, plus an admin back-office |
| **Architecture** | Thin controllers + a **Services layer** (`CartService`, `OrderService`, `PaymentService`, `ProductService`) over Eloquent models. There are no repositories, despite what the docs say. |
| **Database** | SQLite locally and in tests; PostgreSQL in production (Docker Compose / AWS RDS / Neon) |
| **Payments** | eSewa ePay v2 (HMAC-SHA256 signed form POST + status API), Khalti ePayment v2 (initiate + lookup API), Cash on Delivery |
| **Storage** | Laravel Flysystem. Local disk by default; S3 / Cloudflare R2 disks are configured |
| **UI** | Bootstrap 5.3 + Font Awesome 6 + Google Fonts, all loaded from **CDNs**. The Vite/Tailwind toolchain only serves the unused default `welcome.blade.php`. |
| **Infra-as-code** | Multi-stage Dockerfile (Nginx + PHP-FPM + Supervisor), two Compose files, Terraform (AWS VPC/EC2/RDS/S3), Ansible (server hardening + Docker deploy), plus leftover Vercel and Nixpacks configs |
| **Tests** | 25 PHPUnit feature tests across 5 files (auth, cart, checkout, payments, security regressions) |
| **License** | MIT (© 2026 Rabin Mishra) |

**Overall assessment:** the application core is well structured. The checkout path takes row locks inside a transaction, payment verification fails closed with amount and ownership checks, cart operations are scoped to their owner, and there are security regression tests. The **deployment layer has blocking defects**: the production Compose stack uses Redis, but the image has no Redis client, and the `jobs` table is missing. Several functional bugs also need fixing before real use (see [§17](#17-findings-bugs-risks--gaps)).

---

## 2. Technology Stack

```mermaid
mindmap
  root((GrocerEase v2))
    Backend
      PHP 8.3
      Laravel 13.9
      Eloquent ORM
      Intervention Image 3 GD
      Guzzle via Http facade
      Flysystem S3 v3 / AWS SDK
    Data
      SQLite local/test
      PostgreSQL 16 prod
      Redis 7 optional
    Frontend
      Blade templates
      Bootstrap 5.3 CDN
      Font Awesome 6.4 CDN
      Google Fonts Outfit
      Vanilla JS fetch
      Vite 8 + Tailwind 4 unused by app pages
    Payments
      eSewa ePay v2
      Khalti ePayment v2
      Cash on Delivery
    DevOps
      Docker multi-stage
      Nginx + PHP-FPM + Supervisor
      Docker Compose prod/dev
      Terraform AWS
      Ansible
      Vercel / Nixpacks legacy
    Testing
      PHPUnit 12.5
      Http fake
      RefreshDatabase
```

| Layer | Technology | Version (from lock files) |
|---|---|---|
| Language | PHP | `^8.3` (platform) |
| Framework | `laravel/framework` | **v13.9.0** |
| Image processing | `intervention/image` (GD driver) | 3.11.8 |
| Object storage | `league/flysystem-aws-s3-v3` + `aws/aws-sdk-php` | 3.34.0 / 3.381.2 |
| HTTP client | `guzzlehttp/guzzle` (via `Http` facade) | 7.10.0 |
| API tokens | `laravel/sanctum` | v4.3.2 (*installed but unused*) |
| REPL | `laravel/tinker` | v3.0.2 |
| Tests | `phpunit/phpunit` | 12.5.25 |
| Build tool | `vite` / `laravel-vite-plugin` / `tailwindcss` | ^8.0 / ^3.1 / ^4.0 (*no `package-lock.json`*) |
| Web server (container) | Nginx + PHP-FPM on `php:8.3-fpm-alpine` | — |
| DB (prod) | `postgres:16-alpine` / AWS RDS Postgres 16 | — |
| Cache/session/queue (prod compose) | `redis:7-alpine` | — |
| Mail (dev) | `axllent/mailpit` | latest |

---

## 3. Repository Layout

```
ecom/
└── grocerease-v2/                     ← git repository root (Laravel app)
    ├── app/
    │   ├── Console/Commands/MigrateImages.php    # artisan grocerease:migrate-images
    │   ├── Http/
    │   │   ├── Controllers/
    │   │   │   ├── Admin/ {Dashboard,Product,Category,Brand,Order}Controller.php
    │   │   │   ├── Auth/  {Login,Register}Controller.php
    │   │   │   └── {Home,Product,Cart,Checkout,Order,Payment}Controller.php
    │   │   └── Middleware/AdminMiddleware.php    # 'admin' route alias
    │   ├── Models/  User, Address, Category, Brand, Product, ProductImage,
    │   │            Cart, CartItem, Order, OrderItem, Payment
    │   ├── Providers/ AppServiceProvider (empty), ViewServiceProvider (cart badge)
    │   └── Services/  CartService, OrderService, PaymentService, ProductService
    ├── bootstrap/ app.php (routing + middleware alias), providers.php
    ├── config/    app, auth, cache, database, filesystems (local/public/s3/r2),
    │              logging, mail, queue, services (esewa/khalti), session
    ├── database/
    │   ├── migrations/   14 files (12 domain + cache + sessions)
    │   ├── factories/    User, Category, Brand, Product
    │   └── seeders/      DatabaseSeeder (admin+test user), ProductSeeder (catalog)
    ├── resources/
    │   ├── views/        24 Blade templates (storefront, admin, auth, payment)
    │   ├── css/app.css   Tailwind entry (only used by welcome.blade.php)
    │   └── js/app.js     empty ("//")
    ├── routes/ web.php (all routes), console.php (inspire)
    ├── public/ index.php, .htaccess, robots.txt, favicon.ico, images/placeholder.jpg
    ├── storage/app/public/products/      seeded product images (tracked in git)
    ├── tests/Feature/    5 test classes · tests/Unit/ (empty)
    ├── docker/           nginx.conf, supervisord.conf, entrypoint.sh
    ├── Dockerfile, docker-compose.yml, docker-compose.dev.yml, .dockerignore
    ├── terraform/        main, variables, vpc, ec2, rds, s3, outputs (+ lock, tfvars example)
    ├── ansible/          ansible.cfg, inventory example, playbooks/, roles/{security,docker}
    ├── api/index.php + vercel.json       (Vercel serverless entry, legacy)
    ├── nixpacks.toml                     (Railway/Nixpacks, legacy)
    ├── composer.json/.lock, package.json, vite.config.js, phpunit.xml
    ├── README.md, local_testing_guide.md,
    ├── grocerease_v2_ultimate_documentation.{md,txt}  (AI-generated reports)
    └── .env.example, .editorconfig, .gitattributes, .gitignore, .npmrc, LICENSE
```

**Missing from the working tree (expected to be generated):** `vendor/`, `node_modules/`, `.env`, `database/database.sqlite`, `public/build/`, `public/storage` symlink.

---

## 4. System Architecture

### 4.1 Context Diagram

```mermaid
flowchart LR
    Customer([Customer browser])
    Admin([Admin browser])
    subgraph App["GrocerEase v2 (Laravel 13)"]
        Web[Web routes + Blade UI]
    end
    DB[(SQLite / PostgreSQL)]
    Redis[(Redis - optional)]
    Disk[(Local disk / S3 / Cloudflare R2)]
    Esewa[[eSewa ePay v2]]
    Khalti[[Khalti ePayment v2]]
    CDN[[jsDelivr / cdnjs / Google Fonts]]

    Customer -- HTTPS --> Web
    Admin -- HTTPS --> Web
    Web --> DB
    Web -. cache/session/queue .-> Redis
    Web --> Disk
    Web -- server-to-server status/lookup --> Esewa
    Web -- server-to-server initiate/lookup --> Khalti
    Customer -- signed form POST / redirect --> Esewa
    Customer -- redirect --> Khalti
    Customer -- CSS/JS/fonts --> CDN
```

### 4.2 Layered Architecture (as actually implemented)

```mermaid
flowchart TB
    subgraph HTTP["HTTP Layer"]
        R[routes/web.php]
        MW["Middleware: web group (session, CSRF), auth, guest, admin"]
        VC["ViewServiceProvider (injects cartCount and authUser into every view)"]
    end

    subgraph C["Controllers (thin)"]
        HC[HomeController]
        PC[ProductController]
        CC[CartController]
        CHC[CheckoutController]
        OC[OrderController]
        PayC[PaymentController]
        AuthC[Login/RegisterController]
        AdmC["Admin/*Controller (Dashboard, Product, Category, Brand, Order)"]
    end

    subgraph S["Services (business logic)"]
        PS[ProductService]
        CS[CartService]
        OS[OrderService]
        PayS[PaymentService]
    end

    subgraph M["Eloquent Models"]
        Models[User · Address · Category · Brand · Product · ProductImage · Cart · CartItem · Order · OrderItem · Payment]
    end

    subgraph I["Infrastructure"]
        DB[(Database)]
        FS[(Filesystem disk)]
        GW[[eSewa / Khalti APIs]]
    end

    R --> MW --> C
    PC --> PS
    CC --> CS
    CHC --> CS & OS
    OS --> CS
    PayC --> PayS
    AuthC --> CS
    VC --> CS
    HC --> Models
    AdmC --> Models
    AdmC --> FS
    S --> Models --> DB
    PayS --> GW
    Models -. ProductImage url accessor .-> FS
```

**Notes on the pattern**
- Several controllers bypass the services and query models directly (`HomeController`, `ProductController::show`, every Admin controller, `OrderController`). Some service methods are dead code: `ProductService::getHomepageProducts()` and `getFeaturedCategories()`.
- `OrderService` depends on `CartService` (constructor injection) so it can clear the cart inside the checkout transaction.
- Services are resolved by Laravel's container (auto-wiring). Nothing is registered in `AppServiceProvider`.

---

## 5. Request Lifecycle

```mermaid
sequenceDiagram
    autonumber
    participant B as Browser
    participant N as Nginx (container) / artisan serve
    participant F as PHP-FPM → public/index.php
    participant K as Laravel Kernel (bootstrap/app.php)
    participant MW as Middleware stack
    participant Ctl as Controller
    participant Svc as Service
    participant DB as Database
    participant V as Blade View (+ ViewServiceProvider composer)

    B->>N: GET /products?category_id=2
    N->>F: try_files → /index.php (FastCGI 127.0.0.1:9000)
    F->>K: handleRequest(Request::capture())
    K->>MW: web group: EncryptCookies, StartSession, ShareErrors, VerifyCsrfToken, SubstituteBindings
    MW->>Ctl: ProductController@index
    Ctl->>Svc: ProductService::getAllProducts($request->all())
    Svc->>DB: SELECT products WHERE status='active' AND ... LIMIT 16
    DB-->>Svc: rows + primaryImage eager-load
    Ctl->>V: view('products.index', ...)
    V->>Svc: CartService::getItemCount() (for EVERY rendered view)
    Svc->>DB: find/create cart, SUM(quantity)
    V-->>B: HTML (Bootstrap via CDN)
```

**Health check:** `GET /up` is registered by `withRouting(health: '/up')`. The Docker `HEALTHCHECK` calls `/` instead.

---

## 6. Data Model (Database Schema)

### 6.1 Entity-Relationship Diagram

```mermaid
erDiagram
    USERS ||--o{ ADDRESSES : has
    USERS ||--o| CARTS : "has (user cart)"
    USERS ||--o{ ORDERS : places
    CATEGORIES ||--o{ PRODUCTS : groups
    BRANDS ||--o{ PRODUCTS : makes
    PRODUCTS ||--o{ PRODUCT_IMAGES : has
    PRODUCTS ||--o{ CART_ITEMS : "in"
    PRODUCTS ||--o{ ORDER_ITEMS : "sold as"
    CARTS ||--o{ CART_ITEMS : contains
    ADDRESSES ||--o{ ORDERS : "ships to"
    ORDERS ||--o{ ORDER_ITEMS : contains
    ORDERS ||--o{ PAYMENTS : "paid via (latestOfMany)"

    USERS {
        bigint id PK
        string name "150"
        string username UK "100"
        string email UK
        timestamp email_verified_at "nullable"
        string phone "20, nullable"
        string password "bcrypt (hashed cast)"
        boolean is_admin "default false"
        string remember_token
    }
    ADDRESSES {
        bigint id PK
        bigint user_id FK "cascade"
        string address_line1 "300"
        string city "100"
        string district "default Kathmandu"
        boolean is_default
    }
    CATEGORIES {
        bigint id PK
        string title "100"
        string slug UK
    }
    BRANDS {
        bigint id PK
        string title "100"
        string slug UK
    }
    PRODUCTS {
        bigint id PK
        string title "200"
        string slug UK
        text description
        string keywords "500, nullable"
        decimal price "10,2"
        uint stock_quantity "default 0"
        bigint category_id FK "cascade"
        bigint brand_id FK "cascade"
        string status "active|inactive"
    }
    PRODUCT_IMAGES {
        bigint id PK
        bigint product_id FK "cascade"
        string image_path "500"
        boolean is_primary
        tinyint sort_order
    }
    CARTS {
        bigint id PK
        bigint user_id FK "nullable, nullOnDelete, indexed"
        string session_id "UUID, nullable, indexed"
    }
    CART_ITEMS {
        bigint id PK
        bigint cart_id FK "cascade"
        bigint product_id FK "cascade"
        uint quantity "default 1"
    }
    ORDERS {
        bigint id PK
        bigint user_id FK "restrict"
        bigint address_id FK "nullable, nullOnDelete"
        decimal subtotal
        decimal shipping_fee
        decimal total
        string payment_method "cod|esewa|khalti"
        string payment_status "pending|paid"
        string order_status "placed..cancelled"
        text notes
    }
    ORDER_ITEMS {
        bigint id PK
        bigint order_id FK "cascade"
        bigint product_id FK "restrict"
        string product_title "snapshot"
        decimal unit_price "snapshot"
        uint quantity
    }
    PAYMENTS {
        bigint id PK
        bigint order_id FK "cascade"
        string provider "esewa|khalti"
        string transaction_id "eSewa uuid or Khalti pidx"
        decimal amount
        string status "pending|completed|failed"
        json provider_response
        timestamp verified_at
    }
```

`cart_items` has a composite **unique (`cart_id`, `product_id`)**. The framework tables are `password_reset_tokens`, `sessions` and `cache` / `cache_locks`. **There is no `jobs`, `failed_jobs` or `job_batches` migration, and no Sanctum `personal_access_tokens` migration** (see §17).

### 6.2 Model Highlights

| Model | Casts / Accessors / Behavior |
|---|---|
| `User` | `password` → `hashed`, `is_admin` → bool; `isAdmin()`; `orders()` ordered latest; uses `HasApiTokens` (Sanctum, unused) |
| `Product` | `price` decimal:2; accessors `is_in_stock`, `formatted_price` ("Rs. x"); `creating` hook fills `slug` from title if empty; `images()` ordered by `sort_order`; `primaryImage()` hasOne where `is_primary` |
| `ProductImage` | `url` / `image_url` accessors → `Storage::disk(default)->url(path)` or `images/placeholder.jpg` |
| `Cart` | `item_count`, `total` accessors (lazy, N+1-prone) |
| `CartItem` / `OrderItem` | `line_total` accessor |
| `Order` | decimal casts; `payment()` = `hasOne(Payment)->latestOfMany()`; `status_badge_color` maps status to Bootstrap color |
| `Payment` | `provider_response` → array (JSON), `verified_at` → datetime |
| `Address` | `full_address` accessor |

### 6.3 Seed Data

- **ProductSeeder:** 7 categories (Fruits, Vegetables, Tea And Coffee, Dairy Products, Ice-Cream, Meat and Eggs, Sweetner), 9 brands, and **12 products**, each with `stock_quantity = 50` and 4 image rows pointing to `products/migrated/*.jpg|webp|png`. All 37 referenced image files are present in `storage/app/public/products/migrated/`.
- **DatabaseSeeder:** runs ProductSeeder, then creates `admin` (`admin@grocerease.com`, `is_admin=true`) and `testuser` (`test@grocerease.com`). Passwords come from `SEED_ADMIN_PASSWORD` / `SEED_TEST_PASSWORD`; if those are empty, a random `Str::password(16)` is generated and printed to the console once.

---

## 7. Route Map & Access Control

### 7.1 Routes (`routes/web.php`)

| Method | URI | Controller@action | Name | Guard |
|---|---|---|---|---|
| GET | `/` | `HomeController@index` | `home` | public |
| GET | `/products` | `ProductController@index` | `products.index` | public |
| GET | `/search?q=` | `ProductController@search` | `search` | public |
| GET | `/products/{slug}` | `ProductController@show` | `products.show` | public |
| GET | `/cart` | `CartController@index` | `cart.index` | public |
| POST | `/cart/add` | `CartController@add` | `cart.add` | public (CSRF) |
| PUT | `/cart/update` | `CartController@update` | `cart.update` | public (CSRF) |
| DELETE | `/cart/remove/{id}` | `CartController@remove` | `cart.remove` | public (CSRF) |
| GET/POST | `/login` | `LoginController@showForm/login` | `login`, `login.store` | `guest` |
| GET/POST | `/register` | `RegisterController@showForm/register` | `register`, `register.store` | `guest` |
| POST | `/logout` | `LoginController@logout` | `logout` | `auth` |
| GET | `/checkout` | `CheckoutController@index` | `checkout.index` | `auth` |
| POST | `/checkout/place-order` | `CheckoutController@placeOrder` | `checkout.placeOrder` | `auth` |
| GET | `/orders`, `/orders/{order}` | `OrderController@index/show` | `orders.*` | `auth` + owner check |
| GET | `/payment/{order}/esewa/initiate` | `PaymentController@initiateEsewa` | `payment.esewa.initiate` | `auth` + owner |
| GET | `/payment/esewa/success` | `PaymentController@esewaSuccess` | `payment.esewa.success` | `auth` + owner |
| GET | `/payment/esewa/failure` | `PaymentController@esewaFailure` | `payment.esewa.failure` | `auth` |
| GET | `/payment/{order}/khalti/initiate` | `PaymentController@initiateKhalti` | `payment.khalti.initiate` | `auth` + owner |
| GET | `/payment/khalti/success` | `PaymentController@khaltiSuccess` | `payment.khalti.success` | `auth` + owner |
| GET | `/admin` | redirect → `/admin/dashboard` | — | public redirect |
| GET | `/admin/dashboard` | `Admin\DashboardController@index` | `admin.dashboard` | `auth`+`admin` |
| * | `/admin/products[/...]` | `Admin\ProductController` (index, create, store, edit, update, destroy) | `admin.products.*` | `auth`+`admin` |
| * | `/admin/categories[/...]` | `Admin\CategoryController` (same 6) | `admin.categories.*` | `auth`+`admin` |
| * | `/admin/brands[/...]` | `Admin\BrandController` (same 6) | `admin.brands.*` | `auth`+`admin` |
| GET | `/admin/orders`, `/admin/orders/{order}` | `Admin\OrderController@index/show` | `admin.orders.*` | `auth`+`admin` |
| PATCH | `/admin/orders/{order}/status` | `Admin\OrderController@updateStatus` (JSON) | `admin.orders.updateStatus` | `auth`+`admin` |
| GET | `/up` | framework health route | — | public |

### 7.2 Guard Decision Flow

```mermaid
flowchart TD
    A[Incoming request] --> B{Route group?}
    B -- public --> P[Controller]
    B -- guest --> G{Logged in?}
    G -- yes --> GH[Redirect to home]
    G -- no --> P
    B -- auth --> AU{Logged in?}
    AU -- no --> L[Redirect /login, store intended URL]
    AU -- yes --> OWN{"Resource owned by user? (order / payment checks in controller)"}
    OWN -- no --> F403[403 / redirect with error]
    OWN -- yes --> P
    B -- "auth + admin" --> AU2{Logged in?}
    AU2 -- no --> L
    AU2 -- yes --> AD{"user.is_admin?"}
    AD -- no --> F["abort 403 'Access denied.'"]
    AD -- yes --> P
```

---

## 8. Core Business Flows

### 8.1 Catalog & Search

- **Home** (`HomeController`): all categories and brands with `products_count`, plus the **8 latest products**. This query does not filter `status='active'` (see §17).
- **Listing** (`ProductService::getAllProducts`): active products only. Optional filters are `category_id`, `brand_id`, `min_price`, `max_price` and `search` (LIKE on `title` or `keywords`). Pagination is 16 per page and preserves the query string.
- **Search** (`/search?q=`): `q` must be at least 2 characters; LIKE on title/keywords; 16 per page.
- **Detail** (`/products/{slug}`): active product by slug with images, category and brand, plus 4 related products from the same category.

### 8.2 Cart (guest → user merge)

```mermaid
flowchart TD
    S([Any request that renders a view or touches the cart]) --> A{Authenticated?}
    A -- yes --> U["Cart::firstOrCreate(user_id)"]
    A -- no --> SID{"session('cart_id') set?"}
    SID -- yes --> F{"Cart with session_id and no user_id exists?"}
    F -- yes --> GC[Use guest cart]
    F -- no --> NEW
    SID -- no --> NEW["Create cart with new UUID session_id; session.put('cart_id')"]
    NEW --> GC

    subgraph Add["POST /cart/add (product_id, qty 1..99)"]
        P1{"Product active and stock > 0?"} -- no --> E1[Back with error]
        P1 -- yes --> P2{Item already in cart?}
        P2 -- yes --> P3["qty = min(old + new, stock)"]
        P2 -- no --> P4["create item qty = min(new, stock)"]
    end

    subgraph Login["On login / register"]
        L1{"session has cart_id?"} -- yes --> L2["mergeGuestCartOnLogin: for each guest item,
        add to user cart (dedupe, cap at stock),
        then delete guest items + guest cart"]
    end
```

- **Ownership:** `updateQuantity` and `removeItem` always add `WHERE cart_id = <current cart>`, so a user cannot touch another user's items (covered by `SecurityTest`).
- **Quantity rules:** update clamps to the range 1..stock. Note that stock can be 0, in which case the quantity becomes 0.
- **Shipping display rule** (cart and checkout views): free if `subtotal > 2000`, otherwise Rs. 150.

### 8.3 Checkout (atomic, row-locked)

```mermaid
sequenceDiagram
    autonumber
    actor U as Customer
    participant CC as CheckoutController
    participant CS as CartService
    participant OS as OrderService
    participant DB as Database

    U->>CC: POST /checkout/place-order (payment_method, address_id | new address)
    CC->>CC: validate (address must belong to user, or new address fields)
    CC->>DB: BEGIN (outer transaction)
    alt new address
        CC->>DB: INSERT addresses (is_default = first address)
    end
    CC->>CS: getCartWithItems()
    CC->>OS: placeOrder(user, cart, data)
    OS->>DB: SAVEPOINT (DB::transaction nested)
    OS->>DB: SELECT * FROM products WHERE id IN (...) ORDER BY id FOR UPDATE
    loop each cart item
        OS->>OS: stock >= qty? else throw "'X' has only N left."
        OS->>OS: subtotal += locked price * qty
    end
    OS->>OS: shipping = subtotal < 2000 ? 150 : 0
    OS->>DB: INSERT orders (payment_status=pending, order_status=placed)
    loop each item
        OS->>DB: INSERT order_items (title + unit_price snapshot)
        OS->>DB: UPDATE products SET stock_quantity = stock_quantity - qty
    end
    OS->>DB: DELETE cart_items WHERE cart_id = ?
    OS-->>CC: Order
    CC->>DB: COMMIT
    alt cod
        CC-->>U: redirect /orders/{id}?placed=1
    else esewa
        CC-->>U: redirect /payment/{id}/esewa/initiate
    else khalti
        CC-->>U: redirect /payment/{id}/khalti/initiate
    end
    Note over CC,DB: Any exception → ROLLBACK (address insert also undone) → back() with error message
```

> Row locks take effect on PostgreSQL/MySQL. SQLite ignores `FOR UPDATE` but serializes writers at the database level.

### 8.4 eSewa Payment (ePay v2)

```mermaid
sequenceDiagram
    autonumber
    actor U as Customer browser
    participant PC as PaymentController
    participant PS as PaymentService
    participant DB as Database
    participant E as eSewa (rc-epay.esewa.com.np)

    U->>PC: GET /payment/{order}/esewa/initiate
    PC->>PC: order.user_id == auth id? else 403
    PC->>PS: initiateEsewa(order)
    PS->>PS: uuid = "{orderId}-{time()}"<br/>msg = "total_amount=..,transaction_uuid=..,product_code=.."<br/>signature = base64(HMAC-SHA256(msg, ESEWA_SECRET_KEY))
    PC->>DB: INSERT payments (provider=esewa, transaction_id=uuid, amount=total, status=pending)
    PC-->>U: esewa_redirect.blade.php (hidden form, auto-submits after 1 s)
    U->>E: POST form (amount, tax, total, uuid, product_code, success_url, failure_url, signed_field_names, signature)
    E-->>U: user pays on eSewa
    alt success
        E-->>U: 302 → /payment/esewa/success?data=<base64 JSON>
        U->>PC: GET success (session cookie, auth)
        PC->>PS: verifyEsewa(data)
        PS->>PS: decode → all signed fields present → required fields signed →<br/>recompute HMAC → hash_equals → product_code matches
        PS->>E: GET /api/epay/transaction/status/?product_code&total_amount&transaction_uuid (15 s timeout)
        E-->>PS: { status: "COMPLETE" }
        PS-->>PC: decoded data (or false on ANY failure)
        PC->>DB: find payment by uuid; owner check
        PC->>PC: toPaisa(signed total_amount) == toPaisa(stored amount)?
        alt match
            PC->>DB: payment → completed, verified_at; order.payment_status → paid
            PC-->>U: /orders/{id}?paid=1
        else mismatch
            PC->>DB: payment → failed
            PC-->>U: /orders with error
        end
    else failure / cancel
        E-->>U: → /payment/esewa/failure → /orders with error
    end
```

### 8.5 Khalti Payment (ePayment v2)

```mermaid
sequenceDiagram
    autonumber
    actor U as Customer browser
    participant PC as PaymentController
    participant PS as PaymentService
    participant DB as Database
    participant K as Khalti API

    U->>PC: GET /payment/{order}/khalti/initiate
    PC->>PC: owner check (403)
    PC->>PS: initiateKhalti(order)
    PS->>K: POST /epayment/initiate/ (Authorization: key SECRET)<br/>{return_url, website_url, amount = total*100, purchase_order_id, name, customer_info}
    K-->>PS: { pidx, payment_url, ... }
    PS-->>PC: pidx
    PC->>DB: INSERT payments (provider=khalti, transaction_id=pidx, status=pending)
    PC-->>U: redirect https://test-pay.khalti.com/?pidx=... (hard-coded)
    U->>K: pays
    K-->>U: → /payment/khalti/success?pidx=...&transaction_id=...&status=...
    U->>PC: GET success
    PC->>DB: payment by pidx (404-ish redirect if none); owner check
    PC->>PS: verifyKhalti(pidx)
    PS->>K: POST /epayment/lookup/ {pidx} (15 s timeout)
    K-->>PS: { status: "Completed", total_amount (paisa), ... }
    PC->>PC: lookup.total_amount == toPaisa(stored amount)?
    alt match
        PC->>DB: payment completed (idempotent), order paid
        PC-->>U: /orders/{id}?paid=1
    else
        PC->>DB: payment failed (never downgrades a completed one)
        PC-->>U: /orders/{id}?failed=1
    end
```

### 8.6 Order & Payment State Machines

**Order status** (`Admin\OrderController::updateStatus`, AJAX PATCH):

```mermaid
stateDiagram-v2
    [*] --> placed : checkout
    placed --> confirmed
    confirmed --> processing
    processing --> dispatched
    dispatched --> delivered
    placed --> cancelled
    confirmed --> cancelled
    processing --> cancelled
    dispatched --> cancelled
    delivered --> cancelled : allowed by bug (cancel check bypasses map)
    cancelled --> cancelled : allowed by bug
    delivered --> [*]
    cancelled --> [*]
```

**Payment status:**

```mermaid
stateDiagram-v2
    [*] --> pending : initiate (one row per initiate call)
    pending --> completed : verified + amount match
    pending --> failed : bad amount / lookup failed (Khalti) / amount mismatch (eSewa)
    failed --> completed : later valid callback (allowed)
    completed --> completed : idempotent
    note right of completed : order.payment_status = paid
```

`orders.payment_status` only ever moves `pending → paid`. Cancelling an order does **not** restock items or refund payments.

### 8.7 Admin Product & Image Pipeline

```mermaid
flowchart LR
    F[Admin form: 1-4 images, jpeg/png/jpg/webp, max 2 MB each] --> V[Laravel validation]
    V --> P["Product::create, slug = Str::slug(title) + '-' + time()"]
    P --> L{for each file}
    L --> R["Intervention ImageManager (GD) → read → scaleDown(800x800)"]
    R --> E["encode() (original format)"]
    E --> S["Storage::disk(FILESYSTEM_DISK)->put('products/{slug}/{rand}_{time}.{ext}')"]
    S --> DBI["product_images row (first = is_primary)"]
```

- **Update:** you can delete selected images (the primary is reassigned if needed) and add new ones up to 4 in total.
- **Delete:** a product that appears in any order is set to `inactive` instead of being deleted. Otherwise its files and `products/{slug}` directory are removed and the row is deleted.
- **Category/Brand delete:** blocked while products are attached.
- **Dashboard:** total orders, pending (`placed`) orders, revenue (sum of `total` where `payment_status='paid'`), product count, low-stock list (`stock_quantity < 5`) and the 5 most recent orders.

### 8.8 Legacy Image Migration Command

`php artisan grocerease:migrate-images` looks at every `product_images` row whose path has no `/` or starts with `legacy_images/`, and then:
1. If `products/migrated/{file}` already exists on the default disk, it updates the DB path only.
2. Otherwise, if `../GrocerEase-Website/admin_area/product_images/{file}` exists (a sibling legacy repo), it copies the file to the disk and updates the path.
3. Otherwise it logs "not found" and skips the row.

> The current seeder already writes `products/migrated/...` paths, so the command is a **no-op on a fresh seed**. It only matters for databases imported from the legacy site.

---

## 9. Frontend / Presentation Layer

| Area | Templates | Notes |
|---|---|---|
| Layouts | `layouts/app.blade.php` (storefront), `layouts/admin.blade.php` (sidebar admin) | Bootstrap 5.3.0 + Font Awesome 6.4.0 from CDN; Google Font "Outfit"; inline CSS for a green gradient footer with developer contact card |
| Storefront | `home`, `products/{index,show,search}`, `cart/index`, `checkout/index`, `orders/{index,show}` | Bootstrap grid; `container-fluid` widescreen; anchor smooth-scroll to `#categories-section`, `#brands-section`, `#contact-footer` |
| Auth | `auth/{login,register}` | Login accepts **email or username** in a single `identifier` field |
| Payment | `payment/esewa_redirect` | Standalone page; auto-submits hidden form to eSewa after 1 s; manual button after 3 s |
| Admin | `admin/dashboard`, `admin/products/{index,create,edit}`, `admin/categories/{index,edit}`, `admin/brands/{index,edit}`, `admin/orders/{index,show}` | Category/brand **create forms are inline on the index pages**; order status changes via `fetch()` PATCH with `X-CSRF-TOKEN` |
| Unused | `welcome.blade.php` | Laravel default page; the only consumer of `@vite`, Tailwind and `@fonts` (Bunny "Instrument Sans") |

**Global view data:** `ViewServiceProvider` adds `$cartCount` and `$authUser` to **every** view through `View::composer('*')`.

**JavaScript:** there is no bundled JS (`resources/js/app.js` contains only `//`). Inline scripts handle the image thumbnail switcher, payment-method radio styling, the eSewa auto-submit and the admin status AJAX call.

> **Implication:** `npm install && npm run build` is **not needed** for the storefront or admin UI to work. It only builds assets for the unused welcome page. The browser does need internet access to load the CDN assets.

---

## 10. Dependencies

### 10.1 PHP: `composer.json` (85 prod + 33 dev packages resolved in `composer.lock`)

| Package | Constraint | Locked | Purpose in this project |
|---|---|---|---|
| `php` | ^8.3 | — | Runtime |
| `laravel/framework` | ^13.8 | 13.9.0 | Framework (routing, Eloquent, Blade, validation, Http client, queues…) |
| `intervention/image` | ^3.0 | 3.11.8 | Admin product image resize (GD driver) |
| `league/flysystem-aws-s3-v3` | ^3.0 | 3.34.0 | `s3` and `r2` filesystem disks (pulls `aws/aws-sdk-php`) |
| `laravel/sanctum` | ^4.3 | 4.3.2 | `HasApiTokens` on `User`. **Not used**: no API routes, config or migration |
| `laravel/tinker` | ^3.0 | 3.0.2 | `php artisan tinker` REPL |
| **dev** `phpunit/phpunit` | ^12.5.12 | 12.5.25 | Test runner |
| **dev** `fakerphp/faker` | ^1.23 | 1.24.1 | Factories |
| **dev** `mockery/mockery` | ^1.6 | 1.6.12 | Mocking |
| **dev** `nunomaduro/collision` | ^8.6 | 8.9.4 | Pretty CLI errors |
| **dev** `laravel/pint` | ^1.27 | 1.29.1 | Code style fixer |
| **dev** `laravel/pail` | ^1.2.5 | 1.2.6 | Log tailing (`composer dev`) |
| **dev** `laravel/pao` | ^1.0.6 | 1.0.6 | Laravel dev tooling |

**PHP extensions required by locked packages:** `ctype, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring, openssl, pcre, session, simplexml, tokenizer`.
**Also required by this app's configuration:** `pdo` + `pdo_sqlite` (local/tests), `pdo_pgsql` (prod), `gd` (Intervention GD driver, with JPEG/WebP/FreeType support), `curl` (recommended for Guzzle). **Optional:** `redis` (phpredis, if Redis is used), `intl`, `bcmath`, `zip` (Composer dist installs), `opcache` (prod).

**Composer scripts**

| Script | What it does |
|---|---|
| `composer setup` | install → copy `.env` → `key:generate` → `migrate --force` → `npm install --ignore-scripts` → `npm run build` |
| `composer dev` | `concurrently`: `artisan serve` + `queue:listen` + `pail` + `vite` (queue:listen will fail: there is no `jobs` table) |
| `composer test` | `config:clear` + `artisan test` |

### 10.2 JavaScript: `package.json` (devDependencies only, **no lockfile committed**)

| Package | Constraint | Purpose |
|---|---|---|
| `vite` | ^8.0.0 | Asset bundler (requires Node ≥ 20.19 or ≥ 22.12) |
| `laravel-vite-plugin` | ^3.1 | Laravel integration + `bunny()` font helper |
| `tailwindcss` / `@tailwindcss/vite` | ^4.0.0 | CSS framework (only used by `welcome.blade.php`) |
| `concurrently` | ^9.0.1 | Used by `composer dev` |

`.npmrc`: `ignore-scripts=true`, `audit=true`.

### 10.3 Runtime CDN dependencies (loaded by the browser)

- `cdn.jsdelivr.net/npm/bootstrap@5.3.0` (CSS + JS bundle)
- `cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0`
- `fonts.googleapis.com` (Outfit)

None of these use Subresource Integrity (SRI) hashes.

### 10.4 External services

| Service | Used for | Config keys |
|---|---|---|
| eSewa ePay v2 (UAT `rc-epay.esewa.com.np`) | Payment form + status API | `ESEWA_PRODUCT_CODE`, `ESEWA_SECRET_KEY`, `ESEWA_PAYMENT_URL` |
| Khalti ePayment v2 (`a.khalti.com`, `test-pay.khalti.com`) | Initiate + lookup | `KHALTI_SECRET_KEY`, `KHALTI_INITIATE_URL`, `KHALTI_VERIFY_URL` |
| Cloudflare R2 / AWS S3 | Product media (optional) | `R2_*`, `AWS_*`, `FILESYSTEM_DISK` |
| Neon.tech / RDS Postgres | Production DB (per comments/Terraform) | `DB_*` |

---

## 11. Configuration & Environment Variables

### 11.1 Application-specific / important keys (`.env.example`)

| Key | Default in `.env.example` | Used by | Notes |
|---|---|---|---|
| `APP_NAME` | `Laravel` | layout titles, mail | Set it to `GrocerEase` |
| `APP_ENV` / `APP_DEBUG` | `local` / `true` | framework, entrypoint | Must be `production` / `false` in prod |
| `APP_KEY` | *(empty)* | encryption, sessions | `php artisan key:generate` |
| `APP_URL` | `http://localhost` | `public` disk URL, payment callback URLs (`route()`) | **Must be the real public URL** for eSewa/Khalti callbacks |
| `DB_CONNECTION` | `sqlite` | database | `pgsql` in prod (+ `DB_HOST/PORT/DATABASE/USERNAME/PASSWORD/SSLMODE`) |
| `SESSION_DRIVER` | `database` | sessions | `sessions` table exists |
| `CACHE_STORE` | `database` | cache | `cache` table exists |
| `QUEUE_CONNECTION` | `database` | queue | **`jobs` table does NOT exist** |
| `FILESYSTEM_DISK` | `local` | images (`local` root = `storage/app/public`, `serve: true`) | `r2` or `s3` for cloud |
| `REDIS_CLIENT` / `REDIS_HOST` / `REDIS_PORT` | `phpredis` / `127.0.0.1` / `6379` | redis | phpredis extension required |
| `MAIL_MAILER` | `log` | mail | Nothing in the app sends mail yet |
| `BCRYPT_ROUNDS` | `12` | hashing | `4` in phpunit |
| `SEED_ADMIN_PASSWORD` / `SEED_TEST_PASSWORD` | *(empty)* | `DatabaseSeeder` | Empty → random password printed once |
| `ESEWA_PRODUCT_CODE` | `EPAYTEST` | PaymentService | sandbox merchant |
| `ESEWA_SECRET_KEY` | `8gBm/:&EnhH.1/q` | PaymentService | eSewa's **public sandbox** key; replace in prod. No fallback in code |
| `ESEWA_PAYMENT_URL` | `https://rc-epay.esewa.com.np/api/epay/main/v2/form` | PaymentService | The status URL is derived by string-replacing `/main/v2/form` → `/transaction/status/` |
| `KHALTI_SECRET_KEY` | *(empty)* | PaymentService | Required for Khalti; no fallback |
| `KHALTI_INITIATE_URL` / `KHALTI_VERIFY_URL` | `https://a.khalti.com/api/v2/epayment/{initiate,lookup}/` | PaymentService | |
| `R2_ACCESS_KEY_ID` / `R2_SECRET_ACCESS_KEY` / `R2_REGION` / `R2_BUCKET` / `R2_ENDPOINT` / `R2_URL` | placeholders | `r2` disk | path-style endpoint forced |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` / `AWS_BUCKET` / `AWS_USE_PATH_STYLE_ENDPOINT` | empty | `s3` disk | `AWS_URL`, `AWS_ENDPOINT` also read |

### 11.2 Test environment (`phpunit.xml`)

`APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, `BCRYPT_ROUNDS=4`. The payment tests set their own test-only secrets with `config([...])`.

### 11.3 Docker Compose overrides

| Var | `docker-compose.yml` (prod) | `docker-compose.dev.yml` |
|---|---|---|
| DB | `pgsql`, host `postgres` | `sqlite` at `/var/www/html/database/database.sqlite` |
| Cache | `redis` | `redis` |
| Session | `redis` | `database` |
| Queue | `redis` | `database` |
| Mail | — | `smtp` → `mailpit:1025` |
| Port | `${PORT:-80}:80` | `8000:80` (+ 6379, 8025, 1025 exposed) |

---

## 12. System Requirements (What to Install)

### 12.1 Option A: native local development (recommended for coding)

| Requirement | Version | Why |
|---|---|---|
| **PHP** | **8.3.x or newer** (CLI) | `laravel/framework 13` and `phpunit 12` require ≥ 8.3 |
| PHP extensions | `ctype curl dom fileinfo filter gd hash iconv json libxml mbstring openssl pcre pdo pdo_sqlite session simplexml tokenizer xml zip` (+ `pdo_pgsql` for Postgres, `redis` for Redis, `intl` recommended) | Framework, Intervention GD, DB drivers |
| **Composer** | 2.x | PHP dependency install |
| **SQLite** | 3.x (via `pdo_sqlite`) | Default local DB, no server needed |
| Node.js + npm | Node ≥ 20.19 / ≥ 22.12, npm ≥ 10 | *Optional*: only for `npm run build` (welcome page assets) and `composer dev` |
| Git | any | Source control |
| Internet access | — | CDN assets in the browser; eSewa/Khalti sandbox calls |

Ubuntu 24.04 example package set (for reference only; adjust to your distro):

```bash
sudo apt install php8.3-cli php8.3-sqlite3 php8.3-pgsql php8.3-mbstring php8.3-xml \
                 php8.3-curl php8.3-gd php8.3-zip php8.3-intl php8.3-bcmath composer
# optional: php8.3-redis, nodejs (≥ 20.19)
```

**State of this machine (checked during the analysis):**

| Tool | Found | Meets requirement? |
|---|---|---|
| PHP | 8.3.6 with gd, pdo_sqlite, pdo_pgsql, mbstring, intl, curl, zip, xml, bcmath, opcache… | ✅ (no `redis` extension) |
| Composer | 2.7.1 | ✅ |
| Node / npm | 26.14.0 / 11.21.3 | ✅ |
| Docker | 29.10.2 | ✅ |
| Terraform | 1.15.7 | ✅ (≥ 1.5 required) |
| Ansible | not installed | ❌ needed only for server provisioning |
| sqlite3 / psql | 3.45.1 / 16.16 | ✅ |
| `vendor/`, `node_modules/`, `.env`, `database.sqlite` | absent | must be created (see §13) |

### 12.2 Option B: Docker

| Requirement | Version |
|---|---|
| Docker Engine | 24+ (with BuildKit) |
| Docker Compose plugin | v2 (`docker compose`) |
| Free ports | dev: 8000, 6379, 8025, 1025 · prod: 80 (or `$PORT`) |

### 12.3 Option C: cloud deployment tooling

| Tool | Version | For |
|---|---|---|
| Terraform | ≥ 1.5.0 (providers: `hashicorp/aws ~> 5.0` → locked 5.100.0, `hashicorp/random ~> 3.5` → locked 3.9.0) | AWS VPC/EC2/RDS/S3 |
| AWS account + credentials | — | Terraform provider |
| SSH key pair | RSA/ED25519 | `ssh_public_key` var + Ansible `~/.ssh/id_rsa` |
| Ansible | ansible-core 2.15+ with **community.general** collection (for the `ufw` module and the `yaml` stdout callback) | Server setup and deploy |
| Python 3 on target | `/usr/bin/python3` | Ansible managed node (Ubuntu 24.04 AMI) |

---

## 13. Running the Project

### 13.1 Native (SQLite)

```mermaid
flowchart LR
    A[cp .env.example .env] --> B[composer install]
    B --> C[php artisan key:generate]
    C --> D["set SEED_* passwords (optional)"]
    D --> E["php artisan migrate --seed
    (creates database.sqlite if missing)"]
    E --> F[php artisan storage:link]
    F --> G["npm install && npm run build (optional)"]
    G --> H[php artisan serve → :8000]
```

```bash
cd grocerease-v2
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed        # prints generated admin/test passwords if SEED_* are empty
php artisan storage:link          # exposes storage/app/public at /storage (images also served via local disk "serve")
php artisan serve                 # http://127.0.0.1:8000
php artisan test                  # or ./vendor/bin/phpunit
```

- **Admin login:** `admin` or `admin@grocerease.com` with the seeded password → `/admin/dashboard`.
- **Customer login:** `testuser` / `test@grocerease.com`.
- **Logs:** `storage/logs/laravel.log` (`tail -f`, or `php artisan pail`).
- **Khalti** needs `KHALTI_SECRET_KEY` from a Khalti sandbox merchant account. **eSewa** works with the bundled UAT credentials, but its callback must reach your `APP_URL`, which means a public URL or tunnel when the success redirect lands in the browser.

### 13.2 Docker (dev)

```bash
docker compose -f docker-compose.dev.yml up --build   # http://localhost:8000, Mailpit UI http://localhost:8025
```

Caveats (see §17): the bind mount `.:/var/www/html` hides the image's `public/build` (harmless, because the UI uses CDNs). The entrypoint `chown`s your host checkout to `www-data`. The Supervisor queue workers will log errors because the `jobs` table is missing.

### 13.3 Docker (production-style)

```bash
# requires APP_KEY, DB_*, APP_URL in the shell env or a .env file next to the compose file
docker compose up -d --build
```

⚠️ As written, this stack sets `CACHE_STORE/SESSION_DRIVER/QUEUE_CONNECTION=redis`, but the image has **no Redis client** (neither the phpredis extension nor `predis/predis`). Every request will fail until that is fixed (§17, F-1).

---

## 14. Testing

| File | Tests | What it covers |
|---|---|---|
| `Stage3VerificationTest` | 10 | Home page renders seeded data; register (valid, duplicate username, invalid Nepali phone); login (email), invalid login, logout; non-admin gets 403 on `/admin/dashboard`; admin is not 403 |
| `Stage5CartTest` | 1 | Guest adds the same product twice → one row with qty 2; "Please login to checkout" shown |
| `Stage6CheckoutTest` | 2 | Successful checkout decrements stock and clears cart; insufficient stock → error and **new address rolled back** |
| `Stage7PaymentTest` | 1 | eSewa checkout redirects to initiate; form has signed fields; pending payment row created |
| `SecurityTest` | 11 | Admin guard (guest redirect, 403 without credential leak); cross-user cart item update/remove → 404; eSewa tampered signature / amount mismatch / status-API 500 / valid / other user's order; Khalti correct amount / wrong amount / lookup 500. Uses `Http::fake` + `Http::preventStrayRequests()` |
| **Total** | **25** | All Feature tests; `tests/Unit/` is empty |

- All classes use `RefreshDatabase` with `$seed = true` (in-memory SQLite).
- **Not covered:** admin CRUD (products/images/categories/brands), admin order status transitions, Khalti initiate, guest cart merge on login, search/filters, the `MigrateImages` command, and concurrency/locking on a real Postgres.
- **Status:** not run during this analysis (`vendor/` absent). Run it with `composer install && php artisan test`.

---

## 15. Deployment & Infrastructure

### 15.1 Container image (`Dockerfile`, 3 stages)

```mermaid
flowchart LR
    subgraph S1["Stage 1: node:20-alpine"]
        N1[npm install --ignore-scripts] --> N2[npm run build → public/build]
    end
    subgraph S2["Stage 2: composer:2"]
        C1["composer install --no-dev --optimize-autoloader --no-scripts → vendor/"]
    end
    subgraph S3["Stage 3: php:8.3-fpm-alpine (runtime)"]
        R1["apk: nginx supervisor bash curl git libpng/jpeg/freetype libzip libxml2 icu oniguruma postgresql-dev sqlite-dev ..."]
        R2["docker-php-ext-install: pdo pdo_pgsql pdo_sqlite gd mbstring zip xml intl opcache bcmath exif fileinfo"]
        R3[php.ini-production, nginx.conf, supervisord.conf]
        R4["COPY . . + vendor + public/build → chown www-data"]
        R1 --> R2 --> R3 --> R4
    end
    N2 --> R4
    C1 --> R4
    R4 --> EP["ENTRYPOINT entrypoint.sh → CMD supervisord"]
```

**Inside the running container:**

```mermaid
flowchart TB
    subgraph Container["grocerease_app (port 80)"]
        SV[supervisord - PID 1 after exec]
        SV --> FPM["php-fpm :9000 (priority 5)"]
        SV --> NG["nginx :80 (priority 10)"]
        SV --> QW["2 × artisan queue:work (www-data)"]
        SV --> SCH["scheduler loop: schedule:run every 60 s"]
        NG -- "FastCGI *.php" --> FPM
        NG -- "static files, 1y cache" --> PUB[/var/www/html/public/]
    end
    EPS["entrypoint.sh: mkdir/chown storage → storage:link → config/route/view/event cache (prod) or clear (dev) → migrate --force (unless SKIP_MIGRATIONS=true) → exec CMD"] --> SV
```

Nginx adds `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `X-XSS-Protection` and `Referrer-Policy`, sets `client_max_body_size 25M`, enables gzip and hides `server_tokens`.

### 15.2 Compose topologies

```mermaid
flowchart LR
    subgraph prod["docker-compose.yml (grocerease-net)"]
        A1[app :80] --> P1[(postgres:16-alpine<br/>vol postgres-data)]
        A1 --> RD1[(redis:7-alpine<br/>vol redis-data)]
        A1 --- V1[[vol storage-data → storage/app/public]]
    end
    subgraph dev["docker-compose.dev.yml (grocerease-dev-net)"]
        A2["app :8000→80<br/>bind mount . + anon vendor vol"] --> RD2[(redis :6379)]
        A2 --> MP[mailpit :8025 UI / :1025 SMTP]
        A2 --- SQ[(SQLite file in bind mount)]
    end
```

The `app` service waits for the Postgres (`pg_isready`) and Redis (`redis-cli ping`) health checks before starting.

### 15.3 AWS (Terraform)

```mermaid
flowchart TB
    subgraph AWS["AWS region (default us-east-1)"]
        subgraph VPC["VPC 10.0.0.0/16"]
            IGW[Internet Gateway]
            subgraph PubA["public-a 10.0.1.0/24"]
                EC2["EC2 Ubuntu 24.04 (t3.medium)<br/>30 GB gp3 encrypted<br/>user_data: curl git ufw fail2ban"]
            end
            subgraph PubB["public-b 10.0.2.0/24"]
                X[(unused)]
            end
            subgraph PrivA["private-a 10.0.10.0/24"]
                RDS[("RDS PostgreSQL 16<br/>db.t4g.micro, 20→100 GB gp3<br/>not public, single-AZ")]
            end
            subgraph PrivB["private-b 10.0.11.0/24"]
                RDSB[(DB subnet group member)]
            end
        end
        EIP[Elastic IP] --- EC2
        S3[("S3 grocerease-media-env-random<br/>public-access-block OFF, CORS *")]
    end
    Internet((Internet)) -- "22/80/443 from 0.0.0.0/0 (web_sg)" --> EIP
    EC2 -- "5432 (db_sg allows web_sg only)" --> RDS
```

**Outputs:** `server_public_ip`, `rds_endpoint`, `s3_bucket_name`, `ssh_connection_command`.
**Inputs:** `aws_region`, `environment`, `vpc_cidr`, `instance_type`, `db_instance_class`, `db_name`, `db_username`, `db_password` (sensitive, required), `ssh_public_key` (required).

### 15.4 Ansible provisioning & deploy pipeline

```mermaid
sequenceDiagram
    autonumber
    participant Op as Operator
    participant TF as Terraform
    participant AN as Ansible
    participant EC2 as EC2 host
    participant GH as GitHub

    Op->>TF: terraform init / apply (tfvars)
    TF-->>Op: server_public_ip, rds_endpoint, s3 bucket
    Op->>Op: write ansible/inventory/hosts.ini from example
    Op->>AN: ansible-playbook playbooks/setup-server.yml
    AN->>EC2: role security: ufw allow 22/80/443, enable deny-by-default; fail2ban
    AN->>EC2: role docker: Docker CE apt repo, docker-ce + compose plugin, add user to docker group
    AN->>EC2: mkdir /var/www/grocerease-v2; git htop unzip curl
    Op->>AN: ansible-playbook playbooks/deploy.yml
    AN->>GH: git clone/pull (git_repo, main) — URL points to ProjectBackend.git ⚠
    AN->>EC2: copy ../templates/production.env → .env (file missing; ignore_errors)
    AN->>EC2: docker compose build --pull && up -d --remove-orphans
    AN->>EC2: docker image prune -f
    AN->>EC2: GET http://localhost/ until 200 (5 retries × 5 s)
```

### 15.5 Legacy / alternative targets

| File | Target | Status |
|---|---|---|
| `vercel.json` + `api/index.php` | Vercel serverless (`@vercel/php` builder, routes everything to `api/index.php`) | Probably non-functional: read-only filesystem (Laravel needs writable `storage/`, `bootstrap/cache`), no DB setup, and the builder name differs from the community `vercel-php` runtime |
| `nixpacks.toml` | Railway / Nixpacks (PHP 8.3 + extensions, `config:cache` at build, `migrate --force && storage:link && artisan serve` at start) | Legacy (Railway config removed in `b72d61d`). Uses `artisan serve` in production, and the config is cached at build time before runtime env vars exist |

---

## 16. Git History

23 commits. The timeline runs from 2026-05-18 (initial commit, "Laravel 11" in the message) to December 2026.

```mermaid
gitGraph
    commit id: "002210b initial (L11)"
    commit id: "6205a06 vercel"
    commit id: "cbb2d68 railway/nixpacks"
    commit id: "…procfile/railway fixes"
    commit id: "890d828 commit seeded images"
    commit id: "4840b95 live URLs in README"
    commit id: "1f94ee9 DevOps: Docker/Ansible/TF"
    commit id: "87e5b2a MIT license"
    branch security-hardening
    commit id: "2214a5c sec1 remove published creds"
    commit id: "02f16b6 sec2 lockForUpdate"
    commit id: "4b1f67c sec3 rm cart middleware stub"
    commit id: "b9c1c6b sec4 fail-closed payments"
    commit id: "efe8dcf sec5 README alignment"
    commit id: "91149c7 sec6 security tests"
    commit id: "c013bc1 sec7 callback ownership"
    commit id: "b6b5ad8 sec8 Khalti tests"
    commit id: "0a5da24 sec10 docs"
    commit id: "b72d61d rm Railway config"
    checkout main
    merge security-hardening id: "cf44826 PR #1"
```

> Commit `2214a5c` removed admin credentials that had been published in docs. They remain in git history (an old README listed an admin password that `SecurityTest` asserts no longer appears on the 403 page). **If those credentials were ever used on a live deployment, rotate them.**

---

## 17. Findings: Bugs, Risks & Gaps

Severity: 🔴 blocking/high · 🟠 medium · 🟡 low/cleanup.

### 17.1 Deployment / infrastructure

| ID | Sev | Finding | Location |
|---|---|---|---|
| F-1 | 🔴 | **Production compose uses Redis for cache, session and queue, but the image has no Redis client.** There is no `pecl install redis`/phpredis and no `predis/predis` in `composer.lock`, while `REDIS_CLIENT` defaults to `phpredis`. Every request needing session/cache throws `Class "Redis" not found`. | `docker-compose.yml:25-27`, `Dockerfile:63-77`, `config/database.php:148` |
| F-2 | 🔴 | **No `jobs` / `failed_jobs` migrations.** `QUEUE_CONNECTION=database` is the default and is used in dev compose, and Supervisor starts 2 `queue:work` processes. Those crash-loop with "no such table: jobs" (`composer dev`'s `queue:listen` too). Nothing is actually queued in the app. | `database/migrations/`, `docker/supervisord.conf`, `.env.example` |
| F-3 | 🟠 | `apk add --no-linux-headers` is most likely not a valid `apk` option and would fail the build. Verify with a build. Re-installing the bundled extensions (`mbstring`, `xml`, `fileinfo`) with `docker-php-ext-install` is redundant and may fail. | `Dockerfile:44`, `:65` |
| F-4 | 🟠 | Terraform creates **RDS and S3, but nothing wires them to the app.** `docker-compose.yml` hard-codes `DB_HOST: postgres` (a local container), the app has no S3 env, and the EC2 instance has no IAM instance profile for S3. The S3 public-access block is disabled, but there is no bucket policy (objects are not readable anyway), and CORS allows `*` for PUT/POST. | `docker-compose.yml:20`, `terraform/s3.tf`, `terraform/ec2.tf` |
| F-5 | 🟠 | SSH (22) open to `0.0.0.0/0`; RDS has `skip_final_snapshot = true`, `deletion_protection = false`, single-AZ. There is no TLS termination anywhere (Nginx listens on 80 only, and port 443 is open but unused). No remote Terraform state backend. | `terraform/vpc.tf:116`, `terraform/rds.tf:23-26`, `docker/nginx.conf` |
| F-6 | 🟠 | Ansible deploy clones `…/ProjectBackend.git`, but the actual repo is `…/grocerease-v2.git`. It copies `../templates/production.env`, which does not exist (the error is swallowed by `ignore_errors`), so compose starts with no `APP_KEY`. | `ansible/playbooks/deploy.yml:8,21`, `ansible/inventory/hosts.ini.example:11` |
| F-7 | 🟡 | `stdout_callback = yaml` depends on community.general and was removed in recent versions. Use `callback_result_format = yaml` instead. The `[database]` inventory group is unused. The Docker apt repo is pinned to `arch=amd64`. | `ansible/ansible.cfg:8` |
| F-8 | 🟡 | `php.ini-production` defaults (`upload_max_filesize=2M`, `post_max_size=8M`) make a 4 × 2 MB image upload exceed the POST limit, even though Nginx allows 25 MB. | `Dockerfile:80` |
| F-9 | 🟡 | Dev compose bind mount: the entrypoint `chown -R www-data` changes **host** file ownership, and `public/build` from the image is hidden. | `docker-compose.dev.yml`, `docker/entrypoint.sh` |
| F-10 | 🟡 | No `package-lock.json`, so npm installs are not reproducible. The Docker healthcheck hits `/` (full DB-backed page) instead of `/up`. | `Dockerfile:4-10,101` |

### 17.2 Application logic

| ID | Sev | Finding | Location |
|---|---|---|---|
| A-1 | 🔴 | **Khalti redirect is hard-coded to `https://test-pay.khalti.com/?pidx=…`** instead of using the `payment_url` returned by the initiate API, so it breaks in production. Also check that `a.khalti.com` (API) and `test-pay` (sandbox UI) belong to the same environment in current Khalti docs. | `PaymentController.php:112` |
| A-2 | 🟠 | **Khalti amount is a float:** `$order->total * 100` on a decimal string gives e.g. `16500.0`, and is prone to float rounding (`0.29*100 = 28.999…`). Khalti expects an integer number of paisa. Use `(int) round(... * 100)`, like `toPaisa()` already does. | `PaymentService.php:153` |
| A-3 | 🟠 | **Unpaid online orders keep stock reserved forever.** Stock is decremented at order placement for eSewa/Khalti, and there is no expiry or restock if payment is abandoned or fails. The customer UI has no "retry payment" button. | `OrderService.php:79`, `orders/show.blade.php` |
| A-4 | 🟠 | Payment initiate endpoints do not check `payment_status` / `payment_method`. A paid or COD order can be re-initiated, and every call inserts a new `pending` payment row. | `PaymentController.php:21-37,95-116` |
| A-5 | 🟠 | Admin status update: `if ($newStatus === 'cancelled' \|\| …)` lets **delivered → cancelled** and cancelled → cancelled through. Cancelling never restocks items or flags refunds. | `Admin/OrderController.php:56` |
| A-6 | 🟠 | **Home page shows inactive products** (`Product::latest()->limit(8)` has no status filter), and their links 404 because `getProductBySlug` requires `active`. | `HomeController.php:16` |
| A-7 | 🟠 | **Guest carts are created on every page view.** `View::composer('*')` → `getItemCount()` → `getOrCreateCart()` inserts a `carts` row for every new session (bots included), and runs for every view and partial rendered. There is no cleanup job. | `ViewServiceProvider.php:25`, `CartService.php:14-34` |
| A-8 | 🟠 | **Missing views** `admin/brands/create.blade.php` and `admin/categories/create.blade.php`. The `create` routes are registered, so `/admin/brands/create` and `/admin/categories/create` return 500. (The index pages carry inline create forms.) | `routes/web.php` resource `only([...'create'...])` |
| A-9 | 🟠 | **Broken placeholder image:** all views fall back to `images/placeholder.png`, but only `public/images/placeholder.jpg` exists. | 9 Blade files (e.g. `home.blade.php:26`) |
| A-10 | 🟠 | No **login throttling / rate limiting** on `POST /login`, `/register`, or the payment callbacks, so brute force is possible. | `routes/web.php` |
| A-11 | 🟡 | Checkout shows raw exception messages to the user (`$e->getMessage()`), which can leak SQL or internal errors. | `CheckoutController.php:101` |
| A-12 | 🟡 | Shipping boundary mismatch: views charge Rs. 150 when `subtotal ≤ 2000` (`> 2000` is free), but `OrderService` charges 150 only when `< 2000`. At exactly Rs. 2000 the UI shows 150 and the order charges 0. | `cart/index.blade.php:85`, `checkout/index.blade.php:142`, `OrderService.php:54` |
| A-13 | 🟡 | `CartItem::create([... 'price' => ...])`: there is no `price` column and it is not fillable, so it is silently dropped. The `getSubtotal()` fallback `$item->price` is therefore always null. | `CartService.php:58,103,134` |
| A-14 | 🟡 | Cart merge and update can produce **quantity 0** rows when stock is 0, and they don't check the product is still `active`. | `CartService.php:78-81,124-135` |
| A-15 | 🟡 | `ProductService::getFeaturedCategories()` uses `having()` on an aliased `withCount` without `groupBy`, which fails on PostgreSQL. It is currently unused, as is `getHomepageProducts()`. | `ProductService.php:70-75` |
| A-16 | 🟡 | `LIKE` search is case-sensitive on PostgreSQL (use `ILIKE` / `whereLike`). The admin search has the same issue. | `ProductService.php:43,63` |
| A-17 | 🟡 | `User::$fillable` includes `is_admin`. The current controllers whitelist fields explicitly, but a future `User::create($request->all())` would allow privilege escalation. | `User.php` |
| A-18 | 🟡 | Sanctum is installed (`HasApiTokens`) without config, migration or API routes. That is dead weight. | `composer.json`, `User.php` |
| A-19 | 🟡 | N+1 queries: `CartService::getSubtotal()` re-fetches the cart and lazy-loads products; the `Cart::total` accessor does the same. `CartController@index` resolves the cart twice. | `CartService.php:97-108` |
| A-20 | 🟡 | `OrderController::show` compares `user_id !== auth()->id()` strictly without an int cast, unlike `PaymentController::ownsPayment()`. This is safe on current PDO drivers but inconsistent. | `OrderController.php:18` |
| A-21 | 🟡 | CDN assets load without SRI hashes, and there is no Content-Security-Policy. | `layouts/*.blade.php` |
| A-22 | 🟡 | Stale/unused files: `welcome.blade.php`, Vite/Tailwind pipeline, `resources/js/app.js`, the duplicated header comment block in `routes/web.php`, the stale comment in `Stage5CartTest` ("seeder only creates categories"), and the speculative comments in `Stage3VerificationTest::test_admin_login`. | various |

### 17.3 What is done well

- ✅ Checkout uses a transaction, locks rows in a deterministic order (`ORDER BY id FOR UPDATE`), snapshots prices, and rolls back the new address on failure.
- ✅ eSewa verification fails closed: required signed fields, constant-time HMAC comparison, product-code check, status API confirmation, amount match, and ownership check.
- ✅ Khalti verification: lookup must report `Completed`, the amount must match in paisa, completed payments are never downgraded, and ownership is checked.
- ✅ No hard-coded secrets in code. Seed passwords come from env or are randomly generated.
- ✅ Cart mutations are scoped to the owner's cart. Admin routes are double-guarded (`auth` + `admin`).
- ✅ CSRF on all forms, including the AJAX PATCH. Session ID regenerated on login and invalidated on logout.
- ✅ Strong registration validation (username regex, Nepali phone regex, password with an uppercase letter and a digit, `confirmed`).
- ✅ Security regression tests with `Http::preventStrayRequests()`.
- ✅ Referential integrity: `restrictOnDelete` on `order_items.product_id` and `orders.user_id`; soft-retire products that have orders.

---

## 18. Documentation vs. Code Discrepancies

| Claim (source) | Reality in code |
|---|---|
| "Built with Laravel **11**" (`grocerease_v2_ultimate_documentation.txt`, initial commit) | `laravel/framework` **13.9.0** (README correctly says 13) |
| "**Service-Repository** Pattern" (README, docs) | Services only. No repository classes exist |
| 403 page "instructing them exactly how to log out… and log in as admin" (docs) | Plain `abort(403, 'Access denied.')` (README is correct) |
| "Uses `sharedLock`/`lockForUpdate`" (docs) | Only `lockForUpdate` |
| "scanned all **48** legacy catalog images" (docs, testing guide) | Seeder references **37** distinct files (12 products × 4 rows) |
| "DigitalOcean Spaces" support (README/docs) | Only `s3` and `r2` disks configured (Spaces would work through `s3` with an endpoint, but nothing is set up) |
| "Bootstrap 5" + "Tailwind" toolchain implied by Vite config | UI is Bootstrap via CDN; Tailwind is unused by app pages |
| README Stage 8: "range-based date filters and … AJAX order status transition validation" | ✅ Present, but the transition validation has the cancel bypass (A-5) |
| `local_testing_guide.md` links to `/home/rabin/Documents/GrocerEase/...` | Absolute paths from a different machine layout |
| `.txt` doc mentions "WebSockets" in the architecture diagram | No broadcasting/WebSockets (`BROADCAST_CONNECTION=log`) |
| Docs claim the "Admin Terminal" link is hidden from non-admins | ✅ True (`@if($authUser->isAdmin())`) |

---

## 19. Recommendations (Prioritized)

1. **Make the production container work:** install phpredis (`pecl install redis`) or add `predis/predis` and set `REDIS_CLIENT=predis`. Add the `jobs` / `failed_jobs` / `job_batches` migrations (`php artisan make:queue-table`, `make:queue-failed-table`), or switch to `QUEUE_CONNECTION=sync` and drop the workers. Fix the `apk` flag.
2. **Fix the payment edge cases:** use Khalti's `payment_url`, send integer paisa, block re-initiation of paid or non-matching orders, and add a "Pay now" retry for pending online orders.
3. **Release inventory** for unpaid online orders after a timeout (scheduled command; the scheduler loop already exists in Supervisor), and restock on cancellation. Fix the cancel-transition bypass.
4. **Fix the UI bugs:** `placeholder.png` → `.jpg`, the missing admin `create` views (or remove `create` from the resource `only()`), the home page active filter, and the shipping boundary.
5. **Harden auth:** `throttle:login` on login/register; remove `is_admin` from `$fillable`; show generic checkout errors and log the details.
6. **Stop creating carts on read paths:** add a read-only `getItemCount` that doesn't create a cart, and prune stale guest carts on a schedule.
7. **Infra:** wire RDS/S3 into compose via env (drop the local postgres in that topology), add an IAM instance profile, restrict SSH CIDR, add TLS (Caddy/Certbot or an ALB with ACM), enable RDS deletion protection and final snapshots, use a remote Terraform state backend, and fix the Ansible repo URL and `.env` templating (Ansible Vault).
8. **Repo hygiene:** commit `package-lock.json`, remove or archive the Vercel/Nixpacks configs and the unused welcome/Tailwind assets, remove Sanctum or finish wiring it, reconcile the docs, and add tests for admin CRUD, cart merge and status transitions. Add CI (GitHub Actions: Pint + PHPUnit, plus a Postgres service to exercise the locking).

---

## 20. Appendix: File Inventory

| Category | Count | Files |
|---|---|---|
| Controllers | 14 | `Controller`, `Home`, `Product`, `Cart`, `Checkout`, `Order`, `Payment`, `Auth/{Login,Register}`, `Admin/{Dashboard,Product,Category,Brand,Order}` |
| Services | 4 | `Cart`, `Order`, `Payment`, `Product` |
| Models | 11 | `User`, `Address`, `Category`, `Brand`, `Product`, `ProductImage`, `Cart`, `CartItem`, `Order`, `OrderItem`, `Payment` |
| Middleware | 1 | `AdminMiddleware` |
| Providers | 2 | `AppServiceProvider` (empty), `ViewServiceProvider` |
| Console commands | 1 | `MigrateImages` (`grocerease:migrate-images`) |
| Migrations | 14 | 12 domain + `cache` + `sessions` |
| Factories / Seeders | 4 / 2 | |
| Blade views | 24 | 1 unused (`welcome`) |
| Config files | 10 | `app, auth, cache, database, filesystems, logging, mail, queue, services, session` |
| Tests | 5 classes / 25 tests | Feature only |
| Docker | 6 | `Dockerfile`, 2 compose, `.dockerignore`, `docker/{nginx.conf,supervisord.conf,entrypoint.sh}` |
| Terraform | 9 | 7 `.tf`, lock file, tfvars example |
| Ansible | 6 | cfg, inventory example, 2 playbooks, 2 roles |
| Seeded media | 38 | 37 seed images + 1 admin-uploaded test image (`products/current-spicy-noodles-…`) |
| Docs | 4 | `README.md`, `local_testing_guide.md`, `grocerease_v2_ultimate_documentation.{md,txt}` |

---

*End of analysis.*
