import { NextResponse, type NextRequest } from "next/server";

/**
 * GIPS Tailscale Funnel hardening (Next.js 16 proxy — previously middleware).
 *
 * Adds the shared secret as `X-GIPS-Proxy-Token` to the requests that
 * `next.config.ts` rewrites to the API (`/api/v1/*` and `/sanctum/csrf-cookie`).
 * The public Tailscale Funnel URL fronts the local gate proxy, which accepts
 * only these two prefixes and requires this header; Laravel's
 * `EnsureProxyToken` middleware checks it again.
 *
 * The secret is server-only: it is read at request time from a non-public
 * environment variable (`GIPS_PROXY_SECRET`, set in the Vercel project), is
 * never sent to the browser, and is never prefixed with `NEXT_PUBLIC_`. An
 * incoming client-supplied value is overwritten. Local development without a
 * configured secret is left untouched (the browser talks to Laravel directly
 * via `NEXT_PUBLIC_API_URL` in that mode).
 */
export function proxy(request: NextRequest): NextResponse {
  const secret = (process.env.GIPS_PROXY_SECRET ?? "").trim();
  if (!secret) {
    return NextResponse.next();
  }

  const headers = new Headers(request.headers);
  headers.set("X-GIPS-Proxy-Token", secret);

  return NextResponse.next({ request: { headers } });
}

export const config = {
  // Only the paths proxied to the API; the secret is never attached to page
  // or asset requests.
  matcher: ["/api/v1/:path*", "/sanctum/csrf-cookie"],
};
