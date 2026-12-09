<?php

namespace Tests\Feature\Orders;

use App\Enums\Stage;
use App\Models\OrderItem;
use App\Models\SupplyItem;
use App\Models\User;
use App\Services\Items\OrderItems;
use App\Services\Items\Supplies;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

class SuppliesTest extends TestCase
{
    use BuildsOrders;
    use RefreshDatabase;

    private User $gestor;

    private User $giovana;

    private User $robson;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->gestor = User::factory()->gestor()->create();
        $this->giovana = User::factory()->atendimento()->create(['short_name' => 'Giovana']);
        $this->robson = User::factory()->mecanico()->create(['short_name' => 'Robson']);
    }

    private function supplies(): Supplies
    {
        return app(Supplies::class);
    }

    private function oil(): SupplyItem
    {
        return SupplyItem::create(['description' => 'Óleo de teste 5W30', 'unit' => 'L', 'price_cents' => 4500, 'cost_cents' => 3000]);
    }

    public function test_catalogo_nasce_sem_preco_marcado_revisar_e_nao_duplica(): void
    {
        Supplies::seedDefaults();
        $total = SupplyItem::query()->count();
        Supplies::seedDefaults();

        $this->assertGreaterThan(10, $total);
        $this->assertSame($total, SupplyItem::query()->count());
        $this->assertSame(0, SupplyItem::query()->whereNotNull('price_cents')->orWhereNotNull('cost_cents')->count());
        $this->assertSame($total, SupplyItem::query()->where('needs_review', true)->count());
    }

    public function test_lista_do_mecanico_nao_traz_preco_nem_custo(): void
    {
        $this->oil();
        $rows = $this->supplies()->picker('teste');

        $this->assertCount(1, $rows);
        $this->assertSame(['id', 'description', 'unit'], array_keys($rows->first()));
    }

    public function test_mais_usados_vem_primeiro_e_desligado_some(): void
    {
        SupplyItem::create(['description' => 'Abraçadeira A', 'uses' => 1]);
        SupplyItem::create(['description' => 'Zeta muito usado', 'uses' => 9]);
        SupplyItem::create(['description' => 'Desligado', 'uses' => 99, 'active' => false]);

        $this->assertSame(['Zeta muito usado', 'Abraçadeira A'], $this->supplies()->picker()->pluck('description')->all());
    }

    public function test_mecanico_lanca_miudo_e_o_preco_vem_do_catalogo(): void
    {
        $order = $this->order(Stage::EmExecucao);
        $oil = $this->oil();

        $item = $this->supplies()->use($order, $oil, '3,5', $this->robson);

        $this->assertTrue($item->is_supply);
        $this->assertSame(4500, $item->price_cents);
        $this->assertSame(3000, $item->cost_cents);
        $this->assertSame('3,5 L', $item->quantityLabel());
        $this->assertSame($this->robson->id, $item->mechanic_id);
        $this->assertSame($this->robson->id, $item->created_by);
        $this->assertFalse($item->needs_pricing);
        $this->assertFalse($item->requires_photos);
        $this->assertNull($item->budget_id);
        $this->assertSame(1, $oil->fresh()->uses);
        $this->assertDatabaseHas('audit_logs', ['action' => 'supply.used']);
    }

    public function test_item_do_catalogo_sem_preco_fica_a_precificar_ate_o_atendimento_por_o_preco(): void
    {
        $order = $this->order(Stage::EmExecucao);
        $item = $this->supplies()->use($order, SupplyItem::create(['description' => 'Conector de teste']), 1, $this->robson);

        $this->assertTrue($item->needs_pricing);

        app(OrderItems::class)->update($item, ['price_cents' => 1200], $this->giovana);

        $this->assertFalse($item->fresh()->needs_pricing);
    }

    public function test_preco_que_o_atendimento_poe_na_os_fica_guardado_no_catalogo_que_estava_sem_preco(): void
    {
        $order = $this->order(Stage::EmExecucao);
        $supply = SupplyItem::create(['description' => 'Abraçadeira de teste', 'unit' => 'un', 'needs_review' => true]);
        $item = $this->supplies()->use($order, $supply, 2, $this->robson);

        app(OrderItems::class)->update($item, ['price_cents' => 1200], $this->giovana);

        $this->assertSame(1200, (int) $supply->fresh()->price_cents);
        $this->assertFalse($this->supplies()->use($order, $supply->fresh(), 1, $this->robson)->needs_pricing);

        // Preço que o catálogo já tem não muda por causa de uma OS.
        $oil = $this->oil();
        $other = $this->supplies()->use($order, $oil, 1, $this->robson);
        app(OrderItems::class)->update($other, ['price_cents' => 9900], $this->giovana);
        $this->assertSame(4500, (int) $oil->fresh()->price_cents);
    }

    public function test_fora_da_lista_entra_com_texto_e_fica_a_precificar(): void
    {
        $order = $this->order(Stage::EmExecucao);

        $item = $this->supplies()->offList($order, '  Conector   do sensor de ré ', 2, $this->robson);

        $this->assertSame('Conector do sensor de ré', $item->description);
        $this->assertTrue($item->needs_pricing);
        $this->assertNull($item->price_cents);
        $this->assertNull($item->supply_item_id);

        $file = UploadedFile::fake()->image('miudo.jpg', 800, 600);
        $this->supplies()->attachPhoto($item, $file, hash_file('sha256', $file->getRealPath()), null, $this->robson);

        $this->assertSame(1, $item->media()->count());
    }

    public function test_so_lanca_com_o_servico_aprovado_ou_em_execucao(): void
    {
        $order = $this->order(Stage::EmDiagnostico);

        $this->expectException(DomainException::class);
        $this->supplies()->use($order, $this->oil(), 1, $this->robson);
    }

    public function test_quantidade_absurda_e_recusada(): void
    {
        $order = $this->order(Stage::EmExecucao);

        $this->expectException(DomainException::class);
        $this->supplies()->use($order, $this->oil(), 0, $this->robson);
    }

    public function test_so_o_gestor_muda_o_catalogo(): void
    {
        $item = $this->supplies()->save(null, ['description' => 'Lâmpada de teste', 'unit' => 'un', 'price_cents' => 1500], $this->gestor);
        $this->assertSame(1500, $item->price_cents);
        $this->assertFalse($item->needs_review);

        $this->expectException(DomainException::class);
        $this->supplies()->save($item, ['description' => 'Outra', 'price_cents' => 1], $this->giovana);
    }

    public function test_tela_da_execucao_lanca_em_dois_toques_sem_mostrar_preco(): void
    {
        $order = $this->order(Stage::EmExecucao);
        $oil = $this->oil();

        Livewire::actingAs($this->robson)->test('pages::auth.orders.supplies', ['order' => $order])
            ->set('supplyOpen', true)
            ->assertSee('Óleo de teste 5W30')
            ->assertDontSee('45,00')
            ->assertDontSee('30,00')
            ->set('supplyId', $oil->id)
            ->call('launchSupply')
            ->assertHasNoErrors()
            ->assertSee('Robson')
            ->assertDontSee('45,00');

        $this->assertSame(1, OrderItem::query()->where('service_order_id', $order->id)->where('is_supply', true)->count());
    }

    public function test_tela_lanca_fora_da_lista_e_deixa_tirar(): void
    {
        $order = $this->order(Stage::EmExecucao);

        $screen = Livewire::actingAs($this->robson)->test('pages::auth.orders.supplies', ['order' => $order])
            ->set('supplyOpen', true)
            ->set('supplyOffList', true)
            ->call('launchSupply')
            ->assertHasErrors('supplyText')
            ->set('supplyText', 'Cinta especial')
            ->set('supplyQty', '2')
            ->call('launchSupply')
            ->assertHasNoErrors()
            ->assertSee('fora da lista');

        $item = OrderItem::query()->where('is_supply', true)->firstOrFail();
        $screen->call('removeSupply', $item->id);

        $this->assertNull($item->fresh());
    }

    public function test_pagina_do_catalogo_e_so_do_gestor(): void
    {
        $this->actingAs($this->giovana)->get(route('settings.supplies'))->assertForbidden();
        $this->actingAs($this->gestor)->get(route('settings.supplies'))->assertOk()->assertSee('Óleo de motor 5W30');

        Livewire::actingAs($this->gestor)->test('pages::auth.settings.supplies')
            ->set('description', 'Arruela de teste')
            ->set('price', '2,50')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(250, SupplyItem::query()->where('description', 'Arruela de teste')->value('price_cents'));
    }
}
