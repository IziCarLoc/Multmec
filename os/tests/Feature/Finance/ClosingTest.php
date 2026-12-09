<?php

namespace Tests\Feature\Finance;

use App\Enums\Stage;
use App\Models\CashEntry;
use App\Models\OrderItem;
use App\Models\Payable;
use App\Models\PurchaseInvoiceItem;
use App\Models\Receivable;
use App\Models\Supplier;
use App\Models\SupplyItem;
use App\Models\User;
use App\Services\Delivery\Uncharged;
use App\Services\Finance\Closing;
use App\Services\Finance\OpeningBalances;
use App\Services\Finance\Receivables;
use App\Services\Purchases\Allocations;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsOrders;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** B6 (relatórios de fechamento) e a virada (saldo anterior por OS antiga, data de virada). */
class ClosingTest extends TestCase
{
    use BuildsOrders;
    use BuildsPurchases;
    use RefreshDatabase;

    private const ROW = ['cliente' => 'Fulano de Teste', 'telefone' => '51991230000', 'placa' => 'abc1d23', 'veiculo' => 'Gol 1.0', 'os_antiga' => '1190', 'data_servico' => '15/11/2026', 'valor_original' => '1.000,00', 'ja_recebido' => '400,00', 'observacao' => 'combinado para janeiro'];

    public function test_saldo_anterior_entra_pelo_saldo_em_aberto_e_nao_duplica(): void
    {
        $giovana = User::factory()->atendimento()->create();
        $balances = app(OpeningBalances::class);

        $receivable = $balances->add(self::ROW, $giovana);

        $this->assertTrue($receivable->opening_balance);
        $this->assertSame(60000, $receivable->total_cents);
        $this->assertSame('ANT 1190', $receivable->order_number);
        $this->assertSame('ABC1D23', $receivable->plate);
        $this->assertSame('2026-11-15', $receivable->service_date->toDateString());
        $this->assertStringContainsString('já recebido antes', $receivable->notes);
        $this->assertSame('51991230000', $receivable->customer->whatsapp);
        $this->assertSame(0, CashEntry::query()->count(), 'o que foi recebido antes da virada não entra no caixa');

        try {
            $balances->add(self::ROW, $giovana);
            $this->fail('a mesma linha não entra duas vezes');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('já foi lançado', $e->getMessage());
        }

        $this->expectExceptionMessage('OS quitada não entra');
        $balances->add(['ja_recebido' => '1.000,00', 'os_antiga' => '1191'] + self::ROW, $giovana);
    }

    public function test_csv_mostra_a_previa_trava_com_erro_e_pula_o_que_ja_entrou(): void
    {
        $giovana = User::factory()->atendimento()->create();
        $balances = app(OpeningBalances::class);
        $balances->add(self::ROW, $giovana);
        $header = implode(';', OpeningBalances::COLUMNS);
        $first = 'Fulano de Teste;51991230000;abc1d23;Gol 1.0;1190;15/11/2026;1.000,00;400,00;combinado para janeiro';
        $second = 'Beltrana de Teste;;;;1201;2026-12-01;350,00;;';

        $preview = $balances->preview($header."\n".$first."\n".$second."\nSem Valor;;;;1202;01/12/2026;;;");
        $this->assertCount(3, $preview);
        $this->assertTrue($preview[0]['duplicate']);
        $this->assertSame(35000, $preview[1]['balance']);
        $this->assertStringContainsString('valor original', $preview[2]['error']);

        try {
            $balances->import($header."\n".$second."\nSem Valor;;;;1202;01/12/2026;;;", $giovana);
            $this->fail('linha com erro trava tudo');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('1 linha(s) com erro', $e->getMessage());
        }

        $this->assertSame(1, Receivable::query()->where('opening_balance', true)->count(), 'nada entrou pela metade');
        $this->assertSame(['created' => 1, 'skipped' => 1], $balances->import($header."\n".$first."\n".$second, $giovana));
        $this->assertSame(2, Receivable::query()->where('opening_balance', true)->count());
    }

    public function test_recebimento_do_saldo_anterior_entra_no_caixa_e_no_fechamento(): void
    {
        $giovana = User::factory()->atendimento()->create();
        $this->actingAs($giovana);
        $receivable = app(OpeningBalances::class)->add(self::ROW, $giovana);
        app(Receivables::class)->addPayment($receivable, '2027-01-05', 25000, $giovana);

        $money = app(Closing::class)->receivedVsOpen('2027-01-01', '2027-01-31');
        $this->assertSame(25000, $money['received_opening']);
        $this->assertSame(0, $money['received']);
        $this->assertSame(35000, $money['open_opening']);
    }

