<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Notifications\CustomerResetPassword;
use App\Support\PlatformArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Link de redefinição de senha do dono (enviado pela gestão): e-mail aponta para o /admin e nunca cita a gestão.
 */
class CustomerPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_reset_email_points_to_admin_without_platform_path(): void
    {
        Notification::fake();
        $customer = Customer::factory()->create(['email' => 'dono@example.com', 'name' => 'Maria Souza']);

        Password::broker('customers')->sendResetLink(['email' => 'dono@example.com']);

        Notification::assertSentTo($customer, CustomerResetPassword::class, function (CustomerResetPassword $notification) use ($customer) {
            $mail = $notification->toMail($customer);
            $this->assertStringContainsString(url('/admin/reset-password/'.$notification->token), $mail->actionUrl);
            $this->assertStringNotContainsString('/'.PlatformArea::path().'/', $mail->actionUrl);
            $this->assertSame('Crie uma nova senha', $mail->subject);

            return true;
        });
    }

    public function test_owner_sets_a_new_password_with_valid_token(): void
    {
        $customer = Customer::factory()->create(['email' => 'dono@example.com', 'password' => Hash::make('antiga123')]);
        $token = Password::broker('customers')->createToken($customer);

        $this->get('/admin/reset-password/'.$token.'?email=dono@example.com')
            ->assertOk()
            ->assertSee('Criar nova senha')
            ->assertSee('name="_token"', false);

        $this->post('/admin/reset-password', [
            'token' => $token,
            'email' => 'dono@example.com',
            'password' => 'novasenha123',
            'password_confirmation' => 'novasenha123',
        ])->assertRedirect('/admin/login?status=password_reset');

        $this->assertTrue(Hash::check('novasenha123', $customer->fresh()->password));
    }

    public function test_invalid_token_or_short_password_is_refused(): void
    {
        $customer = Customer::factory()->create(['email' => 'dono@example.com', 'password' => Hash::make('antiga123')]);
        $token = Password::broker('customers')->createToken($customer);

        $this->post('/admin/reset-password', [
            'token' => 'errado', 'email' => 'dono@example.com', 'password' => 'novasenha123', 'password_confirmation' => 'novasenha123',
        ])->assertOk()->assertSee('inválido ou expirou');

        $this->post('/admin/reset-password', [
            'token' => $token, 'email' => 'dono@example.com', 'password' => 'curta', 'password_confirmation' => 'curta',
        ])->assertOk()->assertSee('pelo menos 8 caracteres');

        $this->assertTrue(Hash::check('antiga123', $customer->fresh()->password));
    }
}
