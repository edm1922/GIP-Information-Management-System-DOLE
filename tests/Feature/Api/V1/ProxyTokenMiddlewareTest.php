<?php

use App\Models\User;

/**
 * Funnel hardening: the API and the Sanctum CSRF-cookie route require the
 * shared proxy secret (X-GIPS-Proxy-Token) added by the Next.js proxy, except
 * /api/v1/health. TestCase sends the correct header by default; these tests
 * strip/override it explicitly to prove the 403 path and the allow path.
 */
beforeEach(function () {
    config(['sanctum.stateful' => ['localhost']]);
    $this->withHeader('Origin', 'http://localhost');
});

it('allows the health check without the proxy token', function () {
    $this->withoutHeader('X-GIPS-Proxy-Token')
        ->getJson('/api/v1/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok');
});

it('rejects protected api requests without the proxy token', function () {
    $this->withoutHeader('X-GIPS-Proxy-Token')
        ->getJson('/api/v1/auth/user')
        ->assertForbidden()
        ->assertJsonPath('message', 'Forbidden.');
});

it('rejects protected api requests with a wrong proxy token', function () {
    $this->withHeader('X-GIPS-Proxy-Token', 'not-the-real-secret')
        ->getJson('/api/v1/auth/user')
        ->assertForbidden();

    $this->withHeader('X-GIPS-Proxy-Token', '')
        ->getJson('/api/v1/dashboard')
        ->assertForbidden();
});

it('lets api requests with the proxy token reach authentication', function () {
    // TestCase already sends the right header: the request passes the gate
    // middleware and fails at auth with 401 (not 403).
    $this->getJson('/api/v1/auth/user')->assertUnauthorized();
    $this->getJson('/api/v1/dashboard')->assertUnauthorized();
});

it('rejects the login endpoint without the proxy token even with valid credentials', function () {
    $user = User::factory()->admin()->create([
        'username' => 'proxy-login',
        'password' => 'password',
        'must_change_password' => false,
    ]);

    $this->withoutHeader('X-GIPS-Proxy-Token')
        ->postJson('/api/v1/auth/login', ['username' => 'proxy-login', 'password' => 'password'])
        ->assertForbidden();

    $this->assertGuest();

    $this->withHeader('X-GIPS-Proxy-Token', (string) env('GIPS_PROXY_SECRET'))
        ->postJson('/api/v1/auth/login', ['username' => 'proxy-login', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('user.username', 'proxy-login');

    $this->assertAuthenticatedAs($user);
});

it('rejects the public registration endpoints without the proxy token', function () {
    $this->withoutHeader('X-GIPS-Proxy-Token')
        ->getJson('/api/v1/public/registration/some-token')
        ->assertForbidden();
});

it('requires the proxy token on sanctum csrf-cookie and allows it with the token', function () {
    $this->withoutHeader('X-GIPS-Proxy-Token')
        ->get('/sanctum/csrf-cookie')
        ->assertForbidden();

    $this->withHeader('X-GIPS-Proxy-Token', (string) env('GIPS_PROXY_SECRET'))
        ->get('/sanctum/csrf-cookie')
        ->assertNoContent();
});

it('does not block non-api routes (the gate proxy restricts those publicly)', function () {
    $this->withoutHeader('X-GIPS-Proxy-Token')->get('/login')->assertOk();
    $this->withoutHeader('X-GIPS-Proxy-Token')->get('/up')->assertOk();
});

it('fails closed when the proxy secret is not configured', function () {
    config(['gips.proxy_secret' => '']);

    $this->getJson('/api/v1/auth/user')->assertForbidden();
    $this->getJson('/api/v1/auth/user')->assertJsonPath('message', 'Forbidden.');

    // The health check stays exempt even without a configured secret.
    $this->withoutHeader('X-GIPS-Proxy-Token')
        ->getJson('/api/v1/health')
        ->assertOk();
});