    public function test_fechamento_separa_comprado_por_destino_cortesia_paga_sem_nota_e_os_sem_nota(): void
    {
        Settings::set('cutover_date', '2027-01-01');
        $this->purchaseScene();
        $gestor = $this->gestor();
        $this->actingAs($gestor);
        $order = $this->order(Stage::Entregue, ['delivered_at' => '2027-01-20 10:00:00']);
        $part = $this->item($order, OrderItem::KIND_PART, ['approval' => OrderItem::APPROVED, 'price_cents' => 30000]);
        $oil = SupplyItem::create(['description' => 'Óleo de teste', 'unit' => 'L', 'cost_cents' => 3000, 'price_cents' => 4500]);
        $this->item($order, OrderItem::KIND_PART, ['description' => 'Óleo de teste', 'supply_item_id' => $oil->id, 'is_supply' => true, 'quantity' => 2, 'approval' => OrderItem::APPROVED, 'price_cents' => 4500]);

        $invoice = $this->importInvoice(['number' => 91, 'yymm' => '2701', 'issued_at' => '2027-01-10T09:00:00-03:00', 'items' => [
            ['code' => 'P1', 'name' => 'BIELETA', 'qty' => 1, 'total' => 200.0],
            ['code' => 'P2', 'name' => 'ESTOPA', 'qty' => 1, 'total' => 50.0],
            ['code' => 'P3', 'name' => 'FILTRO', 'qty' => 1, 'total' => 80.0],
        ]]);
        $items = PurchaseInvoiceItem::query()->where('purchase_invoice_id', $invoice->id)->orderBy('item_number')->get();
        $allocations = app(Allocations::class);
        $allocations->allocate($items[0], ['destination' => 'os', 'service_order_id' => $order->id, 'os_item_id' => $part->id], $gestor);
        $allocations->allocate($items[1], ['destination' => 'uso_interno'], $gestor);

        $closing = app(Closing::class);
        $byDestination = collect($closing->purchasesByDestination('2027-01-01', '2027-01-31')['rows'])->pluck('cents', 'key');
        $this->assertSame(20000, $byDestination['os']);
        $this->assertSame(5000, $byDestination['uso_interno']);
        $this->assertSame(8000, $byDestination['sem_destino']);

        // Cortesia decidida no mês entra pelo custo.
        $extra = $allocations->allocate($items[2], ['destination' => 'os', 'service_order_id' => $order->id], $gestor);
        $extra->update(['charge_decision' => Uncharged::COURTESY, 'charge_reason' => 'cliente antigo', 'charge_decided_at' => '2027-01-21 09:00:00', 'charge_decided_by' => $gestor->id]);
        $this->assertSame(8000, $closing->courtesies('2027-01-01', '2027-01-31')['cents']);

        // Conta de peça paga sem nota aparece; conta fixa e compra anterior à virada, não.
        $supplier = Supplier::query()->firstOrFail();
        $base = ['supplier_id' => $supplier->id, 'due_date' => '2027-01-15', 'amount_cents' => 12000, 'status' => 'pago', 'paid_on' => '2027-01-15', 'created_by' => $gestor->id];
        Payable::create($base + ['issue_date' => '2027-01-05']);
        $old = Payable::create(['amount_cents' => 7000, 'issue_date' => '2026-12-20'] + $base);
        $paid = $closing->paidWithoutInvoice('2027-01-01', '2027-01-31');
        $this->assertSame(12000, $paid['cents']);
        $this->assertSame('compra_anterior', CashEntry::query()->where('source_type', CashEntry::SOURCE_PAYABLE)->where('source_id', $old->id)->value('category'));

        // OS entregue sem nota aparece; com a nota registrada, sai.
        $this->assertSame([$order->id], $closing->deliveredWithoutInvoice('2027-01-01', '2027-01-31')->pluck('id')->all());
        $row = $closing->orders('2027-01-01', '2027-01-31')[0];
        $this->assertSame(28000, $row['purchases']);
        $this->assertSame(6000, $row['supplies']);
        $this->assertSame(39000, $row['charged']);
        $this->assertSame(5000, $row['margin']);
        $order->update(['invoice_status' => 'emitida', 'invoice_service_number' => '55']);
        $this->assertCount(0, $closing->deliveredWithoutInvoice('2027-01-01', '2027-01-31'));

        // Antes da virada nada conta.
        $this->assertSame(0, $closing->purchasesByDestination('2026-12-01', '2026-12-31')['total']);
    }

    public function test_tela_do_fechamento_esconde_custo_e_margem_do_atendimento(): void
    {
        $this->actingAs(User::factory()->atendimento()->create());
        Livewire::test('pages::auth.finance.closing')->assertSee('Comprado por destino')->assertDontSee('Custo real por OS')->assertDontSee('Margem');

        $this->actingAs(User::factory()->gestor()->create());
        Livewire::test('pages::auth.finance.closing')->assertSee('Custo real por OS');
    }

    public function test_tela_do_saldo_anterior_lanca_e_importa(): void
    {
        $this->actingAs(User::factory()->atendimento()->create());

        Livewire::test('pages::auth.finance.opening')
            ->set('form', self::ROW)
            ->call('save')
            ->assertDispatched('toast', type: 'success')
            ->assertSee('ANT 1190')
            ->set('csvText', 'Beltrana de Teste;;;;1201;01/12/2026;350,00;;')
            ->call('readCsv')
            ->assertSee('Beltrana de Teste')
            ->call('importCsv')
            ->assertDispatched('toast', type: 'success');

        $this->assertSame(2, Receivable::query()->where('opening_balance', true)->count());
    }
}
