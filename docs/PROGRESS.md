# GrocerEase: autonomous run progress log

Branch: `fix/demo-readiness`. Task: fix the bugs that matter in `docs/ANALYSIS.md`, then make the app
run as a free public demo on Koyeb. Phase 7 (infrastructure) is skipped as instructed.

## Plan

1. **Container builds and runs:** F-3, F-1, F-2, F-10, F-8, then `docker compose up` with Postgres and Redis.
2. **Payments:** A-1, A-2, A-4, A-3, A-11.
3. **Functional bugs:** A-5, A-6, A-7, A-8, A-9, A-12, A-13/A-14, A-15/A-16.
4. **Hardening:** A-10, A-17, A-18, A-21 (SRI + CSP), production safety and proxy trust, nginx.
5. **Demo mode and Koyeb:** banner, admin off, demo login, sandbox guard, entrypoint, `$PORT`, clean-up.
6. **CI and docs:** workflow, `DEPLOY.md`, README.
7. Final report at the end of this file.

Each finding is re-checked against the code first, gets a test when behaviour changes, and is committed separately.

## Baseline

- `php artisan test`: 25 passed (111 assertions).
- `docker build`: fails at the `apk add --no-linux-headers` step (F-3).

## External documentation

| Source | Reachable? | Used for |
|---|---|---|
| https://docs.khalti.com/khalti-epayment/ | yes | API hosts, `payment_url`, integer paisa, lookup statuses, sandbox test IDs |
| https://developer.esewa.com.np/ | **no** (connection refused; sandbox hosts `rc-epay`/`rc` time out too) | nothing could be verified, see `TODO(verify)` items |
| https://www.koyeb.com/docs/ | yes | free instance limits, `PORT`, health checks, proxy headers, domains |

## Log

### fix(A-1): use the payment_url returned by Khalti

- Redirects to the `payment_url` from the initiate response (https on khalti.com only) instead of the hard-coded `test-pay.khalti.com`.
- Khalti's docs (https://docs.khalti.com/khalti-epayment/) give `dev.khalti.com` as the sandbox API and `khalti.com` as production. The old default, `a.khalti.com`, is in neither list, while the checkout host was the sandbox one. Defaults in `config/services.php` and `.env.example` are now `dev.khalti.com`.
- **You need to update `KHALTI_INITIATE_URL` / `KHALTI_VERIFY_URL` in your own `.env`**; I did not open or change it.
- A failed initiation returns to the order page and is logged. It used `back()`, which led to a checkout page with an empty cart.

- `php artisan test`: passed 28, assertions 131

### fix(A-2): send Khalti amounts as integer paisa

- `toPaisa()` moved from `PaymentController` to `PaymentService` (unchanged) and is now used for initiation as well as verification.

- `php artisan test`: passed 29, assertions 132

### fix(A-4): only start payments for payable orders and reuse pending attempts

- Initiation needs the owner (403 otherwise), `payment_status = pending`, a matching `payment_method` and an order that isn't cancelled.
- Khalti: the pending row and its link are reused until Khalti's `expires_at`. eSewa: reused for 60 seconds only, because I could not verify whether eSewa accepts a repeated `transaction_uuid` (`TODO(verify)` in `PaymentService`). Alternative: a longer window, once verified.
- The eSewa failure URL now carries the order ID, so a cancelled attempt is closed and the customer returns to the order.
- "Pay now" button on the order page for pending online orders. A missing eSewa key now gives an error message instead of a 500 page.

- `php artisan test`: passed 41, assertions 191

### fix(A-3): release stock of unpaid online orders after a timeout

- New scheduled command `orders:release-unpaid` (every 5 minutes). It cancels `placed` eSewa/Khalti orders that are still unpaid after `UNPAID_ORDER_TIMEOUT_MINUTES` (default 30) and returns the items to stock. Conditions are re-checked under a row lock, so it is idempotent.
- A payment attempt newer than the timeout delays the release, up to twice the timeout.
- **Decision, late payment:** the payment is recorded as completed, the order stays cancelled and gets `payment_status = refund_due`, a critical log line is written, and the customer is told. Alternative: reopen the order if stock allows; rejected because it could oversell or surprise the customer.
- Known limit: if a customer pays but never returns to the site, no callback arrives and the order is cancelled. A gateway lookup before cancelling would close that gap; not added here.

- `php artisan test`: passed 46, assertions 215

### fix(F-3): make the Docker image build

