#!/usr/bin/env node
/**
 * GIPS Funnel gate proxy (zero dependencies, Node 24).
 *
 * Tailscale Funnel -> http://127.0.0.1:8010 (this gate) -> http://127.0.0.1:8000 (Laravel).
 *
 * The public Funnel URL is stable and guessable, so this gate is the path
 * restriction + shared-secret control from the security review:
 *   - ONLY `/api/v1/*` (including `/api/v1`) and `/sanctum/csrf-cookie` are
 *     accepted. Everything else gets 404 (no Blade UI, no /login, no /up, ...).
 *   - Every accepted path except `/api/v1/health` must carry
 *     `X-GIPS-Proxy-Token: <GIPS_PROXY_SECRET>`, otherwise 403. The header is
 *     forwarded to Laravel, whose EnsureProxyToken middleware checks it again
 *     (defense in depth).
 *   - Requests and responses are streamed (no buffering, no body-size cap in
 *     the gate; PHP's own upload limits apply upstream). Cookies, multiple
 *     Set-Cookie headers, Origin, Referer and X-Forwarded-* are preserved;
 *     hop-by-hop headers are stripped.
 *   - The secret is read from env GIPS_PROXY_SECRET, falling back to
 *     GIPS_PROXY_SECRET= in the project's .env. It is never logged, never put
 *     on a command line, and never returned to a client.
 *
 * Usage: node scripts/gips-funnel-gate.mjs
 * Env (optional): GIPS_GATE_PORT (default 8010), GIPS_GATE_UPSTREAM_PORT (default 8000)
 */
