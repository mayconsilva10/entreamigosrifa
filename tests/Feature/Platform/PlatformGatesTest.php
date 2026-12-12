<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Gates platform.* por papel: Owner tudo, Finance dinheiro + leitura, Support donos/rifas sem dinheiro nem configurações.
 */
class PlatformGatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_do_everything(): void
    {
        $owner = PlatformAdmin::factory()->create();

        foreach (['platform.team.manage', 'platform.settings.manage', 'platform.finance.manage', 'platform.customers.manage'] as $ability) {
            $this->assertTrue(Gate::forUser($owner)->allows($ability), $ability);
        }
    }

    public function test_finance_handles_money_and_only_reads_customers(): void
    {
        $finance = PlatformAdmin::factory()->finance()->create();

        $this->assertTrue(Gate::forUser($finance)->allows('platform.finance.manage'));
        $this->assertTrue(Gate::forUser($finance)->allows('platform.payments.view'));
        $this->assertTrue(Gate::forUser($finance)->allows('platform.customers.view'));
        $this->assertTrue(Gate::forUser($finance)->denies('platform.customers.manage'));
        $this->assertTrue(Gate::forUser($finance)->denies('platform.settings.manage'));
        $this->assertTrue(Gate::forUser($finance)->denies('platform.team.manage'));
    }

    public function test_support_manages_customers_and_raffles_without_money_or_settings(): void
    {
        $support = PlatformAdmin::factory()->support()->create();

        $this->assertTrue(Gate::forUser($support)->allows('platform.customers.manage'));
        $this->assertTrue(Gate::forUser($support)->allows('platform.raffles.manage'));
        $this->assertTrue(Gate::forUser($support)->denies('platform.finance.view'));
        $this->assertTrue(Gate::forUser($support)->denies('platform.payments.view'));
        $this->assertTrue(Gate::forUser($support)->denies('platform.settings.manage'));
    }

    public function test_disabled_admin_and_raffle_owner_are_never_authorized(): void
    {
        $this->assertTrue(Gate::forUser(PlatformAdmin::factory()->disabled()->create())->denies('platform.dashboard'));
        $this->assertTrue(Gate::forUser(Customer::factory()->create())->denies('platform.dashboard'));
    }
}
