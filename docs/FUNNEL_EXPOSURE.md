# GIPS backend exposure: Tailscale Funnel + gate proxy (hardened)

**Status:** implemented and enabled (2026-12-28). Public endpoint:
`https://agboss.tail96df65.ts.net` (Tailscale Funnel, port 443, tailnet
`tail96df65.ts.net`, node `agboss`). The old Cloudflare quick tunnel path
(`cloudflared tunnel --url …` + copy the `*.trycloudflare.com` URL into
Vercel) is retired in `start-backend.bat`.

## Architecture

```
Browser (https://gims-dole12.vercel.app)
   │  same-origin /api/v1/* and /sanctum/csrf-cookie
   ▼
Vercel — Next.js frontend
   │  next.config.ts rewrites → API_PROXY_TARGET=https://agboss.tail96df65.ts.net
   │  src/proxy.ts adds the server-only header: X-GIPS-Proxy-Token: <GIPS_PROXY_SECRET>
   ▼
Tailscale Funnel :443  (valid Let's Encrypt cert for agboss.tail96df65.ts.net)
   ▼
Local gate  node scripts/gips-funnel-gate.mjs  →  127.0.0.1:8010
   │  • only /api/v1/* and /sanctum/csrf-cookie (anything else → 404)
   │  • X-GIPS-Proxy-Token required, except GET /api/v1/health (else 403)
   │  • streams req/res (large uploads/downloads), keeps cookies + multiple Set-Cookie,
   │    Origin/Referer/X-Forwarded-*, strips hop-by-hop headers
   ▼
Laravel  php artisan serve → 127.0.0.1:8000  (+ EnsureProxyToken on /api/* & /sanctum/csrf-cookie)
```

The `:8443 → 127.0.0.1:8080` Tailscale **Serve** handler belongs to TIMS-BARMM and is
never touched by this setup (`tailscale funnel status` shows it as `(tailnet only)`).

## Components

| Piece | File | Notes |
|---|---|---|
| Local gate proxy (Node 24, zero deps) | `scripts/gips-funnel-gate.mjs` | binds `127.0.0.1:8010`; reads `GIPS_PROXY_SECRET` from env or `../.env`; never logs the secret; starts only when a secret is configured (fail closed) |
| Laravel middleware | `app/Http/Middleware/EnsureProxyToken.php` + `bootstrap/app.php` (global prepend) | 403 on `/api/*` (except `/api/v1/health`) and `/sanctum/csrf-cookie` without the matching header; secret from `config('gips.proxy_secret')` (`config/gips.php`) |
| Per-account login throttle | `app/Http/Requests/Auth/LoginRequest.php` | 5 failed attempts / 60 s per `username` (across IPs) **and** per `username+IP`; same 422 validation error as the web login |
| Next.js proxy header injection | `frontend/src/proxy.ts` (Next 16 `proxy` — formerly middleware) | adds/overwrites `X-GIPS-Proxy-Token` on the two rewritten prefixes; reads `GIPS_PROXY_SECRET` at request time; server-only |
| Ops launcher | `start-backend.bat` | MySQL check → Laravel 8000 → gate 8010 → `tailscale funnel --bg --yes --https=443 http://127.0.0.1:8010`; verifies local/public health + Vercel; `--stop` stops gate/API and runs `funnel --https=443 off` |
| Frontend proxy rewrites | `frontend/next.config.ts` | proxies only `/api/v1/*` + `/sanctum/csrf-cookie` to `API_PROXY_TARGET` (build-time) |

## Environment variables

**Laravel `.env`** (`D:\xampp\htdocs\GIPS\.env`, not committed):
- `GIPS_PROXY_SECRET=<64 hex chars>` — shared secret; generated once. Treat like `APP_KEY`.
- `APP_ENV=production`, `APP_DEBUG=false`.
- `SANCTUM_STATEFUL_DOMAINS` — keep `*.vercel.app` + localhost entries; **do not add** the `ts.net` host. The stale `trycloudflare.com` host was removed.
- `CORS_ALLOWED_ORIGINS=http://localhost:3000` — local cross-origin diagnostic only; the Vercel SPA uses the same-origin proxy, so the `ts.net`/Vercel API is not a CORS origin.
- `TRUSTED_PROXIES` — **not needed** (loopback `127.0.0.1`/`::1` is trusted by default in `bootstrap/app.php`). The gate connects from loopback, so `X-Forwarded-Proto: https` is honoured and cookies are `Secure`. Do not set `*`.

