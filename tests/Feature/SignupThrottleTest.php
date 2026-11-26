<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignupThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_requests_are_rate_limited_per_ip(): void
    {
        $password = 'StrongPass1!';

        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/auth/signup', [
                'name' => "Throttle User {$i}",
                'email' => "throttle-user-{$i}@example.com",
                'password' => $password,
                'confirmPassword' => $password,
            ])->assertCreated();
        }

        // The 11th signup from the same IP within one minute is throttled.
        $this->postJson('/api/auth/signup', [
            'name' => 'Throttle User 11',
            'email' => 'throttle-user-11@example.com',
            'password' => $password,
            'confirmPassword' => $password,
        ])->assertStatus(429);
    }
}