- Removed the invalid `--no-linux-headers` flag, `oniguruma-dev`, and the extensions already compiled into `php:8.3-fpm-alpine`.
- `.dockerignore` now also excludes local SQLite files, `public/storage`, `public/build`, `docs`, `.github` and `.claude`.
- `docker build`: **succeeds**. Checked inside the image: pdo_sqlite, pdo_pgsql, gd, intl, zip, bcmath, exif, OPcache present; no `database.sqlite`, `.env` or `public/storage`.
- Committed after A-1 to A-4 because those were ready while the image was still building.
- `docs/ANALYSIS.md` is committed as well so the working tree is clean. It lists security findings, so decide whether you want it public before you push.

- `php artisan test`: passed 46, assertions 215

### fix(A-11): show a generic checkout error and log the real one

- Only `CheckoutException` messages (empty cart, not enough stock) reach the customer. Everything else is logged and replaced by a generic message.
- Also: refreshing a successful eSewa callback now shows the paid order instead of "verification failed".

- `php artisan test`: passed 47, assertions 218

### fix(A-5): enforce status transitions for cancellation and restock items

- The transition map moved to `Order::STATUS_TRANSITIONS` and now applies to cancellation as well: delivered and cancelled are final.
- A valid cancellation returns the items to stock, once, under a row lock.
- Not changed: cancelling a *paid* order leaves `payment_status = paid`. The refund stays a manual step.

- `php artisan test`: passed 50, assertions 244

### fix(A-6): show only active products on the homepage

- The featured list and the category/brand product counts ignore inactive products.

- `php artisan test`: passed 51, assertions 248

### fix(A-7): stop creating carts on page views and prune stale guest carts

- `CartService::findCart()` is read-only and used for counting, viewing, updating and removing. Only adding an item creates a cart.
- New daily command `carts:prune-guests` deletes guest carts unchanged for 7 days. Changing an item counts as using the cart.

- `php artisan test`: passed 55, assertions 264

### fix(A-8): remove the brand and category create routes that had no view

- Removed `create` from both resource routes and controllers. The create forms are already on the index pages, so adding two more views would have been the larger change with no benefit.

- `php artisan test`: passed 56, assertions 276

### fix(A-9): point the image fallback at the existing placeholder.jpg

- All views referenced `placeholder.png`, which does not exist.

- `php artisan test`: passed 57, assertions 279

### fix(A-12): use one shipping rule for the pages and the order

- `OrderService::shippingFee()` with `config/shop.php` replaces three copies of the rule.
- **Decision:** exactly Rs. 2000 ships free. That is what customers were already charged; only the pages showed Rs. 150.

- `php artisan test`: passed 60, assertions 294

### fix(A-13,A-14): drop the phantom cart price and unavailable cart items

- Cart items have no `price` column; the writes and the always-null fallbacks are gone.
- Merging skips sold-out and inactive products. Updating such an item removes it and tells the customer, instead of storing quantity 0.
- Checkout also refuses products that were deactivated after being added.

- `php artisan test`: passed 64, assertions 304

### fix(A-15,A-16): remove dead queries and make search case-insensitive

- Removed the unused `getHomepageProducts()` and `getFeaturedCategories()`; the second one fails on PostgreSQL.
- Storefront and admin search use `whereLike`: `ILIKE` on PostgreSQL, `LIKE` on SQLite.

- `php artisan test`: passed 65, assertions 312

### fix(A-10): rate-limit login, registration, checkout and payment callbacks

- Login and registration: 5/min per IP + identifier. Added on top: 20/min per IP, otherwise changing the identifier would bypass the limit.
- Checkout and payment initiation: 10/min per user, shared. Callbacks: 30/min per IP. Excess requests get 429.

- `php artisan test`: passed 70, assertions 393

### fix(A-17): make is_admin impossible to mass-assign

- Removed from `$fillable`; the seeder sets it explicitly.

- `php artisan test`: passed 72, assertions 399

### fix(A-18): remove unused Sanctum

- `composer remove laravel/sanctum` and `HasApiTokens`. No other package version changed in `composer.lock`.

- `php artisan test`: passed 72, assertions 399

> From here on the full suite is run as five parallel `php artisan test` processes, with a check that
> every listed test ran. Results are the totals of all five.

### fix(F-1): install phpredis and keep build tools out of the image

