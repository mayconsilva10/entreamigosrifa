<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rascunho do simulador da home (/admin/sortition/create?title=&numbers=&price=):
 * pré-preenche o formulário e sobrevive ao login/cadastro (url.intended).
 */
class RaffleDraftTest extends TestCase
{
    use RefreshDatabase;

    private const DRAFT_URL = '/admin/sortition/create?title=iPhone+15&numbers=500&price=10.00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_draft_prefills_create_form(): void
    {
        $owner = Customer::factory()->create();

        $html = $this->actingAs($owner, 'admin')->get(self::DRAFT_URL)->assertOk()->getContent();

        $this->assertStringContainsString('value="iPhone 15"', $html);
        $this->assertStringContainsString('value="500"', $html);
        $this->assertStringContainsString('value="10,00"', $html);
        $this->assertStringContainsString('Trouxemos a rifa que você montou no simulador', $html);
    }

    public function test_invalid_draft_values_are_ignored_and_title_is_escaped(): void
    {
        $owner = Customer::factory()->create();

        $html = $this->actingAs($owner, 'admin')
            ->get('/admin/sortition/create?title=%3Cscript%3Ealert(1)%3C/script%3E&numbers=999999999&price=abc')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('value="999999999"', $html);
    }

    public function test_create_form_without_draft_has_no_notice(): void
    {
        $owner = Customer::factory()->create();

        $this->actingAs($owner, 'admin')->get('/admin/sortition/create')
            ->assertOk()
            ->assertDontSee('Trouxemos a rifa que você montou no simulador');
    }

    public function test_guest_with_draft_lands_on_register_and_returns_to_form(): void
    {
        $this->get(self::DRAFT_URL)->assertRedirect('/admin/login');

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('data-tab="register"', false)
            ->assertSee('Sua rifa “iPhone 15” está guardada.');

        $response = $this->post('/newCustomer', ['username' => 'Maria', 'email' => 'maria@example.com', 'phone' => '(18) 99999-1234', 'password' => 'segredo123']);
        $this->assertRedirectsToDraft($response->headers->get('Location'));

        $this->assertAuthenticated('admin');
        $this->get(self::DRAFT_URL)->assertOk()->assertSee('value="iPhone 15"', false);
    }

    public function test_existing_owner_can_sign_in_and_return_to_draft(): void
    {
        Customer::factory()->create(['email' => 'dono@example.com', 'password' => bcrypt('segredo123')]);

        $this->get(self::DRAFT_URL)->assertRedirect('/admin/login');
        $this->get('/admin/login?tab=login')->assertSee('data-tab="login"', false);

        $response = $this->post('/admin/login', ['email' => 'dono@example.com', 'password' => 'segredo123']);
        $this->assertRedirectsToDraft($response->headers->get('Location'));
    }

    /** O Laravel normaliza a URL guardada (ordena a query): compara caminho e parâmetros. */
    private function assertRedirectsToDraft(?string $location): void
    {
        $this->assertSame('/admin/sortition/create', parse_url((string) $location, PHP_URL_PATH));
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertSame(['numbers' => '500', 'price' => '10.00', 'title' => 'iPhone 15'], $query);
    }
}
