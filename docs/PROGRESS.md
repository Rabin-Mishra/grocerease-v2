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
- **Recommendation, done later** on `fix/snapdeploy-dockerfile`: the frontend stage could be removed. Vite/Tailwind output is only used by `welcome.blade.php`, which no route shows. Removing it would drop Node from the build and save build time.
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

---

# Final report

**Status:** Phases 1 to 6 are done, Phase 7 was skipped as instructed. Nothing was pushed, merged or deployed.
The demo has never run on Koyeb itself, and no payment has been completed against a real sandbox.

## What you must check or decide

1. **Update dependencies before going public.** `composer audit` reports 2 critical (`laravel/framework`, `mtdowling/jmespath.php`) and many high advisories in the locked production packages. You told me not to upgrade Laravel, so I didn't. A dry run would move Laravel 13.9.0 to 13.49.0, still 13.x, but also Guzzle 7 to 8. Suggested: `composer update` on a separate branch, then the full tests.
2. **eSewa, `TODO(verify)`.** Neither eSewa's documentation nor its sandbox was reachable from this machine.
   - Sandbox test login (`config/demo.php`): copy it from <https://developer.esewa.com.np/pages/Test-credentials> into the `DEMO_ESEWA_*` variables. Until then the payment page only links there.
   - Whether eSewa accepts a repeated `transaction_uuid` (`ESEWA_REUSE_SECONDS` in `PaymentService`, now 60).
   - The existing eSewa form URL, status URL and sandbox key were left as they were, also unverified.
   - Make one complete sandbox payment, one cancelled payment and one "Pay now" retry.
3. **Khalti.** Initiation and lookup were tested only against fakes, because no sandbox key was available. Get a key from <https://develop-admin.khalti.com> and make one payment. In your local `.env`, change `KHALTI_INITIATE_URL` and `KHALTI_VERIFY_URL` from `a.khalti.com` to `dev.khalti.com`.
4. **Koyeb.** Check that the free instance is still offered to new accounts: Koyeb says it is joining Mistral AI, and the pricing page no longer shows the free plan's name. A credit card is needed. The docs are unclear on custom domains for free accounts.
5. **Start time.** With 0.1 CPU the first response took about 33 s. Everyone who wakes the demo waits about that long, so consider mentioning it next to the link in your applications.
6. **`docs/ANALYSIS.md` is committed** so that the working tree is clean. It lists every weakness found, and mentions that old admin credentials are in the Git history. Decide whether it should be public before you push.
7. **Secure cookies** are now the default in production. A Compose deployment without HTTPS needs `SESSION_SECURE_COOKIE=false`, or logins fail.
8. **Local database:** run `php artisan migrate` once to add the queue tables.
9. **Documentation you may want to delete:** `grocerease_v2_ultimate_documentation.md`, `grocerease_v2_ultimate_documentation.txt`, `local_testing_guide.md`.
10. **The frontend build stage** has since been removed; it only served the unused `welcome` page.

## Not fixed, and known limits

- F-4 to F-7 (Terraform, Ansible): Phase 7, skipped. `ansible/playbooks/deploy.yml` still clones the wrong repository.
- F-9: the dev Compose stack still changes the owner of your checkout to `www-data`. For that reason I did **not** start `docker-compose.dev.yml`; its new port mapping and `REDIS_HOST` are untested.
- A-19 (extra cart queries), A-20 (strict ID comparison, harmless) and the unused files of A-22 were not in the task list.
- A customer who pays but never returns to the site gets no callback, so the order is cancelled after the timeout.
- Cancelling a paid order in the admin area does not flag a refund.
- The CI workflow passes `actionlint` and its steps were tried locally, but it has not run on GitHub.

## Final test results

- `php artisan test` (SQLite): **93 passed, 586 assertions**. The 25 original tests are all still there; only their formatting changed.
- Same suite on PostgreSQL 16: **93 passed, 586 assertions**.
- `docker build`: **succeeds**, 387 MB (1.19 GB before F-1).
- `docker compose up` with PostgreSQL and Redis: healthy; registration, cart, eSewa checkout, search and the unpaid-order release work.

## Demo mode run (`docker run`, 512 MB limit)

