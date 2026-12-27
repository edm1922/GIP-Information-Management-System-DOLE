# GIMS Next.js frontend (Phase 3)

Next.js (App Router, TypeScript) frontend for the GIMS API. It talks to Laravel
through `/api/v1` using Sanctum session-cookie auth — no tokens are stored in
the browser.

## Status

Phase 3 has started. Implemented here:

| Area | Status |
|---|---|
| Project scaffold, env contract | Done |
| API client (CSRF, credentials, 419 retry, 422 errors) | Done |
| Auth provider + guest/force-password guards | Done |
| Login page (Blade split-panel design) | Done |
| Forced password change page | Done |
| App shell: topbar, role-aware sidebar, notification badge | Done |
| Dashboard (staff statistics, charts, expiring contracts, intern self-service panels) | Done |
| Interns: roster, detail, create, edit, archive/restore/permanent delete | Done |
| Intern documents: review list, folder browser, per-intern folder | Done |
| Intern self-service: Daily Time Record and 201 Files (upload + working-day picker) | Done |
| Reports (four CSV exports) and audit/activity log | Done |
| Settings: users, partner agencies, document types | Done |
| Profile (details + password) and notifications | Done |

Every authenticated Blade screen now has a Next.js route, so the catch-all
`src/app/not-found.tsx` only handles genuinely unknown URLs. Blade stays the
reference for visual/logic parity until Phase 6 acceptance and cutover.

## Local development

Since the GIPS Funnel hardening, Laravel's `EnsureProxyToken` middleware
requires the shared secret (`X-GIPS-Proxy-Token`) on `/api/*` (except
`/api/v1/health`) and `/sanctum/csrf-cookie`. The old direct mode
(`NEXT_PUBLIC_API_URL=http://localhost:8000`, browser → Laravel cross-origin)
therefore gets **403** and is no longer supported. Local development uses the
same server-side proxy path as production, without Tailscale Funnel:

1. **Backend** (`D:\xampp\htdocs\GIPS`): `.env` must have
   `GIPS_PROXY_SECRET=<64 hex chars>` (generated on this workstation) and the
   backend must be up on `127.0.0.1:8000` — either
   `/c/xampp/php/php.exe artisan serve --host=127.0.0.1 --port=8000` or the
   normal `start-backend.bat` (which also starts the gate + Funnel).
2. **Frontend**: copy `.env.example` to `.env.local` and set:
   ```dotenv
   API_PROXY_TARGET=http://127.0.0.1:8000
   GIPS_PROXY_SECRET=<same value as Laravel's .env GIPS_PROXY_SECRET>
   ```
   Leave `NEXT_PUBLIC_API_URL` **unset/empty**. Never prefix the secret with
   `NEXT_PUBLIC_`: `src/proxy.ts` reads it on the server and adds the header to
   the proxied requests. `API_PROXY_TARGET` is read when the server starts
   (build-time in production) and the secret at request time — restart
   `npm run dev` after changing either.
3. `npm install` (once), then `npm run dev` → http://localhost:3000.

The browser calls `/api/v1/...` and `/sanctum/csrf-cookie` on
`http://localhost:3000`; Next.js rewrites them to Laravel `127.0.0.1:8000` with
`X-GIPS-Proxy-Token` added server-side. This is exactly the production
mechanism, so Sanctum's session/CSRF cookies behave the same (same-origin).

Optional parity with the Funnel path: run
`node scripts/gips-funnel-gate.mjs` from the repo root and set
`API_PROXY_TARGET=http://127.0.0.1:8010` in `.env.local`; behaviour is
identical.

Check the direct API/CORS wiring (the script reads the secret from
`GIPS_PROXY_SECRET` or `../.env` and sends the header itself):

```bash
node scripts/check-local-api.mjs http://localhost:8000 http://localhost:3000
```

It checks CORS (origin + credentials), the `XSRF-TOKEN` cookie, and that
unauthenticated API calls return JSON `401` rather than a login redirect.
Laravel's `.env` needs `CORS_ALLOWED_ORIGINS=http://localhost:3000`,
`CORS_SUPPORTS_CREDENTIALS=true`, and a `SANCTUM_STATEFUL_DOMAINS` that
includes `localhost:3000`; run `php artisan config:clear` after changing them.

Document previews and downloads are fetched with the session cookie and shown
from a blob URL, so private files keep working with the proxy.

## Production (Vercel + Tailscale Funnel)

- Deploy on Vercel with root directory `frontend`.
- Vercel environment variables:
  - `API_PROXY_TARGET=https://agboss.tail96df65.ts.net` — no port. Build-time:
    changing it requires a redeploy.
  - `GIPS_PROXY_SECRET=<same value as Laravel's GIPS_PROXY_SECRET>` —
    server-only, read at request time by `src/proxy.ts`, sent as
    `X-GIPS-Proxy-Token`. Never `NEXT_PUBLIC_*`.
  - Leave `NEXT_PUBLIC_API_URL` unset/empty so the browser calls the Vercel
    origin.
- Flow: browser → Vercel (`/api/v1/*` and `/sanctum/csrf-cookie` only) →
  Tailscale Funnel (443) → local gate `127.0.0.1:8010` → Laravel
  `127.0.0.1:8000`. The Funnel URL returns 404 for every other path and 403
  without the header. Funnel stays server-to-server: **do not** add the
  `ts.net` host to `SANCTUM_STATEFUL_DOMAINS` or CORS.
- Backend host: `start-backend.bat` starts MySQL (if needed), Laravel 8000,
  the gate 8010 and the 443 Funnel. `start-backend.bat --stop` stops the gate
  and API and turns the 443 Funnel off; the `:8443` TIMS-BARMM Serve is never
  touched.
- Verify: `https://gims-dole12.vercel.app/api/v1/health` → 200 and
  `https://agboss.tail96df65.ts.net/api/v1/health` → 200;
  `https://agboss.tail96df65.ts.net/login` → 404.
- Full ops, rollback and security notes: `../docs/FUNNEL_EXPOSURE.md`.

Only `NEXT_PUBLIC_*` values are exposed to the browser. Never put database,
Meilisearch, tunnel, or Laravel secrets here; `GIPS_PROXY_SECRET` is
server-only.

## Styling parity

`public/css/{style,app,dashboard}.css` and the DOLE brand images are snapshots
of the Blade application's assets. They are copied (not shared) because Vercel
builds only this directory; re-sync them whenever the Blade styles change, and
delete them after cutover.
