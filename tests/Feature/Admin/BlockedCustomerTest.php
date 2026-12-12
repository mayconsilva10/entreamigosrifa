<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Dono bloqueado pela gestão: login (senha e Google) recusado com mensagem traduzida e sessão aberta encerrada no próximo request.
 */
class BlockedCustomerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_block_and_unblock_keep_data_and_toggle_state(): void
    {
        $customer = Customer::factory()->create(['email' => 'dono@example.com']);

        $customer->block('  Fraude reportada  ');
        $this->assertTrue($customer->fresh()->isBlocked());
        $this->assertSame('Fraude reportada', $customer->fresh()->blocked_reason);

        $customer->unblock();
        $this->assertFalse($customer->fresh()->isBlocked());
        $this->assertNull($customer->fresh()->blocked_reason);
        $this->assertSame('dono@example.com', $customer->fresh()->email);
    }

    public function test_blocked_owner_cannot_sign_in_with_password(): void
    {
        $customer = Customer::factory()->create(['email' => 'dono@example.com', 'password' => Hash::make('segredo123')]);
        $customer->block('Fraude');

        $this->post('/admin/login', ['email' => 'dono@example.com', 'password' => 'segredo123'])
            ->assertOk()
            ->assertSee('Esta conta está bloqueada');

        $this->assertGuest('admin');
    }

    public function test_successful_login_records_last_access(): void
    {
        $customer = Customer::factory()->create(['email' => 'dono@example.com', 'password' => Hash::make('segredo123')]);

        $this->post('/admin/login', ['email' => 'dono@example.com', 'password' => 'segredo123'])->assertRedirect('/admin');

        $this->assertAuthenticatedAs($customer, 'admin');
        $this->assertNotNull($customer->fresh()->last_login_at);
    }

    public function test_blocked_owner_cannot_sign_in_with_google(): void
    {
        config(['services.google.client_id' => 'client-123']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['email' => 'dono@example.com', 'aud' => 'client-123', 'name' => 'Dono'])]);
        Customer::factory()->create(['email' => 'dono@example.com'])->block('Fraude');

        $this->withUnencryptedCookie('g_csrf_token', 'csrf-abc')
            ->post('/admin/login-google', ['credential' => 'jwt', 'g_csrf_token' => 'csrf-abc'])
            ->assertOk()
            ->assertSee('Esta conta está bloqueada');

        $this->assertGuest('admin');
    }

    public function test_open_session_is_closed_on_next_request(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($customer, 'admin')->get('/admin')->assertOk();

        $customer->block('Fraude');

        $this->get('/admin')->assertRedirect('/admin/login?status=blocked');
        $this->assertGuest('admin');

        $this->get('/admin/login?status=blocked')->assertOk()->assertSee('Esta conta está bloqueada');
    }

    public function test_blocked_owner_session_is_rejected_on_panel_api(): void
    {
        $customer = Customer::factory()->create();
        $customer->block('Fraude');

        $this->actingAs($customer, 'admin')
            ->getJson('/api/v1/customers/getDataCustomers?phone=18999999999')
            ->assertUnauthorized();

        $this->assertGuest('admin');
    }

    public function test_message_is_translated_in_english(): void
    {
        $customer = Customer::factory()->create(['email' => 'dono@example.com', 'password' => Hash::make('segredo123')]);
        $customer->block('Fraude');

        $this->withHeader('Accept-Language', 'en')
            ->post('/admin/login', ['email' => 'dono@example.com', 'password' => 'segredo123'])
            ->assertSee('This account is blocked');
    }
}
