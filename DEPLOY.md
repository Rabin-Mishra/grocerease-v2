# Deploying GrocerEase

- [Free public demo on Koyeb](#free-public-demo-on-koyeb): one container, SQLite, sandbox payments, no admin.
- [Docker Compose on a VM](#docker-compose-on-a-vm): the same image with PostgreSQL and Redis, for a real shop.

## Free public demo on Koyeb

Facts from Koyeb's documentation, checked in December 2026:

- The [free instance](https://www.koyeb.com/docs/reference/instances) has 512 MB RAM, 0.1 vCPU and 2 GB disk. There is one per organization, in Frankfurt or Washington, D.C.
- It [sleeps after 1 hour](https://www.koyeb.com/docs/run-and-scale/scale-to-zero) without traffic. This cannot be changed.
- Signing up [requires a credit card](https://www.koyeb.com/docs/faqs/pricing), with a temporary $29 authorization.
- Koyeb announces that it is joining Mistral AI, and the free "Starter" plan is described in the docs but not on the pricing page. **Check that the free instance is still offered to new accounts before you start.**

In a local test with the same limits the app used about 70 MB of memory and needed about 33 seconds from start to first response. A visitor who wakes the demo has to wait about that long.

### 1. Prepare the values

```bash
echo "base64:$(openssl rand -base64 32)"   # APP_KEY
openssl rand -hex 8                        # DEMO_CUSTOMER_PASSWORD
```

The demo password is shown to every visitor on the login page. Never use one of your real passwords.

### 2. Create the service

1. In the Koyeb control panel choose **Create Web Service → GitHub** and select `Rabin-Mishra/grocerease-v2` and the branch to deploy.
2. **Builder:** Dockerfile (location `Dockerfile`, no overrides, not privileged).
3. **Instance:** Free. **Region:** Frankfurt (closer to Nepal and Europe) or Washington, D.C.
4. **Exposed port:** `8000`, protocol HTTP, path `/`.
5. **Health check:** HTTP, port `8000`, path `/up`, method GET, grace period **180 s**, interval 60 s, timeout 10 s, restart limit 3. The default grace period of 5 s is too short for 0.1 vCPU.
6. Add the environment variables below and deploy.

### 3. Environment variables

Create the values marked *secret* under **Secrets** and refer to them as `{{ secret.NAME }}`.

| Variable | Value | Secret? | Purpose |
|---|---|---|---|
| `APP_DEMO` | `true` | no | Demo mode. **Deletes and re-seeds the SQLite database on every start** |
| `APP_KEY` | generated above | **yes** | Encrypts cookies and sessions |
| `APP_ENV` | `production` | no | Caches configuration, turns on secure cookies and the safety checks |
| `APP_DEBUG` | `false` | no | The app refuses to start with `true` in production |
| `APP_NAME` | `GrocerEase` | no | Display name |
| `APP_URL` | `https://{{ KOYEB_PUBLIC_DOMAIN }}` | no | Base of all links and payment callbacks. Change it when you add a custom domain |
| `TRUSTED_PROXIES` | `*` | no | Reads the visitor's IP address from Koyeb's proxy, for the rate limits |
| `DEMO_CUSTOMER_EMAIL` | for example `demo@example.com` | no | Demo login, shown on the login page |
| `DEMO_CUSTOMER_PASSWORD` | generated above | no (public by design) | Demo login, shown on the login page |
| `ESEWA_SECRET_KEY` | the sandbox key from `.env.example` | no (published by eSewa) | Signs eSewa requests. Without it eSewa is not offered |
| `KHALTI_SECRET_KEY` | `live_secret_key` from the **sandbox** dashboard, <https://develop-admin.khalti.com> | **yes** | Optional. Without it Khalti is not offered |
| `DEMO_ESEWA_ID`, `DEMO_ESEWA_PASSWORD`, `DEMO_ESEWA_MPIN`, `DEMO_ESEWA_TOKEN` | from <https://developer.esewa.com.np/pages/Test-credentials> | no (published by eSewa) | Optional. Shown on the eSewa payment page |

You don't need to set:

- `PORT`: Koyeb sets it from the exposed port.
- `ESEWA_PRODUCT_CODE`, `ESEWA_PAYMENT_URL`, `KHALTI_INITIATE_URL`, `KHALTI_VERIFY_URL`: the defaults are the sandbox values, and demo mode refuses to start with anything else.
- Database, session, cache, queue and mail settings: demo mode fixes them (SQLite, files, no queue, mail to the log).

### 4. Check it

- `/up` returns 200, and the homepage shows the yellow banner and product images.
- `/admin` returns 404.
- "Use demo customer account" logs you in, and an eSewa checkout reaches the sandbox and returns to **your** domain.
- The sixth quick login attempt shows "429 Too Many Requests". If a *different* network is blocked as well, the visitor IP is not being detected: check `TRUSTED_PROXIES`.

Then put the address into the **Live demo** section of the README.

### 5. Custom domain (optional)

Koyeb's docs don't say clearly whether the free plan includes custom domains. The [pricing FAQ](https://www.koyeb.com/docs/faqs/pricing) gives numbers only for paid plans, while the [pricing page](https://www.koyeb.com/pricing) says "ten custom domain for free". Look at the **Domains** page of your account. If you can add one:

1. Koyeb: **Domains → Create domain**, enter `grocerease.rabinmishra.com.np` and assign it to the app. Copy the CNAME target it shows (it ends in `.cname.koyeb.app`).
2. Cloudflare: **DNS → Add record**, type `CNAME`, name `grocerease`, target from step 1, proxy status **DNS only** (grey cloud). Koyeb's docs don't cover Cloudflare's proxy. With it on, the app would also see Cloudflare's addresses instead of the visitors', and the rate limits would hit unrelated visitors together.
3. Koyeb: click **Refresh**. [Validation](https://www.koyeb.com/docs/run-and-scale/domains) usually takes under five minutes, in rare cases up to four hours. The TLS certificate is issued automatically.
4. Set `APP_URL=https://grocerease.rabinmishra.com.np` and redeploy, so that payments return to this domain.

## Docker Compose on a VM

The same image, without demo mode, with PostgreSQL 16 and Redis. You need Docker with the Compose plugin.

```bash
git clone https://github.com/Rabin-Mishra/grocerease-v2.git && cd grocerease-v2
umask 077 && cat > .env <<ENV
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=https://shop.example.com
DB_PASSWORD=$(openssl rand -hex 24)
PORT=127.0.0.1:8080
TRUSTED_PROXIES=*
ENV
docker compose up -d --build
```

- **HTTPS is required.** The container speaks plain HTTP and session cookies are only sent over HTTPS, so put a TLS proxy such as Caddy in front (`reverse_proxy 127.0.0.1:8080`). `PORT` above publishes the app on localhost only, which is also what makes `TRUSTED_PROXIES=*` safe.
- To try it on `http://localhost` without TLS, set `SESSION_SECURE_COOKIE=false` and leave `TRUSTED_PROXIES` empty.
- **Payments** use the sandbox hosts until you set `ESEWA_PRODUCT_CODE`, `ESEWA_SECRET_KEY`, `ESEWA_PAYMENT_URL`, `KHALTI_SECRET_KEY`, `KHALTI_INITIATE_URL` and `KHALTI_VERIFY_URL` to your live values. Khalti's live hosts are listed in [their docs](https://docs.khalti.com/khalti-epayment/). Take eSewa's from their merchant documentation.
- `RUN_QUEUE_WORKERS=false` saves memory; nothing is queued today. The scheduler always runs and is needed to release unpaid orders.
- Migrations run on every start. The database is **not** seeded. `php artisan db:seed` adds the sample catalogue and an admin account whose password is printed once: change it before going live.
- Back up the `postgres-data` and `storage-data` volumes.