**Vercel project env** (Production; redeploy after changing):
- `API_PROXY_TARGET=https://agboss.tail96df65.ts.net` (no port; build-time).
- `GIPS_PROXY_SECRET=<same value as Laravel>` (server-only; never `NEXT_PUBLIC_*`).
- `NEXT_PUBLIC_API_URL` — unset/empty (browser calls the Vercel origin).

Each Next.js build bakes the rewrite target; after setting/changing the Vercel env vars run **Redeploy**. A `502` from Vercel with `X-Vercel-Error: DNS_HOSTNAME_NOT_FOUND` means the deployment still targets an old/dead hostname (or public DNS is not ready yet).

## Local development (no Funnel needed)

Laravel's `EnsureProxyToken` runs in every environment, so the old direct mode
(`NEXT_PUBLIC_API_URL=http://localhost:8000`) now returns **403**. Use the
Next.js proxy locally instead (same code path as production):

- `frontend/.env.local`:
  ```dotenv
  API_PROXY_TARGET=http://127.0.0.1:8000
  GIPS_PROXY_SECRET=<same value as Laravel .env>
  ```
  (leave `NEXT_PUBLIC_API_URL` unset/empty; see `frontend/README.md`)
- `npm run dev` → browser calls `localhost:3000/api/v1/...` → Next adds the header and rewrites to Laravel 8000.
- Plain HTTP clients (curl/Postman) calling Laravel directly must send `X-GIPS-Proxy-Token: <secret>` except on `/api/v1/health`.
- `frontend/scripts/check-local-api.mjs` reads the secret and sends the header automatically.

## Operations

```bat
rem start everything (idempotent; also installs the per-user Startup shortcut on first run)
D:\xampp\htdocs\GIPS\start-backend.bat --now

rem stop: kill gate (node on 8010), kill API (php on 8000), tailscale funnel --https=443 off
D:\xampp\htdocs\GIPS\start-backend.bat --stop

rem Funnel state
"C:\Program Files\Tailscale\tailscale.exe" funnel status
rem rollback of the 443 Funnel only (8443 untouched):
"C:\Program Files\Tailscale\tailscale.exe" funnel --https=443 off
```

- Logs: `storage\logs\gate.log`, `gate.err.log`, `artisan-serve.log`, `funnel.log`, `cloudflared*.log` (old, unused).
- The old **Cloudflared Windows service** (auto-start, token tunnel) is not started or managed by `start-backend.bat`; stop/disable it from an elevated shell when convenient (`sc stop Cloudflared` / `sc config Cloudflared start= disabled`). It is not needed for the Funnel path.
- The per-user Startup shortcut `GIMS backend + tunnel.lnk` still runs `start-backend.bat` (Funnel mode); its filename is unchanged.
- Funnel `--bg` state lives in `tailscaled` and resumes after reboot; the Startup shortcut brings Laravel + gate back on logon.

## Verification checklist (no secrets printed)

| Check | Expected |
|---|---|
| `curl https://agboss.tail96df65.ts.net/api/v1/health` (public, no header) | `200 {"status":"ok"}` |
| `curl https://agboss.tail96df65.ts.net/`, `/login`, `/dashboard`, `/up` | `404` |
| `curl https://agboss.tail96df65.ts.net/api/v1/auth/user` (no header) | `403 {"message":"Forbidden."}` |
| `curl https://agboss.tail96df65.ts.net/sanctum/csrf-cookie` (no header) | `403` |
| Same with `X-GIPS-Proxy-Token` + `Origin: https://gims-dole12.vercel.app` | auth/user `401` (JSON); csrf-cookie `204` + `XSRF-TOKEN` + `gims_session` (`Secure`, `HttpOnly`) |
| `curl https://gims-dole12.vercel.app/api/v1/health` (after Vercel redeploy) | `200` |
| `tailscale funnel status` | 443 line `(Funnel on)` → `http://127.0.0.1:8010`; 8443 line `(tailnet only)` → `http://127.0.0.1:8080` |
| `curl https://agboss.tail96df65.ts.net:8443/` | unchanged TIMS-BARMM response (currently `502` while its Apache is down) |
| `tailscale serve status --json` | `AllowFunnel` has only `agboss.tail96df65.ts.net:443` |

