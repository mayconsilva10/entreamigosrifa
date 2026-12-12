<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Duplicar rifa (menu ⋯ da lista): a cópia herda prêmio, textos, preço, quantidade e fotos,
 * mas nasce aguardando liberação, com números livres, sem ganhadores e sem data.
 */
class RaffleDuplicateTest extends TestCase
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

    public function test_list_menu_offers_duplicate_action(): void
    {
        $raffle = Raffle::factory()->create(['customer_id' => $this->owner->id]);

        $this->actingAs($this->owner, 'admin')->get('/admin/sortition')
            ->assertOk()
            ->assertSee('action="'.url('/admin/sortition/'.$raffle->id.'/duplicate').'"', false)
            ->assertSee(__('admin.raffles.menu.duplicate'));

        $html = $this->get('/admin/sortition')->getContent();
        $this->assertMatchesRegularExpression('#/duplicate"><input type="hidden" name="_token" value="[^"]+"#', $html);
    }

    public function test_duplicate_copies_raffle_as_fresh_draft_and_opens_edit(): void
    {
        Storage::fake('public');
        $stored = UploadedFile::fake()->image('bike.jpg')->storeAs('images/photos/2026/11', 'bike-abc123.jpg', 'public');
        $buyer = Customer::factory()->create();

        $source = Raffle::factory()
            ->withNumbers([1, 2], Raffle::UNAVAILABLE, $buyer->id)
            ->withNumbers([3], Raffle::RESERVED, $buyer->id)
            ->create([
                'customer_id' => $this->owner->id,
                'title' => 'Bicicleta',
                'description' => 'Aro 29',
                'draw_rules' => 'Loteria Federal',
                'number_price' => 12.5,
                'share_code' => 'bike',
                'photos' => json_encode(['storage/'.$stored]),
                'winners' => json_encode([['number' => 1]]),
                'draw_date' => '2026-12-20 20:00:00',
            ]);

        $response = $this->actingAs($this->owner, 'admin')->post('/admin/sortition/'.$source->id.'/duplicate');

        $copy = Raffle::query()->where('id', '!=', $source->id)->sole();
        $response->assertRedirect('/admin/sortition/'.$copy->id.'/edit?status=duplicated');

        $this->assertSame('Bicicleta '.__('admin.raffles.copy_suffix'), $copy->title);
        $this->assertSame('Aro 29', $copy->description);
        $this->assertSame('Loteria Federal', $copy->draw_rules);
        $this->assertSame(12.5, $copy->number_price);
        $this->assertSame($source->total_numbers, $copy->total_numbers);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $copy->status);
        $this->assertNotSame($source->share_code, $copy->share_code);
        $this->assertNull($copy->draw_date);
        $this->assertSame([], $copy->winnersList());
        $this->assertSame(0, $copy->takenNumbers()->count());
        $this->assertSame($copy->total_numbers, $copy->availableCount());

        $photos = $copy->photosList();
        $this->assertCount(1, $photos);
        $this->assertNotSame('storage/'.$stored, $photos[0]);
        Storage::disk('public')->assertExists(substr($photos[0], strlen('storage/')));
        Storage::disk('public')->assertExists($stored);

        $this->get('/admin/sortition/'.$copy->id.'/edit?status=duplicated')
            ->assertOk()
            ->assertSee(__('admin.raffles.flash.duplicated'));
    }

    public function test_duplicate_copies_model_and_advanced_settings(): void
    {
        $source = Raffle::factory()->randomMode()->withLimits(2, 40)->withExpiration(180)->create([
            'customer_id' => $this->owner->id,
            'allow_random' => false,
            'require_email' => true,
            'show_progress' => false,
            'show_participants' => true,
            'show_ranking' => true,
            'show_purchase_alerts' => true,
            'show_raised' => true,
        ]);

        $this->actingAs($this->owner, 'admin')->post('/admin/sortition/'.$source->id.'/duplicate');

        $copy = Raffle::query()->where('id', '!=', $source->id)->sole();
        $this->assertSame(Raffle::MODE_RANDOM, $copy->selection_mode);
        $this->assertFalse($copy->allow_random);
        $this->assertSame(2, $copy->min_per_order);
        $this->assertSame(40, $copy->max_per_order);
        $this->assertSame(180, $copy->reservation_minutes);
        $this->assertTrue($copy->require_email);
        $this->assertFalse($copy->show_progress);
        $this->assertTrue($copy->show_participants);
        $this->assertTrue($copy->show_ranking);
        $this->assertTrue($copy->show_purchase_alerts);
        $this->assertTrue($copy->show_raised);
    }

    public function test_cannot_duplicate_raffle_of_another_owner(): void
    {
        $raffle = Raffle::factory()->create();

        $this->actingAs($this->owner, 'admin')->post('/admin/sortition/'.$raffle->id.'/duplicate')
            ->assertRedirect('/admin/sortition');

        $this->assertSame(1, Raffle::query()->count());
    }
}
