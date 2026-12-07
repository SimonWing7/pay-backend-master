<?php

namespace Tests\Feature;

use App\Mail\TwoFactorHelpRequestMail;
use App\Mail\TwoFactorResetMail;
use App\Models\Admin;
use App\Models\Merchant;
use App\Models\MerchantUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MerchantTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['two_factor.merchant_required' => true, 'two_factor.support_email' => 'help@edfundo.test']);
        Mail::fake();

        $this->merchant = Merchant::create([
            'name' => 'Arcadia', 'merchant_trading_name' => 'Arcadia', 'email' => 'owner@arcadia.test',
            'password' => 'password123', 'is_active' => true, 'must_change_password' => false,
        ]);
    }

    private function member(string $role, string $email): MerchantUser
    {
        return MerchantUser::create([
            'merchant_id' => $this->merchant->id, 'name' => ucfirst($role) . ' Person',
            'email' => $email, 'password' => 'memberpass1', 'role' => $role,
        ]);
    }

    private function signIn(string $email = 'owner@arcadia.test', string $password = 'password123')
    {
        return $this->post(route('merchant.login.post'), compact('email', 'password'));
    }

    private function otp(string $secret): string
    {
        return (new Google2FA())->getCurrentOtp($secret);
    }

    /** Give a login an authenticator already, returning the secret. */
    private function enrol(Merchant|MerchantUser $person): string
    {
        $secret = (new Google2FA())->generateSecretKey();
        $person->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => ['AAAAA-11111', 'BBBBB-22222'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $secret;
    }

    public function test_every_merchant_dashboard_route_is_behind_two_factor(): void
    {
        $unguarded = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('auth:merchants', $r->gatherMiddleware(), true))
            ->reject(fn ($r) => str_starts_with((string) $r->getName(), 'merchant.two-factor.'))
            ->reject(fn ($r) => in_array('merchant.2fa', $r->gatherMiddleware(), true))
            ->map(fn ($r) => $r->uri())->values()->all();

        $this->assertSame([], $unguarded);
    }

    public function test_a_merchant_without_an_authenticator_must_set_one_up_before_anything_else(): void
    {
        $this->signIn();

        $this->get(route('merchant.dashboard'))->assertRedirect(route('merchant.two-factor.setup'));
        $this->get(route('merchant.payments.index'))->assertRedirect(route('merchant.two-factor.setup'));
        $this->get(route('merchant.settings.api-keys'))->assertRedirect(route('merchant.two-factor.setup'));

        $this->get(route('merchant.two-factor.setup'))->assertOk()->assertSee('Contact Edfundo Pay');
        $secret = session('merchant_2fa_setup')['secret'];

        // A wrong code keeps the same QR code and does not enable anything.
        $this->post(route('merchant.two-factor.setup.post'), ['code' => '000000x'])->assertSessionHasErrors('code');
        $this->get(route('merchant.two-factor.setup'));
        $this->assertSame($secret, session('merchant_2fa_setup')['secret']);
        $this->assertFalse($this->merchant->fresh()->hasTwoFactorEnabled());

        $this->post(route('merchant.two-factor.setup.post'), ['code' => $this->otp($secret)])
            ->assertRedirect(route('merchant.two-factor.recovery-codes'));

        $codes = $this->merchant->fresh()->two_factor_recovery_codes;
        $this->assertCount(8, $codes);
        $this->get(route('merchant.two-factor.recovery-codes'))->assertOk()->assertSee($codes[0]);
        $this->get(route('merchant.two-factor.done'))->assertRedirect();
        $this->get(route('merchant.payments.index'))->assertOk();
    }

    public function test_each_new_sign_in_asks_for_a_code(): void
    {
        $secret = $this->enrol($this->merchant);

        $this->signIn();
        $this->get(route('merchant.payments.index'))->assertRedirect(route('merchant.two-factor.challenge'));
        $this->get(route('merchant.two-factor.challenge'))->assertOk()->assertSee('Contact Edfundo Pay');
        // Having a password is not enough to replace the authenticator.
        $this->get(route('merchant.two-factor.setup'))->assertRedirect(route('merchant.two-factor.challenge'));

        $this->post(route('merchant.two-factor.challenge.post'), ['code' => 'nope'])->assertSessionHasErrors('code');
        $this->post(route('merchant.two-factor.challenge.post'), ['code' => $this->otp($secret)])
            ->assertRedirect(route('merchant.payments.index'));
        $this->get(route('merchant.payments.index'))->assertOk();

        $this->post(route('merchant.logout'));
        $this->signIn();
        $this->get(route('merchant.payments.index'))->assertRedirect(route('merchant.two-factor.challenge'));
    }

    public function test_a_recovery_code_works_once(): void
    {
        $this->enrol($this->merchant);

        $this->signIn();
        $this->post(route('merchant.two-factor.challenge.post'), ['code' => 'aaaaa-11111'])->assertSessionHasNoErrors();
        $this->get(route('merchant.dashboard'))->assertOk();
        $this->assertSame(['BBBBB-22222'], $this->merchant->fresh()->two_factor_recovery_codes);

        $this->post(route('merchant.logout'));
        $this->signIn();
        $this->post(route('merchant.two-factor.challenge.post'), ['code' => 'AAAAA-11111'])->assertSessionHasErrors('code');
    }

    public function test_guessing_codes_is_limited(): void
    {
        $secret = $this->enrol($this->merchant);
        $this->signIn();

        foreach (range(1, 5) as $i) {
            $this->post(route('merchant.two-factor.challenge.post'), ['code' => 'wrong']);
        }

        // Even the right code has to wait.
        $this->post(route('merchant.two-factor.challenge.post'), ['code' => $this->otp($secret)])->assertSessionHasErrors('code');
        $this->get(route('merchant.dashboard'))->assertRedirect(route('merchant.two-factor.challenge'));
    }

    public function test_team_members_of_every_role_have_their_own_two_factor(): void
    {
        $ownerSecret = $this->enrol($this->merchant);

        foreach (['owner', 'staff', 'viewer'] as $role) {
            $member = $this->member($role, "{$role}.member@arcadia.test");

            $this->signIn($member->email, 'memberpass1');
            $this->get(route('merchant.dashboard'))->assertRedirect(route('merchant.two-factor.setup'));
            $this->get(route('merchant.two-factor.setup'))->assertOk();

            // A viewer can still complete setup even though they can't change data.
            $secret = session('merchant_2fa_setup')['secret'];
            $this->post(route('merchant.two-factor.setup.post'), ['code' => $this->otp($secret)])
                ->assertRedirect(route('merchant.two-factor.recovery-codes'));
            $this->get(route('merchant.dashboard'))->assertOk();
            $this->assertTrue($member->fresh()->hasTwoFactorEnabled());

            $this->post(route('merchant.logout'));
        }

        $this->assertSame($ownerSecret, $this->merchant->fresh()->two_factor_secret);
    }

    public function test_a_locked_out_user_can_ask_for_help(): void
    {
        $member = $this->member('staff', 'staff@arcadia.test');
        $this->enrol($member);
        $this->signIn($member->email, 'memberpass1');

        $this->post(route('merchant.two-factor.help'), ['phone' => '+971500000000', 'message' => 'New phone'])
            ->assertSessionHas('help_sent');

        Mail::assertSent(TwoFactorHelpRequestMail::class, function ($mail) {
            $html = $mail->render();

            return $mail->hasTo('help@edfundo.test')
                && $mail->hasReplyTo('staff@arcadia.test')
                && str_contains($html, '+971500000000')
                && str_contains($html, route('admin.merchants.show', $this->merchant->id));
        });

        // Asking for help does not let them in.
        $this->get(route('merchant.dashboard'))->assertRedirect(route('merchant.two-factor.challenge'));
    }

    public function test_help_goes_to_admins_when_no_support_address_is_set(): void
    {
        config(['two_factor.support_email' => null]);
        Admin::create(['name' => 'Ops', 'email' => 'ops@edfundo.test', 'password' => 'password123']);
        $this->enrol($this->merchant);
        $this->signIn();

        $this->post(route('merchant.two-factor.help'))->assertSessionHas('help_sent');

        Mail::assertSent(TwoFactorHelpRequestMail::class, fn ($mail) => $mail->hasTo('ops@edfundo.test'));
    }

    public function test_an_admin_can_reset_a_person_who_must_then_set_up_again(): void
    {
        $admin = Admin::create(['name' => 'Ops', 'email' => 'ops@edfundo.test', 'password' => 'password123']);
        $this->enrol($this->merchant);
        $member = $this->member('staff', 'staff@arcadia.test');
        $this->enrol($member);

        $this->actingAs($admin, 'admin')->get(route('admin.merchants.show', $this->merchant->id))
            ->assertOk()->assertSee('Reset 2FA')->assertSee('staff@arcadia.test');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.merchants.two-factor.reset', $this->merchant->id), ['member_id' => $member->id])
            ->assertSessionHas('success');

        $this->assertFalse($member->fresh()->hasTwoFactorEnabled());
        $this->assertTrue($this->merchant->fresh()->hasTwoFactorEnabled());
        Mail::assertSent(TwoFactorResetMail::class, fn ($mail) => $mail->hasTo('staff@arcadia.test'));

        $this->signIn($member->email, 'memberpass1');
        $this->get(route('merchant.dashboard'))->assertRedirect(route('merchant.two-factor.setup'));
    }

    public function test_a_merchant_cannot_use_the_admin_reset_or_reset_another_merchants_member(): void
    {
        $other = Merchant::create([
            'name' => 'Other', 'merchant_trading_name' => 'Other', 'email' => 'owner@other.test',
            'password' => 'password123', 'is_active' => true, 'must_change_password' => false,
        ]);
        $member = $this->member('staff', 'staff@arcadia.test');
        $this->enrol($member);

        $this->actingAs($this->merchant, 'merchants')
            ->post(route('admin.merchants.two-factor.reset', $this->merchant->id), ['member_id' => $member->id]);
        $this->assertTrue($member->fresh()->hasTwoFactorEnabled());

        $admin = Admin::create(['name' => 'Ops', 'email' => 'ops@edfundo.test', 'password' => 'password123']);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.merchants.two-factor.reset', $other->id), ['member_id' => $member->id])
            ->assertNotFound();
        $this->assertTrue($member->fresh()->hasTwoFactorEnabled());
    }

    public function test_moving_to_a_new_phone_needs_the_password(): void
    {
        $secret = $this->enrol($this->merchant);
        $this->signIn();
        $this->post(route('merchant.two-factor.challenge.post'), ['code' => $this->otp($secret)]);

        $this->get(route('merchant.settings.two-factor'))->assertOk()->assertSee('Moving to a new phone');

        $this->post(route('merchant.settings.two-factor.change'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertTrue($this->merchant->fresh()->hasTwoFactorEnabled());

        $this->post(route('merchant.settings.two-factor.change'), ['password' => 'password123'])
            ->assertRedirect(route('merchant.two-factor.setup'));
        $this->assertFalse($this->merchant->fresh()->hasTwoFactorEnabled());
    }

    public function test_the_switch_turns_it_off(): void
    {
        config(['two_factor.merchant_required' => false]);

        $this->signIn();
        $this->get(route('merchant.dashboard'))->assertOk();
    }
}
