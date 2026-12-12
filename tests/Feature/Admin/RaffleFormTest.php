<?php

namespace Tests\Feature\Admin;

use App\Http\Requests\ReserveNumbersRequest;
use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Formulário de criação/edição de rifa: preço mascarado nos dois idiomas, erros ao lado do campo,
 * quantidade bloqueada após a liberação, fotos (JSON) e tela sem jQuery.
 */
class RaffleFormTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake(['*' => Http::response([], 200)]);
        $this->owner = Customer::factory()->create();
    }

    /** @return array<string, array{0: string, 1: float}> */
    public static function maskedPrices(): array
    {
        return [
            'pt-BR com símbolo' => ['R$ 1.234,56', 1234.56],
            'pt-BR centavos' => ['10,50', 10.5],
            'en com símbolo' => ['$1,234.56', 1234.56],
            'máscara antiga' => ['R$ 1,234.56', 1234.56],
            'inteiro' => ['25', 25.0],
            'milhar sem centavos' => ['1.000', 1000.0],
        ];
    }

    #[DataProvider('maskedPrices')]
    public function test_create_raffle_with_masked_price(string $price, float $expected): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', [
                'title' => 'Moto Honda',
                'price' => $price,
                'generated_numbers' => 500,
                'date_sortition' => '2026-12-24T20:00',
            ])
            ->assertRedirect('/admin/sortition?status=created');

        $raffle = Raffle::query()->where('customer_id', $this->owner->id)->sole();
        $this->assertEqualsWithDelta($expected, (float) $raffle->number_price, 0.001);
        $this->assertSame(500, (int) $raffle->total_numbers);
        $this->assertSame(500, $raffle->availableCount());
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, (int) $raffle->status);
    }

    public function test_invalid_data_shows_errors_next_to_fields_and_keeps_old_input(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->from('/admin/sortition/create')
            ->post('/admin/sortition/create', ['title' => 'Bicicleta', 'price' => 'abc', 'generated_numbers' => 0])
            ->assertRedirect('/admin/sortition/create')
            ->assertSessionHasErrors(['price', 'generated_numbers']);

        $html = $this->actingAs($this->owner, 'admin')->get('/admin/sortition/create')->assertOk()->getContent();

        $this->assertStringContainsString('id="price-error"', $html);
        $this->assertStringContainsString('Informe um preço válido', $html);
        $this->assertStringContainsString('id="generated_numbers-error"', $html);
        $this->assertStringContainsString('value="Bicicleta"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertSame(0, Raffle::query()->count());
    }

    public function test_create_page_is_sectioned_with_summary_and_without_jquery(): void
    {
        $html = $this->actingAs($this->owner, 'admin')->get('/admin/sortition/create')->assertOk()->getContent();

        $this->assertStringContainsString('x-data="raffleForm"', $html);
        $this->assertStringContainsString('id="adm-raffle-form-data"', $html);
        $this->assertStringContainsString('Números e preço', $html);
        $this->assertStringContainsString('x-mask:dynamic="$money($input, decimal, thousands)"', $html);
        $this->assertStringNotContainsString('jquery.min.js', $html);
        $this->assertStringNotContainsString('inputmask', strtolower($html));
        $this->assertStringNotContainsString('select2', strtolower($html));

        preg_match('#<script type="application/json" id="adm-raffle-form-data">(.+?)</script>#s', $html, $match);
        $data = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($data['showFee']);
        $this->assertFalse($data['locked']);
        $this->assertSame(',', $data['decimal']);
    }

    public function test_edit_updates_raffle_and_formats_price_for_locale(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->create(['customer_id' => $this->owner->id, 'number_price' => 1234.5, 'title' => 'Antigo']);

        $html = $this->actingAs($this->owner, 'admin')->get("/admin/sortition/{$raffle->id}/edit")->assertOk()->getContent();
        $this->assertStringContainsString('value="1.234,50"', $html);

        $this->actingAs($this->owner, 'admin')
            ->post("/admin/sortition/{$raffle->id}/edit", ['title' => 'Novo título', 'price' => '2.500,00', 'generated_numbers' => 200])
            ->assertRedirect('/admin/sortition?status=updated');

        $raffle->refresh();
        $this->assertSame('Novo título', $raffle->title);
        $this->assertEqualsWithDelta(2500.0, (float) $raffle->number_price, 0.001);
        $this->assertSame(200, (int) $raffle->total_numbers);
    }

    public function test_english_price_format_is_used_in_english(): void
    {
        $raffle = Raffle::factory()->create(['customer_id' => $this->owner->id, 'number_price' => 1234.5]);

        $html = $this->actingAs($this->owner, 'admin')->get("/admin/sortition/{$raffle->id}/edit?lang=en")->assertOk()->getContent();

        $this->assertStringContainsString('value="1,234.50"', $html);
        $this->assertStringContainsString('Edit Raffle', $html);
    }

    public function test_released_raffle_keeps_quantity_and_price_and_explains_why(): void
    {
        $raffle = Raffle::factory()->create(['customer_id' => $this->owner->id, 'total_numbers' => 100, 'number_price' => 10]);

        $html = $this->actingAs($this->owner, 'admin')->get("/admin/sortition/{$raffle->id}/edit")->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'readonly aria-readonly="true"'));
        $this->assertStringContainsString('A quantidade não pode mudar', $html);
        $this->assertStringContainsString('O preço não pode mudar', $html);

        $this->actingAs($this->owner, 'admin')
            ->post("/admin/sortition/{$raffle->id}/edit", ['title' => 'X', 'price' => '50,00', 'generated_numbers' => 900])
            ->assertRedirect('/admin/sortition?status=updated');

        $raffle->refresh();
        $this->assertSame('X', $raffle->title);
        $this->assertSame(100, (int) $raffle->total_numbers);
        $this->assertEqualsWithDelta(10.0, (float) $raffle->number_price, 0.001);
        $this->assertSame(100, strlen($raffle->statusString()));
    }

    /** @return array<string, mixed> */
    private function validRaffle(array $overrides = []): array
    {
        return ['title' => 'Moto', 'price' => '10,00', 'generated_numbers' => 100, ...$overrides];
    }

    public function test_create_without_model_fields_keeps_current_defaults(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', $this->validRaffle())
            ->assertRedirect('/admin/sortition?status=created');

        $raffle = Raffle::query()->sole();
        $this->assertSame(Raffle::MODE_PICK, $raffle->selection_mode);
        $this->assertFalse($raffle->isRandomMode());
        $this->assertTrue($raffle->allowsRandomPick());
        $this->assertSame(1, $raffle->min_per_order);
        $this->assertNull($raffle->max_per_order);
        $this->assertSame(100, $raffle->maxPerOrder());
        $this->assertNull($raffle->reservation_minutes);
        $this->assertNull($raffle->reservationExpiresAt());
        $this->assertFalse($raffle->require_email);
        $this->assertTrue($raffle->show_progress);
        $this->assertFalse($raffle->show_participants);
        $this->assertFalse($raffle->show_ranking);
        $this->assertFalse($raffle->show_purchase_alerts);
        $this->assertFalse($raffle->show_raised);
    }

    public function test_create_with_all_model_settings(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', $this->validRaffle([
                'selection_mode' => 'random',
                'allow_random' => '0',
                'min_per_order' => 3,
                'max_per_order' => 50,
                'reservation_minutes' => 60,
                'require_email' => 'on',
                'show_progress' => '0',
                'show_participants' => '1',
                'show_ranking' => 'on',
                'show_purchase_alerts' => '1',
                'show_raised' => 'on',
            ]))
            ->assertRedirect('/admin/sortition?status=created');

        $raffle = Raffle::query()->sole();
        $this->assertTrue($raffle->isRandomMode());
        $this->assertTrue($raffle->allowsRandomPick());
        $this->assertFalse($raffle->allow_random);
        $this->assertSame(3, $raffle->min_per_order);
        $this->assertSame(50, $raffle->maxPerOrder());
        $this->assertSame(60, $raffle->reservation_minutes);
        $this->assertEquals(now()->addMinutes(60)->startOfMinute(), $raffle->reservationExpiresAt()->startOfMinute());
        $this->assertTrue($raffle->require_email);
        $this->assertFalse($raffle->show_progress);
        $this->assertTrue($raffle->show_participants);
        $this->assertTrue($raffle->show_ranking);
        $this->assertTrue($raffle->show_purchase_alerts);
        $this->assertTrue($raffle->show_raised);
    }

    public function test_max_per_order_below_min_fails(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->from('/admin/sortition/create')
            ->post('/admin/sortition/create', $this->validRaffle(['min_per_order' => 10, 'max_per_order' => 5]))
            ->assertRedirect('/admin/sortition/create')
            ->assertSessionHasErrors(['max_per_order' => 'O máximo por reserva precisa ser pelo menos 10.']);

        $this->assertSame(0, Raffle::query()->count());
    }

    public function test_max_per_order_above_total_fails(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', $this->validRaffle(['max_per_order' => 101]))
            ->assertSessionHasErrors('max_per_order');

        $this->assertSame(0, Raffle::query()->count());
    }

    public function test_invalid_mode_and_expiration_fail(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', $this->validRaffle(['selection_mode' => 'other', 'reservation_minutes' => 15]))
            ->assertSessionHasErrors(['selection_mode', 'reservation_minutes']);

        $this->assertSame(0, Raffle::query()->count());
    }

    public function test_mode_changes_after_sales_along_with_other_settings(): void
    {
        $buyer = Customer::factory()->create();
        $raffle = Raffle::factory()->withNumbers([1], Raffle::UNAVAILABLE, $buyer->id)->create(['customer_id' => $this->owner->id]);

        $html = $this->actingAs($this->owner, 'admin')->get("/admin/sortition/{$raffle->id}/edit")->assertOk()->getContent();
        preg_match('#<script type="application/json" id="adm-raffle-form-data">(.+?)</script>#s', $html, $match);
        $data = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('pick', $data['settings']['selection_mode']);

        $this->actingAs($this->owner, 'admin')
            ->post("/admin/sortition/{$raffle->id}/edit", $this->validRaffle([
                'selection_mode' => 'random',
                'max_per_order' => 20,
                'reservation_minutes' => 30,
                'show_ranking' => '1',
            ]))
            ->assertRedirect('/admin/sortition?status=updated');

        $raffle->refresh();
        $this->assertSame(Raffle::MODE_RANDOM, $raffle->selection_mode);
        $this->assertSame(20, $raffle->max_per_order);
        $this->assertSame(30, $raffle->reservation_minutes);
        $this->assertTrue($raffle->show_ranking);
    }

    public function test_mode_changes_before_release(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->create(['customer_id' => $this->owner->id]);

        $this->actingAs($this->owner, 'admin')
            ->post("/admin/sortition/{$raffle->id}/edit", $this->validRaffle(['selection_mode' => 'random']))
            ->assertRedirect('/admin/sortition?status=updated');

        $this->assertTrue($raffle->refresh()->isRandomMode());
    }

    public function test_mercado_pago_forces_email_and_flags_form(): void
    {
        GatewayAccount::saveMercadoPago($this->owner, ['access_token' => 'APP_USR-OWNER'], ['external_account_id' => '123']);

        $html = $this->actingAs($this->owner, 'admin')->get('/admin/sortition/create')->assertOk()->getContent();
        preg_match('#<script type="application/json" id="adm-raffle-form-data">(.+?)</script>#s', $html, $match);
        $data = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($data['mercadoPago']);
        $this->assertTrue($data['settings']['require_email']);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', $this->validRaffle(['require_email' => '0']))
            ->assertRedirect('/admin/sortition?status=created');

        $this->assertTrue(Raffle::query()->sole()->require_email);
    }

    public function test_create_page_has_model_section_and_advanced_fields(): void
    {
        $html = $this->actingAs($this->owner, 'admin')->get('/admin/sortition/create')->assertOk()->getContent();

        $this->assertStringContainsString('aria-labelledby="sec-model"', $html);
        $this->assertStringContainsString('role="radiogroup"', $html);
        $this->assertMatchesRegularExpression('#name="selection_mode" id="selection_mode_pick" value="pick"[^>]*checked#', $html);
        $this->assertStringContainsString('id="adm-advanced"', $html);
        $this->assertStringContainsString('aria-controls="adm-advanced"', $html);
        $this->assertStringContainsString('name="min_per_order" id="min_per_order" value="1"', $html);
        $this->assertStringContainsString('name="max_per_order" id="max_per_order" value=""', $html);
        $this->assertStringContainsString('<option value="" selected>Sem expiração automática</option>', $html);
        $this->assertStringContainsString('<option value="1440">24 horas</option>', $html);

        foreach (['allow_random', 'require_email', 'show_progress', 'show_participants', 'show_ranking', 'show_purchase_alerts', 'show_raised'] as $field) {
            $this->assertStringContainsString('<input type="hidden" name="'.$field.'" value="0">', $html);
            $this->assertMatchesRegularExpression('#role="switch" name="'.$field.'" id="'.$field.'" value="1"#', $html);
        }
        $this->assertMatchesRegularExpression('#id="allow_random" value="1"\s+x-model="allowRandom" checked#', $html);
        $this->assertMatchesRegularExpression('#id="show_progress" value="1"\s+checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="show_ranking" value="1"\s+checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="require_email" value="1"\s+checked#', $html);
        $this->assertStringNotContainsString('disabled aria-disabled="true"', $html);
    }

    public function test_edit_page_reopens_with_saved_model_settings(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->randomMode()->withLimits(2, 40)->withExpiration(180)
            ->create(['customer_id' => $this->owner->id, 'show_ranking' => true, 'show_progress' => false]);

        $html = $this->actingAs($this->owner, 'admin')->get("/admin/sortition/{$raffle->id}/edit")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#value="random"[^>]*checked#', $html);
        $this->assertStringContainsString('name="min_per_order" id="min_per_order" value="2"', $html);
        $this->assertStringContainsString('name="max_per_order" id="max_per_order" value="40"', $html);
        $this->assertStringContainsString('<option value="180" selected>3 horas</option>', $html);
        $this->assertMatchesRegularExpression('#id="show_ranking" value="1"\s+checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="show_progress" value="1"\s+checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="selection_mode_pick" value="pick" x-model="mode"\s+checked#', $html);
    }

    public function test_form_with_hidden_zero_fields_saves_unchecked_toggles(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/create', $this->validRaffle([
                'selection_mode' => 'pick',
                'allow_random' => '0',
                'min_per_order' => 1,
                'max_per_order' => '',
                'reservation_minutes' => '',
                'require_email' => '0',
                'show_progress' => '0',
                'show_participants' => '0',
                'show_ranking' => '0',
            ]))
            ->assertRedirect('/admin/sortition?status=created');

        $raffle = Raffle::query()->sole();
        $this->assertFalse($raffle->allow_random);
        $this->assertFalse($raffle->show_progress);
        $this->assertNull($raffle->max_per_order);
        $this->assertNull($raffle->reservation_minutes);
    }

    public function test_mode_stays_editable_and_mercado_pago_locks_email(): void
    {
        GatewayAccount::saveMercadoPago($this->owner, ['access_token' => 'APP_USR-OWNER'], ['external_account_id' => '123']);
        $buyer = Customer::factory()->create();
        $raffle = Raffle::factory()->withNumbers([1], Raffle::RESERVED, $buyer->id)->create(['customer_id' => $this->owner->id]);

        $html = $this->actingAs($this->owner, 'admin')->get("/admin/sortition/{$raffle->id}/edit")->assertOk()->getContent();

        $this->assertSame(0, preg_match_all('#name="selection_mode"[^>]*disabled#', $html));
        $this->assertMatchesRegularExpression('#id="require_email" value="1"\s+checked disabled aria-disabled="true"#', $html);
        $this->assertStringNotContainsString('O modelo não pode mudar', $html);
        $this->assertStringContainsString('Ao usar o Mercado Pago, o e-mail do colaborador é obrigatório.', $html);
    }

    public function test_advanced_error_is_rendered_next_to_field(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->from('/admin/sortition/create')
            ->post('/admin/sortition/create', $this->validRaffle(['min_per_order' => 10, 'max_per_order' => 5]));

        $html = $this->actingAs($this->owner, 'admin')->get('/admin/sortition/create')->assertOk()->getContent();

        $this->assertStringContainsString('id="max_per_order-error"', $html);
        $this->assertStringContainsString('aria-describedby="max_per_order-hint max_per_order-error"', $html);
        $this->assertStringContainsString('name="max_per_order" id="max_per_order" value="5"', $html);
    }

    public function test_model_section_is_translated_to_english(): void
    {
        $html = $this->actingAs($this->owner, 'admin')->get('/admin/sortition/create?lang=en')->assertOk()->getContent();

        $this->assertStringContainsString('Show the numbers', $html);
        $this->assertStringContainsString('Show advanced settings', $html);
        $this->assertStringContainsString('<option value="" selected>No automatic expiration</option>', $html);
    }

    public function test_max_per_order_is_capped_by_total_and_api_limit(): void
    {
        $raffle = Raffle::factory()->withLimits(1, null)->make(['total_numbers' => 10000]);
        $this->assertSame(ReserveNumbersRequest::MAX_NUMBERS, $raffle->maxPerOrder());

        $raffle = Raffle::factory()->withLimits(2, 8)->make(['total_numbers' => 5]);
        $this->assertSame(5, $raffle->maxPerOrder());
        $this->assertSame(2, $raffle->minPerOrder());
    }

    public function test_delete_photo_returns_json_with_remaining_photos(): void
    {
        Storage::fake('public');
        $raffle = Raffle::factory()->create([
            'customer_id' => $this->owner->id,
            'photos' => json_encode(['storage/images/photos/a.jpg', 'storage/images/photos/b.jpg']),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->postJson("/admin/sortition/{$raffle->id}/deleteImageSortition", ['keyPhoto' => 0])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'photos')
            ->assertJsonPath('photos.0.key', 0);

        $this->assertSame(['storage/images/photos/b.jpg'], $raffle->refresh()->photosList());
    }

    public function test_delete_photo_of_another_owner_is_not_found(): void
    {
        $raffle = Raffle::factory()->create(['photos' => json_encode(['storage/images/photos/a.jpg'])]);

        $this->actingAs($this->owner, 'admin')
            ->postJson("/admin/sortition/{$raffle->id}/deleteImageSortition", ['keyPhoto' => 0])
            ->assertNotFound();

        $this->assertCount(1, $raffle->refresh()->photosList());
    }

    public function test_photo_too_large_is_rejected_with_message(): void
    {
        Storage::fake('public');

        $this->actingAs($this->owner, 'admin')
            ->from('/admin/sortition/create')
            ->post('/admin/sortition/create', [
                'title' => 'Com foto',
                'price' => '10,00',
                'generated_numbers' => 100,
                'photos' => [UploadedFile::fake()->image('grande.jpg')->size(6000)],
            ])
            ->assertSessionHasErrors('photos.0');

        $this->assertSame(0, Raffle::query()->count());
    }
}
