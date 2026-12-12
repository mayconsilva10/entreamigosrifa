<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Configurações da plataforma: só Owner edita, validação (negativos, teto > 100, Pix < 30), auditoria antes/depois,
 * simulador (JS) e releaseFee() concordam nos mesmos casos, cache invalidado ao salvar e aviso global no /admin e no site.
 */
class PlatformSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'rifa.price_per_number' => 0.10,
            'rifa.release_fee_minimum' => 5.00,
            'rifa.release_fee_cap_percent' => 5,
            'rifa.support_url' => 'https://suporte.exemplo.com/padrao',
            'rifa.pix_reservation_minutes' => 30,
        ]);
    }

    private function asRole(string $role = 'owner'): static
    {
        $factory = PlatformAdmin::factory();
        $admin = match ($role) {
            'finance' => $factory->finance()->create(),
            'support' => $factory->support()->create(),
            default => $factory->create(),
        };

        return $this->actingAs($admin, 'platform');
    }

    /** @return array<string, string> */
    private function fees(float|string $price = '0.20', float|string $minimum = '10', float|string $cap = '2'): array
    {
        return ['price_per_number' => (string) $price, 'release_fee_minimum' => (string) $minimum, 'release_fee_cap_percent' => (string) $cap];
    }

    public function test_only_owner_opens_and_saves_settings(): void
    {
        $this->get(route('platform.settings.index'))->assertNotFound();

        foreach (['finance', 'support'] as $role) {
            $this->asRole($role)->get(route('platform.settings.index'))->assertForbidden();
            $this->post(route('platform.settings.fees'), $this->fees())->assertForbidden();
            $this->post(route('platform.settings.general'), ['pix_reservation_minutes' => 60])->assertForbidden();
            $this->post(route('platform.settings.notice'), ['notice_enabled' => 1, 'notice_type' => 'info', 'notice_text' => 'Oi'])->assertForbidden();
        }

        $this->assertDatabaseCount('platform_settings', 0);
        $this->assertSame(0, PlatformAuditLog::query()->count());

        $this->asRole()->get(route('platform.settings.index'))
            ->assertOk()
            ->assertSee('Tarifa de liberação')
            ->assertSee('x-data="platformFees"', false)
            ->assertSee('id="adm-platform-fees-data"', false)
            ->assertSee('rifas aguardando pagamento também passam a usar o novo valor');
    }

    public function test_settings_page_is_not_indexed_and_shows_current_values(): void
    {
        $response = $this->asRole()->get(route('platform.settings.index'))->assertOk();

        $response->assertHeader('X-Robots-Tag');
        $response->assertSee('value="0.1"', false)
            ->assertSee('value="5"', false)
            ->assertSee('value="30"', false)
            ->assertSee('https://suporte.exemplo.com/padrao');
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function invalidFees(): array
    {
        return [
            'tarifa negativa' => [['price_per_number' => '-0.01', 'release_fee_minimum' => '5', 'release_fee_cap_percent' => '5'], 'price_per_number'],
            'mínimo negativo' => [['price_per_number' => '0.10', 'release_fee_minimum' => '-1', 'release_fee_cap_percent' => '5'], 'release_fee_minimum'],
            'teto negativo' => [['price_per_number' => '0.10', 'release_fee_minimum' => '5', 'release_fee_cap_percent' => '-1'], 'release_fee_cap_percent'],
            'teto acima de 100' => [['price_per_number' => '0.10', 'release_fee_minimum' => '5', 'release_fee_cap_percent' => '100.01'], 'release_fee_cap_percent'],
            'tarifa vazia' => [['price_per_number' => '', 'release_fee_minimum' => '5', 'release_fee_cap_percent' => '5'], 'price_per_number'],
            'tarifa não numérica' => [['price_per_number' => 'abc', 'release_fee_minimum' => '5', 'release_fee_cap_percent' => '5'], 'price_per_number'],
        ];
    }

    /** @param  array<string, string>  $input */
    #[DataProvider('invalidFees')]
    public function test_fee_validation_rejects_invalid_values(array $input, string $field): void
    {
        $this->asRole()->post(route('platform.settings.fees'), $input)
            ->assertRedirect(route('platform.settings.index'))
            ->assertSessionHasErrors($field)
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'danger');

        $this->assertDatabaseCount('platform_settings', 0);
        $this->assertSame(0, PlatformAuditLog::query()->count());
        $this->assertSame(5.00, PlatformSetting::releaseFee(20, 5.00, 'BRL'));
    }

    public function test_cap_of_exactly_100_and_zero_limits_are_accepted(): void
    {
        $this->asRole()->post(route('platform.settings.fees'), $this->fees('0.10', '0', '100'))
            ->assertRedirect(route('platform.settings.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(100.0, PlatformSetting::releaseFeeCapPercent());
        $this->assertSame(0.0, PlatformSetting::releaseFeeMinimum());
    }

    public function test_saving_fees_updates_release_fee_immediately_and_audits_before_and_after(): void
    {
        $this->assertSame(5.00, PlatformSetting::releaseFee(20, 5.00, 'BRL'));

        $this->asRole()->post(route('platform.settings.fees'), $this->fees('0,20', '10', '2'))
            ->assertRedirect(route('platform.settings.index'))
            ->assertSessionHas('toast', ['success', 'Configurações salvas.']);

        // Mesmo processo: o cache da linha foi invalidado ao salvar.
        $this->assertSame(10.00, PlatformSetting::releaseFee(20, 5.00, 'BRL'));
        $this->assertSame(200.00, PlatformSetting::releaseFee(10000, 1.00, 'BRL'));

        $log = PlatformAuditLog::query()->sole();
        $this->assertSame('settings.updated', $log->action);
        $this->assertSame(1, $log->subject_id);
        $this->assertSame('fees', $log->changes['after']['section']);
        $this->assertEquals(0.1, $log->changes['before']['price_per_number']);
        $this->assertEquals(0.2, $log->changes['after']['price_per_number']);
        $this->assertEquals(5, $log->changes['before']['release_fee_cap_percent']);
        $this->assertEquals(2, $log->changes['after']['release_fee_cap_percent']);

        $this->get(route('platform.settings.index'))
            ->assertOk()
            ->assertSee('Tarifa de liberação alterada')
            ->assertSee('R$ 0,10 → R$ 0,20');
    }

    public function test_saving_same_values_does_not_audit(): void
    {
        $this->asRole()->post(route('platform.settings.fees'), $this->fees('0.10', '5', '5'))
            ->assertSessionHas('toast', ['success', 'Nada mudou.']);

        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_saving_another_section_keeps_the_fee_from_config(): void
    {
        $this->asRole()->post(route('platform.settings.general'), ['support_url' => 'https://wa.me/5511999999999', 'pix_reservation_minutes' => '45'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0.10, PlatformSetting::pricePerNumber());
        $this->assertSame(45, PlatformSetting::pixReservationMinutes());
        $this->assertSame('https://wa.me/5511999999999', PlatformSetting::supportUrl());

        $log = PlatformAuditLog::query()->sole();
        $this->assertSame('general', $log->changes['after']['section']);
        $this->assertSame(30, $log->changes['before']['pix_reservation_minutes']);
        $this->assertSame(45, $log->changes['after']['pix_reservation_minutes']);

        $this->actingAs(Customer::factory()->create(), 'admin')
            ->get('/admin')
            ->assertSee('https://wa.me/5511999999999');
    }

    public function test_general_validation_rejects_short_pix_and_invalid_link(): void
    {
        $this->asRole()->post(route('platform.settings.general'), ['support_url' => 'javascript:alert(1)', 'pix_reservation_minutes' => '29'])
            ->assertSessionHasErrors(['support_url', 'pix_reservation_minutes']);

        $this->post(route('platform.settings.general'), ['support_url' => '', 'pix_reservation_minutes' => '1441'])
            ->assertSessionHasErrors(['pix_reservation_minutes']);

        $this->assertDatabaseCount('platform_settings', 0);
        $this->assertSame(30, PlatformSetting::pixReservationMinutes());
    }

    public function test_empty_support_link_falls_back_to_config(): void
    {
        PlatformSetting::query()->create(['price_per_number' => 0.10, 'support_url' => 'https://antigo.exemplo.com']);
        $this->assertSame('https://antigo.exemplo.com', PlatformSetting::supportUrl());

        $this->asRole()->post(route('platform.settings.general'), ['support_url' => '', 'pix_reservation_minutes' => '30'])
            ->assertSessionHasNoErrors();

        $this->assertSame('https://suporte.exemplo.com/padrao', PlatformSetting::supportUrl());
    }

    /**
     * Mesmos casos para o PHP (releaseFee, com a regra salva pela tela) e para o JS do simulador (release-fee.js no Node).
     *
     * @return list<array{0: array{fee: float, feeMinimum: float, feeCapPercent: float}, 1: int, 2: float, 3: string}>
     */
    private static function simulatorCases(): array
    {
        $default = ['fee' => 0.10, 'feeMinimum' => 5.00, 'feeCapPercent' => 5.0];
        $custom = ['fee' => 0.0375, 'feeMinimum' => 2.50, 'feeCapPercent' => 3.33];
        $free = ['fee' => 0.0, 'feeMinimum' => 0.0, 'feeCapPercent' => 0.0];

        return [
            [$default, 20, 5.00, 'BRL'],
            [$default, 100, 50.00, 'BRL'],
            [$default, 10000, 1.00, 'BRL'],
            [$default, 10000, 0.50, 'BRL'],
            [$default, 50, 1.00, 'BRL'],
            [$default, 10000, 1.00, 'USD'],
            [$default, 1000, 0.00, 'BRL'],
            [$custom, 333, 2.00, 'BRL'],
            [$custom, 12345, 0.35, 'BRL'],
            [$custom, 7, 100.00, 'EUR'],
            [$custom, 100000, 0.10, 'BRL'],
            [$free, 500, 10.00, 'BRL'],
        ];
    }

    public function test_simulator_and_release_fee_agree_on_the_same_cases(): void
    {
        $admin = PlatformAdmin::factory()->create();
        $expected = [];

        foreach (self::simulatorCases() as [$rule, $numbers, $price, $currency]) {
            $this->actingAs($admin, 'platform')->post(route('platform.settings.fees'), $this->fees($rule['fee'], $rule['feeMinimum'], $rule['feeCapPercent']))
                ->assertSessionHasNoErrors();

            $fee = PlatformSetting::releaseFee($numbers, $price, $currency);
            $this->assertSame($fee, PlatformSetting::releaseFeeFor($rule + ['feeCurrency' => 'BRL'], $numbers, $price, $currency));
            $expected[] = $fee;
        }

        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            $this->markTestIncomplete('Node não encontrado: só o lado PHP do simulador foi conferido.');
        }

        $module = 'file:///'.ltrim(str_replace('\\', '/', resource_path('js/admin/release-fee.js')), '/');
        $script = 'import { releaseFee } from '.json_encode($module).';'
            .'const cases = '.json_encode(self::simulatorCases()).';'
            .'console.log(JSON.stringify(cases.map(([rule, n, p, c]) => releaseFee({ ...rule, feeCurrency: "BRL" }, n, p, c))));';

        $process = new Process([$node, '--input-type=module', '-e', $script]);
        $process->mustRun();

        $fromJs = json_decode(trim($process->getOutput()), true);
        $this->assertCount(count($expected), $fromJs);
        foreach ($expected as $index => $fee) {
            $this->assertEqualsWithDelta($fee, (float) $fromJs[$index], 0.000001, 'Caso '.$index.' diverge entre PHP e JS.');
        }
    }

    public function test_global_notice_appears_in_admin_and_site_and_disappears_when_turned_off(): void
    {
        $owner = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['customer_id' => $owner->id, 'share_code' => 'rifa-aviso']);
        $text = 'Manutenção hoje às 23h <b>{{title}}</b>';

        $this->get('/')->assertOk()->assertDontSee('site-global-notice', false);

        $this->asRole()->post(route('platform.settings.notice'), ['notice_enabled' => '1', 'notice_type' => 'warning', 'notice_text' => $text])
            ->assertSessionHasNoErrors();

        $escaped = 'Manutenção hoje às 23h &lt;b&gt;{&#123;title}}&lt;/b&gt;';
        $this->get('/')->assertOk()->assertSee('site-global-notice--warning', false)->assertSee($escaped, false);
        $this->get('/share/rifa-aviso')->assertOk()->assertSee('site-global-notice--warning', false)->assertSee($escaped, false);
        $this->actingAs($owner, 'admin')->get('/admin')->assertOk()->assertSee('adm-global-notice', false)->assertSee($escaped, false)
            ->assertDontSee('<b>{{title}}</b>', false);

        $this->assertSame('notice', PlatformAuditLog::query()->sole()->changes['after']['section']);

        $this->asRole()->post(route('platform.settings.notice'), ['notice_enabled' => '0', 'notice_type' => 'warning', 'notice_text' => $text])
            ->assertSessionHasNoErrors();

        $this->assertNull(PlatformSetting::globalNotice());
        $this->get('/')->assertOk()->assertDontSee('site-global-notice', false);
        $this->get('/share/rifa-aviso')->assertOk()->assertDontSee('site-global-notice', false);
        $this->actingAs($owner, 'admin')->get('/admin')->assertOk()->assertDontSee('adm-global-notice', false);
        $this->assertNotNull($raffle->fresh());
    }

    public function test_notice_requires_text_to_be_turned_on_and_a_valid_type(): void
    {
        $this->asRole()->post(route('platform.settings.notice'), ['notice_enabled' => '1', 'notice_type' => 'info', 'notice_text' => '  '])
            ->assertSessionHasErrors('notice_text');

        $this->post(route('platform.settings.notice'), ['notice_enabled' => '1', 'notice_type' => 'party', 'notice_text' => 'Oi'])
            ->assertSessionHasErrors('notice_type');

        $this->post(route('platform.settings.notice'), ['notice_enabled' => '1', 'notice_type' => 'info', 'notice_text' => str_repeat('a', 501)])
            ->assertSessionHasErrors('notice_text');

        $this->assertNull(PlatformSetting::globalNotice());
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_settings_menu_item_is_only_visible_to_owner(): void
    {
        $this->asRole()->get(route('platform.dashboard'))->assertOk()->assertSee(route('platform.settings.index'), false);
        $this->asRole('support')->get(route('platform.dashboard'))->assertOk()->assertDontSee(route('platform.settings.index'), false);
    }
}
