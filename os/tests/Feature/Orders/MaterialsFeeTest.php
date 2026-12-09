<?php

namespace Tests\Feature\Orders;

use App\Enums\Stage;
use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\PurchaseInvoiceItem;
use App\Models\ServiceOrder;
use App\Models\SupplyItem;
use App\Models\User;
use App\Services\Budgets\Budgets;
use App\Services\Delivery\Delivery;
use App\Services\Execution\Execution;
use App\Services\Items\MaterialsFee;
use App\Services\Items\OrderItems;
use App\Services\Items\Supplies;
use App\Services\Purchases\Allocations;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** Taxa de materiais (A1), data e valor das notas emitidas (B4) e saldo de estoque dos insumos (B5). */
class MaterialsFeeTest extends TestCase
{
    use BuildsOrders;
    use BuildsPurchases;
    use RefreshDatabase;

    private function fee(ServiceOrder $order): ?OrderItem
    {
        return $order->items()->where('is_materials_fee', true)->first();
    }

    public function test_sem_regra_em_ajustes_nada_e_cobrado(): void
    {
        $giovana = User::factory()->atendimento()->create();
        $order = $this->order(Stage::AguardandoCotacao);
        app(OrderItems::class)->add($order, OrderItem::KIND_SERVICE, ['description' => 'Troca de pastilhas', 'hours' => 1, 'price_cents' => 20000], $giovana);

        $this->assertNull($this->fee($order));
        $this->assertNull(app(MaterialsFee::class)->byRule($order));
    }

    public function test_valor_fixo_entra_sozinho_e_o_atendimento_muda_ou_zera_com_registro(): void
    {
        Settings::set('materials.mode', 'fixo');
        Settings::set('materials.fixed_cents', 1500);
        $giovana = User::factory()->atendimento()->create();
        $this->actingAs($giovana);
        $order = $this->order(Stage::AguardandoCotacao);
        $items = app(OrderItems::class);

        // Só peça: sem serviço não há taxa.
        $items->add($order, OrderItem::KIND_PART, ['description' => 'Pastilha dianteira', 'quantity' => 1], $giovana);
        $this->assertNull($this->fee($order));

        $service = $items->add($order, OrderItem::KIND_SERVICE, ['description' => 'Troca de pastilhas', 'hours' => 1, 'price_cents' => 20000], $giovana);
        $line = $this->fee($order);
        $this->assertSame(MaterialsFee::DESCRIPTION, $line->description);
        $this->assertSame(1500, $line->price_cents);
        $this->assertTrue($line->isPart(), 'não entra na mão de obra');

        // A linha não se edita como item comum, nem aparece na lista de peças da execução.
        try {
            $items->update($line, ['price_cents' => 1], $giovana);
            $this->fail('a linha de materiais não muda por aqui');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('condições do orçamento', $e->getMessage());
        }

        // O atendimento põe outro valor nesta OS e depois zera: fica na auditoria.
        $budgets = app(Budgets::class);
        $budgets->updateConditions($order, ['materials_fee_override_cents' => 900], $giovana);
        $this->assertSame(900, $this->fee($order)->price_cents);
        $budgets->updateConditions($order->fresh(), ['materials_fee_override_cents' => 0], $giovana);
        $this->assertNull($this->fee($order));
        $log = AuditLog::query()->where('action', 'budget.conditions')->latest('id')->first();
        $this->assertSame($giovana->id, $log->user_id);
        $this->assertSame(0, $log->changes['materials_fee_override_cents']['depois']);

        // Em branco volta para a regra; tirar o serviço tira a linha.
        $budgets->updateConditions($order->fresh(), ['materials_fee_override_cents' => null], $giovana);
        $this->assertSame(1500, $this->fee($order)->price_cents);
        $items->remove($service, $giovana);
        $this->assertNull($this->fee($order));
    }

