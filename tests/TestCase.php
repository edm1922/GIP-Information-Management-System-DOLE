<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * The Funnel hardening (EnsureProxyToken) requires the shared proxy secret
     * on /api/* (except /api/v1/health) and /sanctum/csrf-cookie. Existing
     * feature/security tests exercise those routes as the Next.js proxy would,
     * so send the header by default; the proxy-token tests strip it explicitly
     * to prove the 403 path.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-GIPS-Proxy-Token', (string) env('GIPS_PROXY_SECRET', 'test-gips-proxy-secret'));
    }
}