| Check | Result |
|---|---|
| Homepage and images | 200, all product images load (checked in Chrome) |
| `/up` | 200 |
| `/admin`, `/admin/dashboard`, `/admin/orders` | 404 |
| "Use demo customer account" login | works |
| eSewa sandbox redirect | the browser posts to `rc-epay.esewa.com.np`; its answer could not be checked from here |
| 6th rapid login attempt | 429, counted separately per visitor behind a proxy, and forged `X-Forwarded-For` entries are ignored |
| Content-Security-Policy | no violations in Chrome on the pages of the whole purchase |
| Restart | orders gone, catalogue and demo customer back |
| Live eSewa settings, `APP_DEBUG=true`, or no `APP_KEY` | refuses to start, without printing secrets |

## Memory

| Situation | Used of 512 MB |
|---|---|
| Idle | about 52 MB |
| Right after 200 requests, 8 at a time | about 69 MB |
| Highest value since start | 86 MB |

## Koyeb settings

Full steps are in [`DEPLOY.md`](../DEPLOY.md).

- Web service from GitHub, **Dockerfile** builder, **Free** instance, Frankfurt.
- Port **8000**, HTTP, route `/`. Health check: HTTP `/up` on 8000, grace period **180 s**, interval 60 s, timeout 10 s.

```
APP_DEMO=true
APP_ENV=production
APP_DEBUG=false
APP_NAME=GrocerEase
APP_KEY={{ secret.APP_KEY }}
APP_URL=https://{{ KOYEB_PUBLIC_DOMAIN }}
TRUSTED_PROXIES=*
DEMO_CUSTOMER_EMAIL=demo@example.com
DEMO_CUSTOMER_PASSWORD=<generated, shown publicly>
ESEWA_SECRET_KEY=<sandbox key from .env.example>
KHALTI_SECRET_KEY={{ secret.KHALTI_SECRET_KEY }}    # optional, sandbox key
DEMO_ESEWA_ID / _PASSWORD / _MPIN / _TOKEN          # optional, see item 2
```

## Left on this machine

Test containers were removed. The images `grocerease:*` and three volumes named `grocerease-test_*` (test data only) are
still there, because the rules forbid `docker volume rm`.

## Commits

`git log --oneline main..HEAD`, without the last commit, which adds this report:

```
05a6a36 fix(scheduler): wake at the start of every minute
c2afca1 docs: add DEPLOY.md and bring the README in line with the code
a53de60 ci: add tests on SQLite and PostgreSQL, Pint, Docker build and audits
1fdfcff style: apply Pint
ef13a63 chore: remove the unused Vercel and Nixpacks configuration
a6ee1fb feat(demo): run on $PORT with little memory and reset the demo data on start
f498676 feat(demo): add demo mode with banner, demo customer and sandbox guard
674f194 feat(security): harden nginx
b1d1d7f feat(security): refuse debug in production, secure cookies, explicit proxy trust
9d64c8f fix(A-21): add SRI hashes and a Content-Security-Policy
3a34aaa fix(F-10): commit the npm lockfile, use npm ci and check /up
2b59d75 fix(F-8): allow four 2 MB product images per request
27fc791 fix(F-2): add queue tables and make the queue workers optional
e5fb21a fix(F-1): install phpredis and keep build tools out of the image
c775be3 fix(A-18): remove unused Sanctum
f6b8505 fix(A-17): make is_admin impossible to mass-assign
d4bafc5 fix(A-10): rate-limit login, registration, checkout and payment callbacks
436d600 fix(A-15,A-16): remove dead queries and make search case-insensitive
5b17226 fix(A-13,A-14): drop the phantom cart price and unavailable cart items
917b167 fix(A-12): use one shipping rule for the pages and the order
d21cf29 fix(A-9): point the image fallback at the existing placeholder.jpg
d58e789 fix(A-8): remove the brand and category create routes that had no view
766793b fix(A-7): stop creating carts on page views and prune stale guest carts
b2d7c59 fix(A-6): show only active products on the homepage
8196400 fix(A-5): enforce status transitions for cancellation and restock items
26336fe fix(A-11): show a generic checkout error and log the real one
6850d55 fix(F-3): make the Docker image build
cdae7dc fix(A-3): release stock of unpaid online orders after a timeout
31e4343 fix(A-4): only start payments for payable orders and reuse pending attempts
7dd7c3a fix(A-2): send Khalti amounts as integer paisa
05e5da4 fix(A-1): use the payment_url returned by Khalti
```
