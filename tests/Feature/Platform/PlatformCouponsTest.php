<?php

namespace Tests\Feature\Platform;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cupons da gestão: só Owner e Finance, criação validada e auditada, desativar/reativar e contagem de usos.
 */
class PlatformCouponsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, mixed> */
    private function validCoupon(array $overrides = []): array
    {
        return array_merge([
            'code' => 'bem-vindo 10',
            'discount_type' => Coupon::TYPE_PERCENT,
            'discount_value' => '10,5',
            'max_uses' => '50',
            'expires_at' => now()->addMonth()->toDateString(),
            'note' => 'Campanha de lançamento',
        ], $overrides);
    }

    public function test_only_owner_and_finance_manage_coupons(): void
    {
        $coupon = Coupon::factory()->create();

        $this->get(route('platform.coupons.index'))->assertNotFound();

        $this->actingAs(PlatformAdmin::factory()->support()->create(), 'platform');
        $this->get(route('platform.coupons.index'))->assertForbidden();
        $this->post(route('platform.coupons.store'), $this->validCoupon())->assertForbidden();
        $this->post(route('platform.coupons.disable', $coupon))->assertForbidden();

        $this->actingAs(PlatformAdmin::factory()->finance()->create(), 'platform');
        $this->get(route('platform.coupons.index'))->assertOk()->assertSee(__('platform.nav.coupons'));

        $this->assertNull($coupon->fresh()->disabled_at);
        $this->assertDatabaseCount('coupons', 1);
    }

    public function test_owner_creates_a_coupon_with_normalized_code_and_audit(): void
    {
        $owner = PlatformAdmin::factory()->create();

        $this->actingAs($owner, 'platform')->post(route('platform.coupons.store'), $this->validCoupon())
            ->assertRedirect(route('platform.coupons.index'))
            ->assertSessionHas('toast', ['success', __('platform.coupons.flash.created', ['code' => 'BEM-VINDO10'])]);

        $coupon = Coupon::query()->sole();
        $this->assertSame('BEM-VINDO10', $coupon->code);
        $this->assertSame(10.5, $coupon->discount_value);
        $this->assertSame(50, $coupon->max_uses);
        $this->assertTrue($coupon->expires_at->isSameDay(now()->addMonth()));
        $this->assertSame($owner->id, $coupon->platform_admin_id);

        $log = PlatformAuditLog::query()->where('action', 'coupon.created')->sole();
        $this->assertSame($coupon->id, $log->subject_id);
        $this->assertSame('BEM-VINDO10', data_get($log->changes, 'after.code'));

        $this->get(route('platform.coupons.index'))->assertOk()->assertSee('BEM-VINDO10')->assertSee('Campanha de lançamento');
    }

    public function test_invalid_coupons_are_rejected(): void
    {
        Coupon::factory()->create(['code' => 'EXISTE']);
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform');

        $cases = [
            ['code' => 'existe'],
            ['code' => 'a!'],
            ['discount_value' => '150'],
            ['discount_value' => '0'],
            ['discount_type' => 'other'],
            ['max_uses' => '0'],
            ['expires_at' => now()->subDay()->toDateString()],
        ];

        foreach ($cases as $override) {
            $this->post(route('platform.coupons.store'), $this->validCoupon($override))
                ->assertRedirect(route('platform.coupons.index'))
                ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'danger');
        }

        $this->assertDatabaseCount('coupons', 1);
    }

    public function test_fixed_coupon_accepts_values_above_100(): void
    {
        $this->actingAs(PlatformAdmin::factory()->finance()->create(), 'platform')
            ->post(route('platform.coupons.store'), $this->validCoupon(['discount_type' => Coupon::TYPE_FIXED, 'discount_value' => '250', 'max_uses' => '', 'expires_at' => '']))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'success');

        $coupon = Coupon::query()->sole();
        $this->assertSame(Coupon::TYPE_FIXED, $coupon->discount_type);
        $this->assertNull($coupon->max_uses);
        $this->assertNull($coupon->expires_at);
    }

    public function test_disable_and_enable_are_audited_and_list_shows_uses(): void
    {
        $coupon = Coupon::factory()->maxUses(3)->create(['code' => 'USADO']);
        Raffle::factory()->count(2)->for(Customer::factory())->create(['coupon_id' => $coupon->id]);
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform');

        $this->get(route('platform.coupons.index'))->assertOk()->assertSee('2 / 3');

        $this->post(route('platform.coupons.disable', $coupon))->assertSessionHas('toast', ['success', __('platform.coupons.flash.disabled')]);
        $this->assertTrue($coupon->fresh()->isDisabled());
        $this->post(route('platform.coupons.disable', $coupon))->assertSessionHas('toast', ['danger', __('platform.coupons.flash.unchanged')]);

        $this->post(route('platform.coupons.enable', $coupon))->assertSessionHas('toast', ['success', __('platform.coupons.flash.enabled')]);
        $this->assertFalse($coupon->fresh()->isDisabled());

        $this->assertSame(['coupon.disabled', 'coupon.enabled'], PlatformAuditLog::query()->orderBy('id')->pluck('action')->all());
    }
}
