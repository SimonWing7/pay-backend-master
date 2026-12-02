<?php

namespace Tests\Feature;

use App\Models\Merchant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Hardening after a stranger probed the public endpoints: the forgot-password
 * page must not reveal which emails are registered, and unsigned webhook calls
 * (not Lean / the Edfundo app) must not page Slack.
 */
class ProbeHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'If that email is registered, a reset link is on its way.';

    public function test_forgot_password_gives_the_same_answer_for_registered_and_unknown_emails(): void
    {
        Notification::fake();
        Merchant::create([
            'name' => 'Known School', 'merchant_trading_name' => 'Known School', 'email' => 'known@school.test',
            'password' => 'password123', 'is_active' => true, 'must_change_password' => false,
        ]);

        $this->post(route('merchant.password.forgot.post'), ['email' => 'known@school.test'])
            ->assertSessionHas('status', self::MESSAGE)
            ->assertSessionHasNoErrors();

        $this->post(route('merchant.password.forgot.post'), ['email' => 'nobody@school.test'])
            ->assertSessionHas('status', self::MESSAGE)
            ->assertSessionHasNoErrors();
    }

    public function test_asking_twice_for_a_registered_email_does_not_reveal_it_via_the_broker_throttle(): void
    {
        Notification::fake();
        Merchant::create([
            'name' => 'Known School', 'merchant_trading_name' => 'Known School', 'email' => 'known@school.test',
            'password' => 'password123', 'is_active' => true, 'must_change_password' => false,
        ]);

        // The broker refuses a second link within its throttle window; that
        // refusal used to surface as an error, giving the address away.
        $this->post(route('merchant.password.forgot.post'), ['email' => 'known@school.test']);
        $this->post(route('merchant.password.forgot.post'), ['email' => 'known@school.test'])
            ->assertSessionHas('status', self::MESSAGE)
            ->assertSessionHasNoErrors();
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('merchant.password.forgot.post'), ['email' => "guess{$i}@school.test"])
                ->assertSessionHas('status');
        }

        $this->post(route('merchant.password.forgot.post'), ['email' => 'guess6@school.test'])
            ->assertStatus(429);
    }

    public function test_unsigned_lean_webhook_is_a_warning_not_an_alert(): void
    {
        config(['lean.webhook_secret' => 'secret']);
        Log::spy();

        $this->postJson('/webhook/lean', ['type' => 'payment.updated'])->assertStatus(401);

        Log::shouldHaveReceived('log')->withArgs(fn ($level, $msg) => $level === 'warning' && $msg === 'Lean webhook: invalid signature')->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_wrongly_signed_lean_webhook_still_alerts(): void
    {
        config(['lean.webhook_secret' => 'secret']);
        Log::spy();

        $this->postJson('/webhook/lean', ['type' => 'payment.updated'], ['lean-signature' => 'deadbeef'])->assertStatus(401);

        Log::shouldHaveReceived('log')->withArgs(fn ($level, $msg) => $level === 'error' && $msg === 'Lean webhook: invalid signature')->once();
    }

    public function test_unsigned_referral_webhook_is_a_warning_not_an_alert(): void
    {
        config(['services.edfundo_referral.secret' => 'secret']);
        Log::spy();

        $this->postJson('/api/referral/registered', [])->assertStatus(401);

        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => $msg === 'Referral webhook: missing signature header')->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_wrongly_signed_referral_webhook_still_alerts(): void
    {
        config(['services.edfundo_referral.secret' => 'secret']);
        Log::spy();

        $this->postJson('/api/referral/registered', [], ['X-Edfundo-Pay-Signature' => 'sha256=wrong'])->assertStatus(401);

        Log::shouldHaveReceived('error')->withArgs(fn ($msg) => $msg === 'Referral webhook: invalid signature')->once();
    }

    public function test_the_old_mobile_app_api_is_gone_but_the_live_apis_remain(): void
    {
        // Edfundo Pay has no mobile app: nobody can sign up or send payment-flow events.
        $this->postJson('/api/v1/app/signup', [])->assertNotFound();
        $this->postJson('/api/v1/app/login', ['device_id' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/app/payments/flow/success', ['sdk_token' => 'x', 'payload' => []])->assertNotFound();
        $this->assertSame(0, \App\Models\AppUser::count());

        // What merchants and checkout rely on is untouched.
        $this->getJson('/api/v1/payments')->assertStatus(401);       // merchant API key required
        $this->postJson('/api/v1/payment-links', [])->assertStatus(401);
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('webhooks.nymcard'));
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('banks.index'));
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('webhook.lean'));
    }
}
