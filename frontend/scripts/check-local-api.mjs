#!/usr/bin/env node
/**
 * Verifies the local Laravel API is ready for the Next.js SPA:
 *   1. CORS allows the frontend origin *with credentials*.
 *   2. Sanctum issues the XSRF-TOKEN cookie for that origin.
 *   3. The versioned API answers, and unauthenticated calls get JSON 401
 *      (never a redirect to the Blade login page).
 *
 * Since the GIPS Funnel hardening, Laravel's EnsureProxyToken middleware
 * requires X-GIPS-Proxy-Token on /api/* (except /api/v1/health) and
 * /sanctum/csrf-cookie. This diagnostic therefore sends the shared secret,
 * read from the GIPS_PROXY_SECRET env var or from ../.env (never printed).
 * Normal local development goes through the Next.js proxy (see README); this
 * script remains useful for checking direct API/CORS wiring on a dev machine.
 *
 * Usage:
 *   node scripts/check-local-api.mjs [apiUrl] [frontendOrigin]
 *   node scripts/check-local-api.mjs http://localhost:8000 http://localhost:3000
 */
import { readFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

function readProxySecret() {
  const fromEnv = (process.env.GIPS_PROXY_SECRET ?? "").trim();
  if (fromEnv) return fromEnv;
  try {
    const envFile = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../../.env");
    const match = readFileSync(envFile, "utf8").match(/^\s*GIPS_PROXY_SECRET\s*=\s*(.*)$/m);
    return match ? match[1].trim().replace(/^["']|["']$/g, "") : "";
  } catch {
    return "";
  }
}

const proxySecret = readProxySecret();
if (!proxySecret) {
  console.error(
    "GIPS_PROXY_SECRET is required: set it in the environment or in the Laravel .env " +
      "(the Funnel hardening rejects /api/* and /sanctum/csrf-cookie without X-GIPS-Proxy-Token).",
  );
  process.exit(1);
}

const apiUrl = (process.argv[2] ?? process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000").replace(/\/+$/, "");
const origin = (process.argv[3] ?? "http://localhost:3000").replace(/\/+$/, "");
const proxyHeaders = { "X-GIPS-Proxy-Token": proxySecret };

const failures = [];

function report(ok, label, detail = "") {
  console.log(`${ok ? "PASS" : "FAIL"}  ${label}${detail ? ` — ${detail}` : ""}`);
  if (!ok) failures.push(label);
}

function warnWhenCrossHost() {
  const apiHost = new URL(apiUrl).hostname;
  const originHost = new URL(origin).hostname;
  if (apiHost !== originHost) {
    console.log(
      `NOTE  API host (${apiHost}) differs from the app host (${originHost}). ` +
        "Sanctum's SameSite=Lax session cookie will be treated as third-party and may be dropped by the browser.",
    );
  }
}

async function main() {
  console.log(`API ${apiUrl}  ←  origin ${origin}\n`);
  warnWhenCrossHost();

  const health = await fetch(`${apiUrl}/api/v1/health`, {
    headers: { Accept: "application/json", Origin: origin, ...proxyHeaders },
  });
  report(health.status === 200, "API reachable (/api/v1/health)", `HTTP ${health.status}`);

  const csrf = await fetch(`${apiUrl}/sanctum/csrf-cookie`, {
    headers: { Accept: "application/json", Origin: origin, ...proxyHeaders },
  });
  const allowOrigin = csrf.headers.get("access-control-allow-origin");
  const allowCredentials = csrf.headers.get("access-control-allow-credentials");
  const cookies = csrf.headers.getSetCookie?.() ?? [];

  report(allowOrigin === origin, "CORS allows the frontend origin", allowOrigin ?? "no Access-Control-Allow-Origin header");
  report(allowCredentials === "true", "CORS allows credentials", allowCredentials ?? "missing header");
  report(
    cookies.some((cookie) => cookie.startsWith("XSRF-TOKEN=")),
    "Sanctum issued the XSRF-TOKEN cookie",
    cookies.length ? `${cookies.length} cookie(s)` : "no Set-Cookie",
  );

  const anonymous = await fetch(`${apiUrl}/api/v1/auth/user`, {
    headers: { Accept: "application/json", Origin: origin, ...proxyHeaders },
  });
  const contentType = anonymous.headers.get("content-type") ?? "";
  report(anonymous.status === 401, "Unauthenticated API call returns 401", `HTTP ${anonymous.status}`);
  report(contentType.includes("application/json"), "401 is JSON, not a login redirect", contentType || "no content type");

  if (failures.length) {
    console.log(
      "\nFix: set CORS_ALLOWED_ORIGINS, CORS_SUPPORTS_CREDENTIALS=true and " +
        "SANCTUM_STATEFUL_DOMAINS in the Laravel .env, then run `php artisan config:clear`.",
    );
    process.exit(1);
  }

  console.log("\nLocal API is ready for the SPA.");
}

main().catch((error) => {
  console.error(`ERROR ${error instanceof Error ? error.message : String(error)}`);
  process.exit(1);
});
