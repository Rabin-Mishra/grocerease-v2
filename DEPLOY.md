# Deploying GrocerEase

- [Free public demo on SnapDeploy](#free-public-demo-on-snapdeploy): one container, SQLite, sandbox payments, no admin. This is how the [live demo](https://grocerease-92e7a.containers.snapdeploy.app) runs.
- [Docker Compose on a VM](#docker-compose-on-a-vm): the same image with PostgreSQL and Redis, for a real shop.
- [Other free hosts](#other-free-hosts): notes on what else was considered.

## Free public demo on SnapDeploy

The free tier, as seen in the SnapDeploy dashboard in December 2026 (check it again before you start, free plans change):

- 512 MB RAM, 0.25 vCPU, ARM64. No credit card needed.
- 100 running hours per month. The container **sleeps after 15 minutes** without traffic, and a visitor who wakes it waits up to about a minute.
- **5 deployments per 12 hours, and failed deployments count.** Test the image locally first (see step 1).
- No custom domain on the free plan; the app gets `https://<name>.containers.snapdeploy.app`.
- The **Dockerfile must be at most 3,000 bytes with at most 2 build stages**. This repository's Dockerfile is kept within that limit; if you change it, check with `wc -c Dockerfile` and `grep -ci "^FROM" Dockerfile`.

Do not add an uptime monitor to keep the demo awake: it would use up the monthly hours.

### 1. Prepare and test locally

```bash
echo "base64:$(openssl rand -base64 32)"   # APP_KEY
openssl rand -hex 8                        # DEMO_CUSTOMER_PASSWORD
```

The demo password is shown to every visitor on the login page. Never use one of your real passwords. Keep `APP_KEY` in a password manager, not in notes or chat.

SnapDeploy builds for ARM64, so test that architecture before using a deployment (needs Docker Buildx and QEMU/binfmt on an x86 machine):

```bash
docker buildx build --platform linux/arm64 -t grocerease:arm64 --load .
docker run --rm --platform linux/arm64 -p 8000:8000 --env-file demo.env grocerease:arm64
```

`demo.env` holds the same variables as step 3 (with `APP_URL=http://localhost:8000` and `SESSION_SECURE_COOKIE=false` for a local test). Don't commit it.

### 2. Create the container

1. **New container → GitHub**, select `Rabin-Mishra/grocerease-v2`, branch `main`.
2. **Build:** Dockerfile. SnapDeploy may also detect Node because of `package.json`; the Dockerfile is what gets built.
3. **Port:** `8000`. The base image also exposes 9000, so set 8000 explicitly. nginx inside the container listens on `$PORT`, which SnapDeploy sets from this value.
4. **Start command:** SnapDeploy asks for one and rejects a bare script path ("is a script file"). Use:

   ```
   sh /var/www/html/docker/entrypoint.sh /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
   ```

   This is the image's own `ENTRYPOINT` + `CMD`, so behaviour is the same as `docker run`.
5. **Add-ons:** SnapDeploy scans the code and offers Redis, PostgreSQL and Memcached. Mark each as **external / not needed**: demo mode uses SQLite and files.
6. **Auto Deploy on Push:** leave **off**, so README or docs commits don't spend one of the 5 deployments. Deploy by hand when the code changes.
7. Add the environment variables below and deploy. The image's `HEALTHCHECK` calls `/up`; the deployment finishes when SnapDeploy reports healthy targets.

### 3. Environment variables

| Variable | Value | Sensitive? | Purpose |
|---|---|---|---|
| `APP_DEMO` | `true` | no | Demo mode. **Deletes and re-seeds the SQLite database on every start** |
| `APP_KEY` | generated above | **yes** | Encrypts cookies and sessions |
| `APP_ENV` | `production` | no | Caches configuration, turns on secure cookies and the safety checks |
| `APP_DEBUG` | `false` | no | The app refuses to start with `true` in production |
| `APP_NAME` | `GrocerEase` | no | Display name |
| `APP_URL` | `https://<name>.containers.snapdeploy.app` | no | Base of all links and payment callbacks |
| `TRUSTED_PROXIES` | `*` | no | Reads the visitor's IP address from the platform's load balancer, for the rate limits |
| `DEMO_CUSTOMER_EMAIL` | for example `demo@example.com` | no | Demo login, shown on the login page |
| `DEMO_CUSTOMER_PASSWORD` | generated above | no (public by design) | Demo login, shown on the login page |
| `ESEWA_SECRET_KEY` | the sandbox key from `.env.example` | no (published by eSewa) | **Required in demo mode.** The app refuses to start without the eSewa sandbox key |
| `KHALTI_SECRET_KEY` | `null`, or the `live_secret_key` from the Khalti **sandbox** dashboard, <https://develop-admin.khalti.com> | **yes** if set | Optional. Khalti is only offered when this is set |
| `DEMO_ESEWA_ID`, `DEMO_ESEWA_PASSWORD`, `DEMO_ESEWA_MPIN`, `DEMO_ESEWA_TOKEN` | `null`, or the values from <https://developer.esewa.com.np/pages/Test-credentials> | no (published by eSewa) | Optional. Shown on the eSewa payment page |

**SnapDeploy's "required variables" list.** SnapDeploy reads `.env.example` and insists on a value for variables the demo doesn't use (`AWS_*`, `R2_*`, `SEED_ADMIN_PASSWORD`, `SEED_TEST_PASSWORD`, `KHALTI_SECRET_KEY`, `DEMO_ESEWA_*`). Set them to the string `null`: Laravel's `env()` turns `null` into a real null, so they behave as if unset (no S3/R2, no seeded admin or test users, Khalti hidden).

You don't need to set:

- `PORT`: SnapDeploy sets it from the port in step 2.
- `ESEWA_PRODUCT_CODE`, `ESEWA_PAYMENT_URL`, `KHALTI_INITIATE_URL`, `KHALTI_VERIFY_URL`: the defaults are the sandbox values, and demo mode refuses to start with anything else.
- Database, session, cache, queue and mail settings: demo mode fixes them (SQLite, files, no queue, mail to the log).

### 4. Check it

- The logs end with `✅ Initialization Complete!`, `/up` returns 200, and the homepage shows the yellow banner and product images.
- `/admin` returns 404.
- "Use demo customer account" logs you in, and an eSewa checkout reaches the sandbox and returns to **your** SnapDeploy address.
- The sixth quick login attempt shows "429 Too Many Requests". If a *different* network is blocked as well, the visitor IP is not being detected: check `TRUSTED_PROXIES`.

Then put the address into the **Live demo** section of the README.

### 5. Troubleshooting

Problems met while setting up the live demo:

| Symptom | Cause | Fix |
|---|---|---|
| `VALIDATION_FAILED` before the build starts | Dockerfile over 3,000 bytes or more than 2 stages | Keep the Dockerfile within the limits above. The unused Vite stage was removed for this reason |
| Popup listing "required" environment variables | SnapDeploy scans `.env.example` | Set unused ones to `null` (see step 3) |
| "Start Command Required", deployment fails after ~20 s | No start command | Use the command in step 2 |
| "is a script file" | Start command was only the entrypoint path | Prefix it with `sh` and pass the supervisord command, as in step 2 |
| Container exits at boot: missing eSewa key | `ESEWA_SECRET_KEY` empty in demo mode | Set the sandbox key from `.env.example` |
| Old "FAILED" badge after a good deployment | Status of an earlier attempt | Refresh the page; check the latest deployment's details |

## Other free hosts

Considered in December 2026; check current terms yourself:

- **Koyeb:** free instance (512 MB, 0.1 vCPU), but sign-up requires a credit card. Not tested, but the image should run there with the same variables (`APP_URL=https://{{ KOYEB_PUBLIC_DOMAIN }}`, health check `/up` with a long grace period).
- **Render:** a free web service works, but free instance hours are shared across all services in an account.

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