- phpredis 6.4.0 through PECL. Compilers and `-dev` packages are removed in the same layer: the image shrank from 1.19 GB to 387 MB.
- GD now has WebP support. The admin form accepts WebP uploads, but the image could not decode them.
- `docker build`: **succeeds**. `docker compose up` with Postgres 16 and Redis 7: container healthy, homepage and `/up` return 200, sessions/cache are stored in Redis.
- Verified with one build of the finished Phase 1 Dockerfile (F-1, F-8 and F-10 together), not one build per commit.

- `php artisan test`: 78 passed (504 assertions)

### fix(F-2): add queue tables and make the queue workers optional

- Migration for `jobs`, `job_batches` and `failed_jobs`.
- `RUN_QUEUE_WORKERS` (default `true`) controls the two Supervisor workers. The scheduler always runs. Checked in Compose: both workers start and stay up.

- `php artisan test`: 78 passed (504 assertions)

### fix(F-8): allow four 2 MB product images per request

- `docker/php.ini`: `upload_max_filesize=3M`, `post_max_size=14M`. Checked inside the image. The exact 2 MB limit is still enforced by Laravel's validation.
- Verified with one build of the finished Phase 1 Dockerfile (F-1, F-8 and F-10 together), not one build per commit.

- `php artisan test`: 78 passed (504 assertions)

### fix(F-10): commit the npm lockfile, use npm ci and check /up

- `package-lock.json` committed, `npm ci` in the Dockerfile, `HEALTHCHECK` uses `/up`.
- **Recommendation, not done:** the frontend stage could be removed. Vite/Tailwind output is only used by `welcome.blade.php`, which no route shows. Removing it would drop Node from the build and save build time.
- Verified with one build of the finished Phase 1 Dockerfile (F-1, F-8 and F-10 together), not one build per commit.

- `php artisan test`: 78 passed (504 assertions)

### fix(A-21): add SRI hashes and a Content-Security-Policy

- SRI + `crossorigin` for Bootstrap 5.3.0 and Font Awesome 6.4.0. The hashes were computed from the CDN files and match the values published in Bootstrap's v5.3.0 repository and the cdnjs API. Google Fonts CSS varies per browser, so it cannot have a hash.
- All inline scripts and `on*` handlers moved to `public/js/`, so `script-src` needs neither `'unsafe-inline'` nor nonces. A test fails if an inline script is added again.
- CSP (`docker/nginx-security-headers.conf`), what is allowed and why:
  - scripts: own files and exactly Bootstrap 5.3.0 on jsDelivr;
  - styles: own, Bootstrap, Font Awesome 6.4.0, Google Fonts, plus `'unsafe-inline'`, because the views use many `style=""` attributes;
  - fonts: Google Fonts, Font Awesome; images: own, `data:` (Bootstrap icons, upload previews), any `https:` (R2/S3 images);
  - form targets: own, `*.esewa.com.np`, `*.khalti.com` (browsers also check redirects after a form post); framing only by the site itself; no plugins.

- `php artisan test`: 78 passed (504 assertions)

### feat(security): refuse debug in production, secure cookies, explicit proxy trust

- The app refuses to boot with `APP_ENV=production` and `APP_DEBUG=true`.
- `SESSION_SECURE_COOKIE` defaults to true in production. **Effect:** logging in over plain HTTP on a non-localhost address no longer works unless you set it to `false`.
- With an https `APP_URL`, all URLs including payment callbacks use it, whatever Host header arrives. Koyeb's docs do not mention `X-Forwarded-Proto`, so nothing depends on it.
- **Decision:** `TRUSTED_PROXIES` is empty by default and set to `*` only for Koyeb/demo. Trusting proxies everywhere would let clients of a directly exposed Compose stack fake their IP and avoid the rate limits.
- `docker-compose.yml` now passes the payment variables to the container. Before, eSewa and Khalti had no keys there.

- `php artisan test`: 78 passed (504 assertions)

### feat(security): harden nginx

- Only `/index.php` can execute PHP, so an uploaded `.php` file cannot run. Dotfiles, Composer/npm files, databases and logs return 404.
- `X-XSS-Protection` replaced by CSP, Permissions-Policy, COOP, HSTS and a stricter Referrer-Policy. `expose_php = Off`; `server_tokens off` was already set.
- nginx logs go to the container log.
- `docker build`: **succeeds**. Checked with planted files in the container: `/.env`, `/.git/config`, `/composer.json`, `/a.sqlite`, `/storage/x.php` and `/storage/logs/laravel.log` return 404; pages, images and `/.well-known/` work.

