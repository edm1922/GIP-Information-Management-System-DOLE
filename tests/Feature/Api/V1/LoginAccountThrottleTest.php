<?php

use App\Models\User;

/**
 * Per-account API login throttle (mirrors the web login's 5 attempts).
 *
 * LoginRequest already counted failed attempts per username+IP; the Funnel
 * hardening adds a per-account key so rotating IP addresses cannot brute-force
 * one account. Both keys use 5 attempts per 60 seconds and return the same
 * 422 validation error (username) as the web login.
 */
beforeEach(function () {
    config(['sanctum.stateful' => ['localhost']]);
    $this->withHeader('Origin', 'http://localhost');
});

it('locks an account after five failed attempts across different ip addresses', function () {
    User::factory()->admin()->create([
        'username' => 'acct-lock',
        'password' => 'password',
        'must_change_password' => false,
    ]);

    foreach (range(1, 5) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$attempt])
            ->postJson('/api/v1/auth/login', [
                'username' => 'acct-lock',
                'password' => 'wrong-password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');
    }

    // A fresh IP with the correct password is still rejected: the account key,
    // not the username+IP key, is what is locking it.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->postJson('/api/v1/auth/login', [
            'username' => 'acct-lock',
            'password' => 'password',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('username');

    $this->assertGuest();
});

it('does not lock a different account from the same ip address', function () {
    User::factory()->admin()->create([
        'username' => 'acct-a',
        'password' => 'password',
        'must_change_password' => false,
    ]);
    $other = User::factory()->admin()->create([
        'username' => 'acct-b',
        'password' => 'password',
        'must_change_password' => false,
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/auth/login', [
            'username' => 'acct-a',
            'password' => 'wrong-password',
        ])->assertStatus(422);
    }

    // Same IP, different account: unaffected by acct-a's lock.
    $this->postJson('/api/v1/auth/login', [
        'username' => 'acct-b',
        'password' => 'password',
    ])->assertOk()
        ->assertJsonPath('user.username', 'acct-b');

    $this->assertAuthenticatedAs($other);
});

it('releases the per-account lock after the throttle window', function () {
    User::factory()->admin()->create([
        'username' => 'acct-window',
        'password' => 'password',
        'must_change_password' => false,
    ]);

    foreach (range(1, 5) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$attempt])
            ->postJson('/api/v1/auth/login', [
                'username' => 'acct-window',
                'password' => 'wrong-password',
            ])->assertStatus(422);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->postJson('/api/v1/auth/login', [
            'username' => 'acct-window',
            'password' => 'password',
        ])->assertStatus(422);

    $this->travel(61)->seconds();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->postJson('/api/v1/auth/login', [
            'username' => 'acct-window',
            'password' => 'password',
        ])->assertOk()
        ->assertJsonPath('user.username', 'acct-window');
});

it('resets the per-account counter after a successful login', function () {
    User::factory()->admin()->create([
        'username' => 'acct-reset',
        'password' => 'password',
        'must_change_password' => false,
    ]);

    foreach (range(1, 4) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$attempt])
            ->postJson('/api/v1/auth/login', [
                'username' => 'acct-reset',
                'password' => 'wrong-password',
            ])->assertStatus(422);
    }

    // Success on the 5th request clears both keys...
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->postJson('/api/v1/auth/login', [
            'username' => 'acct-reset',
            'password' => 'password',
        ])->assertOk();

    $this->postJson('/api/v1/auth/logout')->assertOk();

    // ...so four more failures are not treated as the 5th+ attempt of the
    // previous run (they are counted afresh).
    foreach (range(1, 4) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
            ->postJson('/api/v1/auth/login', [
                'username' => 'acct-reset',
                'password' => 'wrong-password',
            ])->assertStatus(422);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
        ->postJson('/api/v1/auth/login', [
            'username' => 'acct-reset',
            'password' => 'password',
        ])->assertOk();
});