Local-only checks used during implementation: all 9 gate/headers cases, CSRF-cookie
→ login → /auth/user → /dashboard → logout through `next start` → Funnel → gate →
Laravel, 45 MB streamed POST through the gate (all bytes forwarded, 2 `Set-Cookie`
preserved), and `X-Forwarded-For` spoof attempts.

## Client IP & rate limits (known behaviour)

- Incoming `X-Forwarded-For` from a direct client is **not** honoured through
  Funnel: in local tests a spoofed `X-Forwarded-For: 198.51.100.9` logged
  `request()->ip() = 100.65.232.6` (the actual peer Tailscale saw). Laravel
  trusts only loopback, and the gate connects from loopback.
- Through **Vercel → Funnel**, the peer Tailscale sees is the Vercel serverless
  egress address, not the end-user's browser (the browser never talks to the
  Funnel directly). So IP-keyed limits (`throttle:120,1`,
  `public-registration*`, `public-registration-meta`) may share a bucket across
  Vercel users. The **per-account login throttle** (`login-account|<username>`,
  5 failures / 60 s, across IPs) is the brute-force backstop for login.
  Re-check `audit_logs.ip_address` / the live behaviour after the Vercel
  redeploy; if shared-bucket 429s are observed on registration/API, the fix is a
  separate change (e.g. Vercel client-IP header handling) — not part of this
  switch.

## Security controls in place (summary)

1. Funnel reaches only the gate; gate returns 404 for every path except `/api/v1/*` and `/sanctum/csrf-cookie` (Blade `/login`, `/dashboard`, `/up`, registration pages, etc. are not publicly reachable).
2. Shared secret `X-GIPS-Proxy-Token` enforced at the gate **and** again in Laravel (`EnsureProxyToken`, constant-time comparison, fail closed when the secret is unset); Next overwrites any client-supplied token; `/api/v1/health` is the only exempt path.
3. `APP_ENV=production`, `APP_DEBUG=false`; no Telescope/Debugbar installed.
4. Per-account API login throttle (5/60 s across IPs, plus the existing username+IP key).
5. Sanctum stays first-party to the Vercel origin: `*.vercel.app` + localhost only; `ts.net` not added; CORS not opened to `ts.net`; stale trycloudflare host removed from `SANCTUM_STATEFUL_DOMAINS` and `CORS_ALLOWED_ORIGINS`.
6. Session/CSRF cookies through the Funnel are `Secure`, `HttpOnly` (`gims_session`), `SameSite=Lax`.
7. Uploads/downloads stream through the gate (no gate body cap; PHP upload limits apply; Vercel's own proxy limits are unchanged); cookies (including multiple `Set-Cookie`) and `Origin`/`Referer`/`X-Forwarded-*` are preserved.
8. Secret handling: only in Laravel `.env` (gitignored), the Vercel env, and locally in gitignored `frontend/.env.local`; never printed, never logged, never `NEXT_PUBLIC_*`, not on a command line. To rotate: generate new 64-hex value → update Laravel `.env` (artisan serve reloads) and Vercel env → restart gate/start-backend → redeploy Vercel. No dual-secret window.

## Rollback

1. `tailscale funnel --https=443 off` (or `start-backend.bat --stop`) — removes only the 443 Funnel handler; 8443 Serve untouched.
2. Revert Vercel `API_PROXY_TARGET` (and keep/remove `GIPS_PROXY_SECRET`) and redeploy, or revert the frontend commit.
3. To return to the old quick tunnel: restore the previous `start-backend.bat` from the owner's copy (the file is gitignored) and start `cloudflared tunnel --url http://127.0.0.1:8000` again; Laravel still accepts the old direct flow only if `EnsureProxyToken` is reverted or the header is supplied.
4. The old `Cloudflared` Windows service can be re-enabled if that tunnel was ever intended to be live.

*Implemented 2026-12-28; commit + tests recorded in the repo history. The secret itself is not in any document.*
