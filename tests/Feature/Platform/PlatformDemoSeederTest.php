<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Models\Transaction;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PlatformDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seeder de demonstração da gestão: todos os estados aparecem, as telas abrem com esses dados,
 * não repete ao rodar de novo e não entra no DatabaseSeeder.
 */
class PlatformDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_every_state_once_and_every_screen_renders_with_it(): void
    {
        $this->withoutVite();
        $this->seed(PlatformDemoSeeder::class);
        $this->seed(PlatformDemoSeeder::class);

        $this->assertSame(1, Customer::query()->where('email', PlatformDemoSeeder::MARKER_EMAIL)->count());
        $this->assertSame(1, Customer::query()->whereNotNull('blocked_at')->count());
        $this->assertTrue(Raffle::query()->whereNotNull('suspended_at')->exists());
        foreach ([Raffle::STATUS_AWAITING_PAYMENT, Raffle::STATUS_ACTIVE, Raffle::STATUS_FINISHED] as $status) {
            $this->assertTrue(Raffle::query()->where('status', $status)->exists(), "status {$status}");
        }
        foreach (['approved', 'pending', 'refunded', 'rejected'] as $status) {
            $this->assertTrue(Transaction::query()->where('status', $status)->exists(), "tarifa {$status}");
        }
        foreach (['pending', 'approved', 'rejected', 'expired', 'superseded', 'refunded'] as $status) {
            $this->assertTrue(NumberPayment::query()->where('status', $status)->exists(), "pagamento {$status}");
        }
        $this->assertSame(5, NumberPayment::query()->whereNotNull('issue')->where('issue', '!=', NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL)->count());
        $this->assertTrue(PlatformAuditLog::query()->where('action', 'customer.blocked')->exists());

        $owner = PlatformAdmin::query()->where('email', 'owner@demo.local')->firstOrFail();
        $this->actingAs($owner, 'platform');

        foreach (['dashboard', 'customers.index', 'raffles.index', 'finance.index', 'payments.index', 'settings.index', 'operations.index', 'team.index', 'audit.index', 'account.index'] as $route) {
            $this->get(route('platform.'.$route))->assertOk();
        }
        $this->get(route('platform.customers.show', Customer::query()->whereNotNull('blocked_at')->value('id')))->assertOk();
        $this->get(route('platform.raffles.show', Raffle::query()->whereNotNull('suspended_at')->value('id')))->assertOk();
        $this->get(route('platform.payments.show', NumberPayment::query()->whereNotNull('issue')->value('id')))->assertOk();
        $this->get(route('platform.finance.show', Transaction::query()->value('id')))->assertOk();
        $this->get(route('platform.audit.show', PlatformAuditLog::query()->value('id')))->assertOk();
    }

    public function test_default_database_seeder_does_not_create_demo_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertFalse(Customer::query()->where('email', PlatformDemoSeeder::MARKER_EMAIL)->exists());
        $this->assertSame(0, PlatformAdmin::query()->count());
    }
}
