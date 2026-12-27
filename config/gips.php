<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Funnel proxy shared secret
    |--------------------------------------------------------------------------
    |
    | GIPS is exposed to the internet only through Tailscale Funnel -> local
    | gate proxy -> Laravel. The Next.js proxy on Vercel adds the shared secret
    | as the `X-GIPS-Proxy-Token` header; the gate proxy and the
    | EnsureProxyToken middleware require it for /api/* (except
    | /api/v1/health) and /sanctum/csrf-cookie.
    |
    | Server-only: never expose this value through a NEXT_PUBLIC_* variable or
    | print it in logs. Empty means "fail closed" (every protected request 403).
    |
    */

    'proxy_secret' => env('GIPS_PROXY_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Business timezone (date-only "today" logic)
    |--------------------------------------------------------------------------
    |
    | config/app.php stays on UTC so timestamps, audit logs and stored datetimes
    | are unchanged. Date-only business logic (dashboard date pill, "today" on
    | the calendars, contract-expiry day counts/windows) uses this timezone via
    | App\Support\BusinessTime so that the Philippine calendar day flips at
    | 00:00 Asia/Manila (UTC+8), not at 08:00 Manila (00:00 UTC).
    |
    */

    'business_timezone' => 'Asia/Manila',

];
