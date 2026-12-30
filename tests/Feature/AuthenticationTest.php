<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Services\TenantRolesAndPermissionsService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(TenantRolesAndPermissionsService::class)->createTenantRolesAndPermissions();
    }

    public function test_the_login_page_renders(): void
    {
        $this->get(route('login'))->assertOk();
    }

    public function test_a_user_can_log_in(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.test']);

        $response = $this->post(route('login'), [
            'email' => 'alice@example.test',
            'password' => 'password',
        ]);

        $response->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_is_rejected(): void
    {
        User::factory()->create(['email' => 'alice@example.test']);

        $this->post(route('login'), [
            'email' => 'alice@example.test',
            'password' => 'mauvais-mot-de-passe',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_user_can_log_out(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('logout'))
            ->assertRedirect();

        $this->assertGuest();
    }

    public function test_registration_creates_a_user_and_sends_a_verification_email(): void
    {
        Notification::fake();

        $response = $this->post(route('register'), [
            'name' => 'Alice',
            'email' => 'alice@example.test',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('users', ['email' => 'alice@example.test']);
        Notification::assertSentTo(User::where('email', 'alice@example.test')->first(), VerifyEmail::class);
    }

    public function test_registration_rejects_a_duplicate_email(): void
    {
        User::factory()->create(['email' => 'alice@example.test']);

        $this->post(route('register'), [
            'name' => 'Alice',
            'email' => 'alice@example.test',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ])->assertSessionHasErrors('email');
    }

    public function test_registration_requires_a_confirmed_password(): void
    {
        $this->post(route('register'), [
            'name' => 'Alice',
            'email' => 'alice@example.test',
            'password' => 'motdepasse',
            'password_confirmation' => 'autre-chose',
        ])->assertSessionHasErrors('password');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_registered_event_triggers_the_verification_notification(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        Event::dispatch(new Registered($user));

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_the_password_reset_request_page_renders(): void
    {
        $this->get(route('password.request'))->assertOk();
    }

    public function test_a_logged_in_user_is_sent_away_from_the_login_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('login'))->assertRedirect(RouteServiceProvider::HOME);
    }

    public function test_an_unverified_user_is_asked_to_verify_their_email(): void
    {
        $this->actingAs(User::factory()->unverified()->create());

        $this->get(route('account'))->assertRedirect(route('verification.notice'));
        $this->get(route('verification.notice'))->assertOk();
    }

    public function test_the_signed_link_verifies_the_email(): void
    {
        $user = User::factory()->unverified()->create();
        $params = ['id' => $user->id, 'hash' => sha1($user->email)];
        $this->actingAs($user);

        $this->get(route('verification.verify', $params))->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), $params))->assertRedirect(RouteServiceProvider::HOME);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_the_verification_email_can_be_sent_again(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.resend'))->assertSessionHas('resent');

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_the_password_can_be_confirmed(): void
    {
        $this->actingAs(User::factory()->create(['password' => Hash::make('mot-de-passe')]));

        $this->get(route('password.confirm'))->assertOk();
        $this->post(route('password.confirm'), ['password' => 'faux'])->assertSessionHasErrors('password');
        $this->post(route('password.confirm'), ['password' => 'mot-de-passe'])->assertSessionHasNoErrors()->assertSessionHas('auth.password_confirmed_at');
    }

    public function test_a_forgotten_password_can_be_reset(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        $this->get(route('password.reset', ['token' => $token]))->assertOk();
        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'nouveau-mot-de-passe',
            'password_confirmation' => 'nouveau-mot-de-passe',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('nouveau-mot-de-passe', $user->fresh()->password));
    }
}