- `php artisan test`: 78 passed (504 assertions)

### feat(demo): add demo mode with banner, demo customer and sandbox guard

- `APP_DEMO=true`: banner with GitHub link on every page, `/admin*` answers 404 for every method (checked before routing), and the seeder creates only the demo customer from `DEMO_CUSTOMER_*`.
- "Use demo customer account" button on the login page. The account is shared by all visitors, so it comes with a dummy address and a note not to enter real details.
- Sandbox guard: demo mode refuses to boot unless the eSewa host, merchant code and key and both Khalti hosts are the sandbox ones. **Limit:** Khalti's sandbox and production keys look alike, so the key itself cannot be checked. It is only ever sent to the sandbox host.
- The eSewa page waits for a click in demo mode and links to eSewa's official test credentials. **`TODO(verify)`:** eSewa's docs were unreachable and search results show two different sets of test IDs (9711111111… and 9806800001…). I did not pick one. Set `DEMO_ESEWA_ID`, `_PASSWORD`, `_MPIN`, `_TOKEN` once you have checked the page.
- Checkout offers a gateway only if its key is configured, in demo mode or not. Without `KHALTI_SECRET_KEY` the demo has eSewa and cash on delivery.

- `php artisan test`: 93 passed (586 assertions)

### feat(demo): run on $PORT with little memory and reset the demo data on start

- nginx listens on `$PORT` (default 8000), rendered from `docker/nginx.conf.template` at start. Both Compose files map to 8000; the public ports are unchanged.
- PHP-FPM `ondemand`, at most 4 workers in demo mode (5 otherwise, the previous default), `memory_limit` 128M, OPcache tuned.
- Demo start: fixed SQLite path, database deleted, migrated and seeded; file sessions/cache, sync queue, no workers, mail to log. These are set by the entrypoint and cannot be overridden, so demo mode can never delete another database.
- The container stops with a clear message if `APP_KEY` is missing. On Koyeb, `APP_URL` falls back to the Koyeb domain and the proxy is trusted automatically.
- `docker build`: **succeeds**. With 0.1 CPU and 512 MB (Koyeb's free size) the first response takes about 33 s, down from 47 s after caching in one process, adding the storage link at build time and starting the scheduler a minute later.
- `docker-compose.dev.yml`: added the missing `REDIS_HOST`.

- `php artisan test`: 93 passed (586 assertions)

### chore: remove the unused Vercel and Nixpacks configuration

- `nixpacks.toml`, `vercel.json` and `api/`: a search of the repository found references only between these files themselves, in `.gitignore` (`.vercel`) and in the analysis document.
- The Dockerfile `LABEL maintainer` was corrected in the previous commit.

- `php artisan test`: 93 passed (586 assertions)

### style: apply Pint

- Formatting only (Laravel preset), so CI can run Pint in test mode.

- `php artisan test`: 93 passed (586 assertions)

### ci: add tests on SQLite and PostgreSQL, Pint, Docker build and audits

- Actions pinned to the SHAs that their v4/v2 tags pointed to today; `contents: read` only. The Docker job also starts the image in demo mode and checks `/up`, the banner and `/admin`.
- Checked locally: `actionlint` reports nothing, the suite and Pint pass in a clean clone with a fresh `.env.example`, and all tests pass on PostgreSQL 16. The workflow itself has **not** run on GitHub, because nothing was pushed.

- `php artisan test`: 93 passed (586 assertions)

### docs: add DEPLOY.md and bring the README in line with the code

- `DEPLOY.md`: Koyeb steps, every variable, custom domain, and Docker Compose on a VM.
- README: live demo section with a placeholder URL, CI badge (works after the first push), security table with links to tests, and the section 18 discrepancies fixed. The same wrong claims were corrected in the two older documentation files and the testing guide.
- **Candidates for deletion (your decision):** `grocerease_v2_ultimate_documentation.md`, `grocerease_v2_ultimate_documentation.txt` (same content twice) and `local_testing_guide.md` (covered by the README).

- `php artisan test`: 93 passed (586 assertions)

### fix(scheduler): wake at the start of every minute

- The loop slept 60 seconds *after* each run, so it drifted and could skip the minute a job was due.
- `docker build`: **succeeds**. In the Compose stack on PostgreSQL, the scheduler itself cancelled and restocked an expired order at exactly the next 5-minute mark.

- `php artisan test`: 93 passed (586 assertions)