import http from "node:http";
import { createHash, timingSafeEqual } from "node:crypto";
import { readFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const HOST = "127.0.0.1";
const PORT = Number.parseInt(process.env.GIPS_GATE_PORT ?? "8010", 10) || 8010;
const UPSTREAM_HOST = "127.0.0.1";
const UPSTREAM_PORT = Number.parseInt(process.env.GIPS_GATE_UPSTREAM_PORT ?? "8000", 10) || 8000;

const SCRIPT_DIR = path.dirname(fileURLToPath(import.meta.url));
const PROJECT_ROOT = path.resolve(SCRIPT_DIR, "..");
const ENV_FILE = path.join(PROJECT_ROOT, ".env");

const HOP_BY_HOP = new Set([
  "connection",
  "keep-alive",
  "proxy-authenticate",
  "proxy-authorization",
  "te",
  "trailer",
  "transfer-encoding",
  "upgrade",
]);

/** Read NAME=value from the .env file without loading or echoing anything else. */
function readEnvFileValue(name) {
  try {
    const text = readFileSync(ENV_FILE, "utf8");
    const pattern = new RegExp(`^\\s*${name}\\s*=\\s*(.*)$`, "m");
    const match = text.match(pattern);
    if (!match) return "";
    let value = match[1].trim();
    if (
      (value.startsWith('"') && value.endsWith('"')) ||
      (value.startsWith("'") && value.endsWith("'"))
    ) {
      value = value.slice(1, -1);
    }
    return value.trim();
  } catch {
    return "";
  }
}

const SECRET = (process.env.GIPS_PROXY_SECRET ?? "").trim() || readEnvFileValue("GIPS_PROXY_SECRET");
if (!SECRET) {
  console.error("[gips-funnel-gate] GIPS_PROXY_SECRET is not configured; refusing to start (fail closed).");
  process.exit(1);
}
const SECRET_DIGEST = createHash("sha256").update(SECRET).digest();

function tokenMatches(provided) {
  if (typeof provided !== "string" || provided.length === 0) return false;
  const digest = createHash("sha256").update(provided).digest();
  return timingSafeEqual(digest, SECRET_DIGEST);
}

/** Normalised path + allowed check. Dot segments are resolved by URL parsing. */
function classify(rawUrl) {
  let url;
  try {
    url = new URL(rawUrl ?? "/", "http://gips-gate.invalid");
  } catch {
    return { ok: false };
  }
  // Reject encoded nul/backslash tricks outright.
  if (url.pathname.includes("\0") || url.pathname.includes("\\")) return { ok: false };
  const p = url.pathname;
  const isAllowed =
    p === "/api/v1" || p.startsWith("/api/v1/") || p === "/sanctum/csrf-cookie";
  if (!isAllowed) return { ok: false };
  return {
    ok: true,
    path: p + url.search,
    health: p === "/api/v1/health",
  };
}

function sendJson(res, status, body) {
  if (res.headersSent) {
    res.destroy();
    return;
  }
  const payload = JSON.stringify(body);
  res.writeHead(status, {
    "Content-Type": "application/json; charset=utf-8",
    "Content-Length": Buffer.byteLength(payload),
    "Cache-Control": "no-store",
  });
  res.end(payload);
}

function hopByHopFor(headers) {
  const names = new Set(HOP_BY_HOP);
  const connection = headers["connection"];
  if (connection) {
    for (const token of String(connection).split(",")) {
      const name = token.trim().toLowerCase();
      if (name) names.add(name);
    }
  }
  return names;
}

/** Build request headers for the upstream, stripping hop-by-hop headers only. */
function upstreamRequestHeaders(req) {
  const drop = hopByHopFor(req.headers);
  drop.add("expect"); // Node already answered 100-continue for the client if any.
  const out = {};
  for (const [key, value] of Object.entries(req.headers)) {
    if (value === undefined) continue;
    const lower = key.toLowerCase();
    if (drop.has(lower)) continue;
    out[key] = value;
  }
  return { headers: out, drop };
}

/** Keep raw response header pairs so multiple Set-Cookie headers survive. */
function filteredRawResponseHeaders(rawHeaders, drop) {
  const out = [];
  for (let i = 0; i + 1 < rawHeaders.length; i += 2) {
    const key = rawHeaders[i];
    const value = rawHeaders[i + 1];
    if (drop.has(key.toLowerCase())) continue;
    out.push(key, value);
  }
  return out;
}

function handleRequest(req, res) {
  const info = classify(req.url);
  if (!info.ok) {
    sendJson(res, 404, { message: "Not Found" });
    return;
  }

  if (!info.health) {
    const provided = req.headers["x-gips-proxy-token"];
    if (!tokenMatches(Array.isArray(provided) ? provided[0] : provided)) {
      sendJson(res, 403, { message: "Forbidden." });
      return;
    }
  }

  const { headers } = upstreamRequestHeaders(req);
  const upstream = http.request({
    host: UPSTREAM_HOST,
    port: UPSTREAM_PORT,
    method: req.method,
    path: info.path,
    headers,
  });

  upstream.on("response", (upRes) => {
    const responseDrop = hopByHopFor(upRes.headers);
    const rawHeaders = filteredRawResponseHeaders(upRes.rawHeaders, responseDrop);
    if (!res.headersSent) {
      res.writeHead(upRes.statusCode ?? 502, rawHeaders);
    }
    upRes.on("error", () => res.destroy());
    upRes.pipe(res);
  });

  upstream.on("error", (err) => {
    // Never log request headers (they include the token/cookies).
    console.error(`[gips-funnel-gate] upstream error: ${err.code ?? err.message}`);
    if (!res.headersSent) {
      sendJson(res, 502, { message: "Bad Gateway" });
    } else {
      res.destroy();
    }
  });

  req.on("aborted", () => upstream.destroy());
  res.on("close", () => {
    if (!res.writableEnded) upstream.destroy();
  });
  req.on("error", () => upstream.destroy());

  req.pipe(upstream);
}

const server = http.createServer(handleRequest);
// Large document uploads are allowed through (PHP's 40 MB limit applies upstream).
server.requestTimeout = 0;
server.headersTimeout = 60_000;
server.keepAliveTimeout = 65_000;
server.timeout = 0;

server.on("clientError", (_err, socket) => {
  if (socket.writable) socket.end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n");
});

server.listen(PORT, HOST, () => {
  console.log(
    `[gips-funnel-gate] listening on http://${HOST}:${PORT} -> http://${UPSTREAM_HOST}:${UPSTREAM_PORT} (allowed: /api/v1/*, /sanctum/csrf-cookie; /api/v1/health exempt; token configured)`,
  );
});
