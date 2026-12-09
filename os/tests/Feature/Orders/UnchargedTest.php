<?php

namespace Tests\Feature\Orders;

use App\Enums\PartOrigin;
use App\Enums\Stage;
use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\PurchaseAllocation;
use App\Models\Receivable;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\Delivery\Delivery;
use App\Services\Delivery\Uncharged;
use App\Services\Inspections\EntryInspection;
use App\Services\Purchases\Allocations;
use App\Services\Purchases\Invoices;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsOrders;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** "Comprado e não cobrado": a OS não é entregue com compra ou insumo fora da cobrança sem uma decisão. */
class UnchargedTest extends TestCase
{
    use BuildsOrders;
    use BuildsPurchases;
    use RefreshDatabase;

    private const CPF = '52998224725';

    private User $giovana;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->purchaseScene();
        $this->giovana = User::factory()->atendimento()->create(['short_name' => 'Giovana']);
    }

    /** Pronta para retirada, com tudo da entrega preenchido: peça (R$ 300) e serviço (R$ 150) aprovados. */
    private function readyOrder(): ServiceOrder
    {
        $order = $this->order(Stage::ProntaRetirada, ['km_in' => 61230, 'fuel_in' => '1/2']);
        $this->item($order, OrderItem::KIND_PART, ['description' => 'Compressor do ar', 'origin' => PartOrigin::Original, 'price_cents' => 30000, 'cost_cents' => 18000, 'approval' => OrderItem::APPROVED]);
        $this->item($order, OrderItem::KIND_SERVICE, ['description' => 'Troca do compressor', 'price_cents' => 15000, 'approval' => OrderItem::APPROVED]);

        foreach (array_keys(EntryInspection::PHOTOS) as $position) {
            $file = UploadedFile::fake()->image('saida.jpg', 800, 600);
            app(Delivery::class)->storeExitPhoto($order, $position, $file, hash_file('sha256', $file->getRealPath()), null, $this->giovana);
        }

        return app(Delivery::class)->update($order, ['km_out' => '61.240', 'fuel_out' => '1/2', 'replaced_parts' => 'entregues'], $this->giovana);
    }

    /** Nota de R$ 90 comprada para a OS, sem peça do orçamento ligada. */
    private function boughtFor(ServiceOrder $order, string $number = '700', ?int $orderItemId = null): PurchaseAllocation
    {
        $invoice = app(Invoices::class)->createManual(['supplier_name' => self::SUPPLIER_NAME, 'issue_date' => today()->toDateString(), 'number' => $number, 'total' => '90', 'installments' => [['due_date' => today()->addDays(20)->toDateString(), 'amount' => '90']]], $this->gestor());

        return app(Allocations::class)->allocate($invoice->items->first(), ['destination' => 'os', 'service_order_id' => $order->id, 'os_item_id' => $orderItemId], $this->giovana);
    }

    private function deliverData(): array
    {
        return ['who' => 'cliente', 'signer_name' => 'Cliente de Teste', 'signer_document' => self::CPF, 'signature' => $this->inkSignature(), 'payment_method' => 'pix', 'due_dates' => [today()->toDateString()], 'received_now' => true];
    }

    private function uncharged(): Uncharged
    {
        return app(Uncharged::class);
    }

    public function test_os_nao_e_entregue_com_compra_sem_cobranca_ate_alguem_decidir(): void
    {
        $order = $this->readyOrder();
        $this->assertSame([], app(Delivery::class)->missing($order));

        $allocation = $this->boughtFor($order);
        $line = $this->uncharged()->pending($order)->sole();
        $this->assertSame(['compra-'.$allocation->id, 9000, true], [$line['key'], $line['cost_cents'], $line['pending']]);
        $this->assertStringContainsString('Comprado e não cobrado', app(Delivery::class)->missing($order)[0]['label']);

        try {
            app(Delivery::class)->deliver($order, $this->deliverData(), $this->giovana, null, null);
            $this->fail('Não entrega com comprado e não cobrado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('comprado e não cobrado', $e->getMessage());
            $this->assertSame(Stage::ProntaRetirada, $order->fresh()->stage);
        }

        // Cortesia pede o motivo; com ele, fica registrada com o autor e libera a entrega sem cobrar.
        $this->assertThrows(fn () => $this->uncharged()->resolve($order, $line['key'], Uncharged::COURTESY, [], $this->giovana), DomainException::class, 'motivo');
        $this->uncharged()->resolve($order, $line['key'], Uncharged::COURTESY, ['reason' => 'Cliente antigo, combinado com o Gabriel'], $this->giovana);

        $allocation->refresh();
        $this->assertSame([Uncharged::COURTESY, $this->giovana->id], [$allocation->charge_decision, $allocation->charge_decided_by]);
        $this->assertSame('atendimento', AuditLog::query()->where('action', 'delivery.uncharged_resolved')->latest('id')->first()->changes['perfil'] ?? null);
        $this->assertSame([], app(Delivery::class)->missing($order));
        $this->assertFalse($this->uncharged()->lines($order)->sole()['pending']);

        app(Delivery::class)->deliver($order, $this->deliverData(), $this->giovana, null, null);
        $this->assertSame(45000, (int) Receivable::query()->where('service_order_id', $order->id)->sum('total_cents'));
    }

    public function test_cobrar_poe_a_compra_na_conta_com_o_custo_da_nota(): void
    {
        $order = $this->readyOrder();
        $allocation = $this->boughtFor($order);
        $key = 'compra-'.$allocation->id;

        $this->assertThrows(fn () => $this->uncharged()->resolve($order, $key, Uncharged::CHARGE, [], $this->giovana), DomainException::class, 'preço');
        $this->uncharged()->resolve($order, $key, Uncharged::CHARGE, ['price_cents' => 14000], $this->giovana);

        $item = OrderItem::query()->findOrFail($allocation->fresh()->os_item_id);
        $this->assertSame([14000, 9000, OrderItem::APPROVED, Uncharged::CHARGE], [$item->price_cents, $item->cost_cents, $item->approval, $item->charge_decision]);
        $this->assertTrue($this->uncharged()->lines($order)->isEmpty());

        $order = app(Delivery::class)->deliver($order, $this->deliverData(), $this->giovana, null, null);
        $receivable = Receivable::query()->where('service_order_id', $order->id)->firstOrFail();
        $this->assertSame([59000, 27000], [$receivable->total_cents, $receivable->parts_cost_cents]);
    }

    public function test_nao_usado_volta_para_o_estoque_e_sai_da_os(): void
    {
        $order = $this->readyOrder();
        $allocation = $this->boughtFor($order);

        $this->uncharged()->resolve($order, 'compra-'.$allocation->id, Uncharged::STOCK, [], $this->giovana);

        $allocation->refresh();
        $this->assertSame(['estoque', null, Uncharged::STOCK], [$allocation->destination, $allocation->service_order_id, $allocation->charge_decision]);
        $this->assertSame([], app(Delivery::class)->missing($order));
    }

    public function test_compra_ligada_a_peca_cobrada_nao_aparece_e_ligada_a_peca_recusada_aparece(): void
    {
        $order = $this->readyOrder();
        $charged = $order->items()->where('kind', OrderItem::KIND_PART)->first();
        $refused = $this->item($order, OrderItem::KIND_PART, ['description' => 'Filtro de cabine', 'price_cents' => 6000, 'approval' => OrderItem::REFUSED]);

        $this->boughtFor($order, '701', $charged->id);
        $this->assertTrue($this->uncharged()->lines($order)->isEmpty());

        $this->boughtFor($order, '702', $refused->id);
        $this->assertStringContainsString('Filtro de cabine', $this->uncharged()->pending($order)->sole()['source']);
    }

    public function test_miudo_usado_que_o_cliente_recusou_pede_decisao_e_garantia_nao_cobra(): void
    {
        $order = $this->readyOrder();
        $supply = $this->item($order, OrderItem::KIND_PART, ['description' => 'Abraçadeira', 'is_supply' => true, 'price_cents' => 800, 'approval' => OrderItem::REFUSED]);
        $key = 'item-'.$supply->id;

        $this->assertSame($key, $this->uncharged()->pending($order)->sole()['key']);

        // Mecânico não decide; a decisão só vale com a OS pronta para retirada.
        $this->assertThrows(fn () => $this->uncharged()->resolve($order, $key, Uncharged::WARRANTY, ['reason' => 'Retorno de garantia'], User::factory()->mecanico()->create()), DomainException::class, 'atendimento');

        $this->uncharged()->resolve($order, $key, Uncharged::WARRANTY, ['reason' => 'Retorno de garantia'], $this->giovana);
        $this->assertSame([Uncharged::WARRANTY, OrderItem::REFUSED], [$supply->fresh()->charge_decision, $supply->fresh()->approval]);
        $this->assertSame(45000, app(Delivery::class)->amounts($order)['total']);
        $this->assertSame([], app(Delivery::class)->missing($order));

        // Outra OS: o mesmo insumo cobrado entra na conta.
        $other = $this->readyOrder();
        $second = $this->item($other, OrderItem::KIND_PART, ['description' => 'Abraçadeira', 'is_supply' => true, 'needs_pricing' => true, 'price_cents' => null]);
        $this->uncharged()->resolve($other, 'item-'.$second->id, Uncharged::CHARGE, ['price_cents' => 800], $this->giovana);
        $this->assertSame(45800, app(Delivery::class)->amounts($other)['total']);
    }

    public function test_tela_da_entrega_mostra_o_quadro_e_resolve(): void
    {
        $order = $this->readyOrder();
        $allocation = $this->boughtFor($order);
        $key = 'compra-'.$allocation->id;

        Livewire::actingAs($this->giovana)->test('pages::auth.orders.delivery', ['order' => $order])
            ->assertSee('Comprado e não cobrado')
            ->assertSee('Peças (total da nota)')
            ->call('resolveUncharged', $key, 'cortesia')
            ->assertHasErrors('uncharged.'.$key)
            ->set('unchargedReason.'.$key, 'Cortesia combinada com o Gabriel')
            ->call('resolveUncharged', $key, 'cortesia')
            ->assertHasNoErrors()
            ->assertSee('Cortesia: Cortesia combinada com o Gabriel');

        $this->assertSame(Uncharged::COURTESY, $allocation->fresh()->charge_decision);
    }
}