    public function test_percentual_da_mao_de_obra_respeita_o_teto(): void
    {
        Settings::set('materials.mode', 'percentual');
        Settings::set('materials.percent_hundredths', 500);
        Settings::set('materials.cap_cents', 3000);
        $giovana = User::factory()->atendimento()->create();
        $order = $this->order(Stage::AguardandoCotacao);
        $items = app(OrderItems::class);

        $service = $items->add($order, OrderItem::KIND_SERVICE, ['description' => 'Revisão', 'hours' => 2, 'price_cents' => 40000], $giovana);
        $this->assertSame(2000, $this->fee($order)->price_cents, '5% de R$ 400');

        $items->update($service, ['price_cents' => 100000], $giovana);
        $this->assertSame(3000, $this->fee($order)->price_cents, 'teto');

        // Sem o teto preenchido a regra está incompleta: nada é cobrado.
        Settings::set('materials.cap_cents', null);
        $this->assertNull(app(MaterialsFee::class)->byRule($order->fresh()));
    }

    public function test_linha_de_materiais_fica_fora_da_lista_de_pecas_da_execucao(): void
    {
        $order = $this->order(Stage::EmExecucao);
        $this->item($order, OrderItem::KIND_PART, ['description' => MaterialsFee::DESCRIPTION, 'is_materials_fee' => true, 'approval' => OrderItem::APPROVED, 'price_cents' => 1500]);
        $this->item($order, OrderItem::KIND_PART, ['description' => 'Pastilha', 'approval' => OrderItem::APPROVED, 'price_cents' => 9000]);

        $this->assertSame(['Pastilha'], app(Execution::class)->approvedParts($order)->pluck('description')->all());
    }

    public function test_nota_emitida_guarda_data_e_valor_de_cada_uma(): void
    {
        $giovana = User::factory()->atendimento()->create();
        $order = $this->order(Stage::Entregue);

        app(Delivery::class)->updateInvoice($order, 'emitida', '123', '456', $giovana, [
            'service_date' => '2027-01-10', 'service_cents' => 20000, 'parts_date' => '2027-01-11', 'parts_cents' => 9000,
        ]);

        $order->refresh();
        $this->assertSame('2027-01-10', $order->invoice_service_date->toDateString());
        $this->assertSame(20000, $order->invoice_service_cents);
        $this->assertSame('2027-01-11', $order->invoice_parts_date->toDateString());
        $this->assertSame(9000, $order->invoice_parts_cents);
    }

    public function test_saldo_do_insumo_entra_pela_compra_para_o_estoque_e_sai_pelo_lancamento_na_os(): void
    {
        $this->purchaseScene();
        $gestor = $this->gestor();
        $oil = SupplyItem::create(['description' => 'Óleo de teste 5W30', 'unit' => 'L', 'price_cents' => 4500]);
        $clamp = SupplyItem::create(['description' => 'Abraçadeira de teste', 'unit' => 'un']);
        $invoice = $this->importInvoice(['number' => 90, 'items' => [['code' => 'O1', 'name' => 'OLEO 5W30', 'qty' => 10, 'total' => 300.0]]]);
        $item = PurchaseInvoiceItem::query()->where('purchase_invoice_id', $invoice->id)->firstOrFail();

        app(Allocations::class)->allocate($item, ['destination' => 'estoque', 'supply_item_id' => $oil->id, 'quantity' => 10], $gestor);

        $order = $this->order(Stage::EmExecucao);
        $this->item($order, OrderItem::KIND_PART, ['description' => $oil->description, 'supply_item_id' => $oil->id, 'is_supply' => true, 'quantity' => 4]);
        $this->item($order, OrderItem::KIND_PART, ['description' => $clamp->description, 'supply_item_id' => $clamp->id, 'is_supply' => true, 'quantity' => 2]);
        // Lançado e não usado, e OS cancelada, não baixam o saldo.
        $this->item($order, OrderItem::KIND_PART, ['description' => $oil->description, 'supply_item_id' => $oil->id, 'is_supply' => true, 'quantity' => 1, 'not_used' => true]);
        $this->item($this->order(Stage::Cancelada), OrderItem::KIND_PART, ['description' => $oil->description, 'supply_item_id' => $oil->id, 'is_supply' => true, 'quantity' => 3]);

        $stock = app(Supplies::class)->stock();
        $this->assertSame(6.0, $stock[$oil->id]);
        $this->assertSame(-2.0, $stock[$clamp->id], 'negativo é permitido: indica compra não lançada');
    }
}
