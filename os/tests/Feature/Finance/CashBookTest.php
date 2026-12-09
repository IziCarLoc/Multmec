<?php

namespace Tests\Feature\Finance;

use App\Models\CashEntry;
use App\Models\User;
use App\Services\Finance\CashBook;
use App\Services\Finance\Credit;
use App\Services\Finance\MoneyRules;
use App\Services\Finance\Payables;
use App\Services\Finance\ProviderPayments;
use App\Services\Finance\Receivables;
use App\Services\Finance\Revenue;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsFinance;
use Tests\TestCase;

/** Livro-caixa: toda baixa vira linha, desfazer a baixa tira a linha, e o avulso entra "sem vínculo". */
class CashBookTest extends TestCase
{
    use BuildsFinance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00'));
    }

    private function book(): CashBook
    {
        return app(CashBook::class);
    }

    private function entry(string $source, int $id): ?CashEntry
    {
        return CashEntry::query()->where('source_type', $source)->where('source_id', $id)->first();
    }

    public function test_baixa_de_conta_gera_saida_no_caixa_e_excluir_a_conta_tira(): void
    {
        $payable = $this->payable(['amount_cents' => 25000, 'description' => 'Pastilhas']);
        $this->assertSame(0, CashEntry::query()->count());

        app(Payables::class)->markPaid($payable, '2026-10-14', $this->financeUser());

        $entry = $this->entry(CashEntry::SOURCE_PAYABLE, $payable->id);
        $this->assertSame([CashEntry::OUT, 25000, '2026-10-14', 'pecas'], [$entry->direction, $entry->amount_cents, $entry->entry_date->toDateString(), $entry->category]);
        $this->assertStringContainsString('Auto Peças Teste', $entry->description);

        // A forma marcada no caixa fica, mesmo se a conta for gravada de novo.
        $this->book()->setMethod($entry, 'pix', $this->financeUser());
        $payable->fresh()->update(['description' => 'Pastilhas dianteiras']);
        $this->assertSame('pix', $this->entry(CashEntry::SOURCE_PAYABLE, $payable->id)->method->value);
        $this->assertSame(1, CashEntry::query()->count());

        // Reabrir (ou excluir) a conta tira a saída.
        $payable->fresh()->update(['status' => 'aberto', 'paid_on' => null]);
        $this->assertNull($this->entry(CashEntry::SOURCE_PAYABLE, $payable->id));
    }

    public function test_prestador_pago_gera_saida(): void
    {
        $payment = $this->providerPayment(['amount_cents' => 18000]);
        app(ProviderPayments::class)->markPaid($payment, '2026-10-15', $this->financeUser());

        $entry = $this->entry(CashEntry::SOURCE_PROVIDER, $payment->id);
        $this->assertSame([CashEntry::OUT, 18000, 'prestador'], [$entry->direction, $entry->amount_cents, $entry->category]);

        app(ProviderPayments::class)->delete($payment->fresh(), $this->financeUser());
        $this->assertSame(0, CashEntry::query()->count());
    }

    public function test_recebimento_gera_entrada_e_remover_o_pagamento_tira(): void
    {
        $receivable = $this->receivable(['payment_method' => 'pix']);
        $payment = app(Receivables::class)->addPayment($receivable, '2026-10-10', 30000, $this->financeUser());

        $entry = $this->entry(CashEntry::SOURCE_RECEIPT, $payment->id);
        $this->assertSame([CashEntry::IN, 30000, 'recebimento', 'pix'], [$entry->direction, $entry->amount_cents, $entry->category, $entry->method?->value]);
        $this->assertStringContainsString('Maria Cliente', $entry->description);

        app(Receivables::class)->removePayment($payment, $this->financeUser());
        $this->assertSame(0, CashEntry::query()->count());
    }

    public function test_recebimento_pela_matriz_e_quitacao_historica_nao_entram_no_caixa(): void
    {
        $matrix = $this->receivable(['received_by_matrix' => true]);
        app(Receivables::class)->addPayment($matrix, '2026-10-10', 30000, $this->financeUser());

        $historic = $this->receivable(['order_number' => '4000']);
        app(Receivables::class)->addPayment($historic, '2026-10-10', 30000, $this->financeUser())->update(['legacy_id' => 'planilha:9:pago']);

        $this->assertSame(0, CashEntry::query()->count());
    }

    public function test_recebimento_de_saldo_anterior_gera_entrada_e_fica_fora_do_faturamento(): void
    {
        $gestor = User::factory()->gestor()->create();
        $customer = $this->financeCustomer();
        $opening = app(Credit::class)->setOpeningBalance($customer, 50000, '2026-09-01', $gestor);
        $payment = app(Receivables::class)->addPayment($opening, '2026-10-12', 20000, $gestor);

        $entry = $this->entry(CashEntry::SOURCE_RECEIPT, $payment->id);
        $this->assertSame([CashEntry::IN, 20000, 'saldo_anterior'], [$entry->direction, $entry->amount_cents, $entry->category]);
        $this->assertSame(0, app(Revenue::class)->month('2026-10')['revenue'] ?? 0);
    }

    public function test_avulso_sem_vinculo_entra_no_saldo_e_so_o_gestor_apaga(): void
    {
        $desk = User::factory()->atendimento()->create();
        $gestor = User::factory()->gestor()->create();
        app(MoneyRules::class)->save(['cash_opening_date' => '2026-09-30', 'cash_opening' => '1.000'], $gestor);

        $this->assertThrows(fn () => $this->book()->addLoose(['direction' => 'saida', 'entry_date' => '2026-10-14', 'amount' => '80', 'category' => 'aporte', 'description' => 'Parafusos'], $desk), DomainException::class, 'categoria');
        $this->assertThrows(fn () => $this->book()->addLoose(['direction' => 'saida', 'entry_date' => '2026-10-20', 'amount' => '80', 'category' => 'pecas', 'description' => 'Parafusos'], $desk), DomainException::class, 'futura');
        $this->assertThrows(fn () => $this->book()->addLoose(['direction' => 'saida', 'entry_date' => '2026-10-14', 'amount' => '80', 'category' => 'pecas', 'description' => 'Parafusos'], User::factory()->mecanico()->create()), DomainException::class);

        $out = $this->book()->addLoose(['direction' => 'saida', 'entry_date' => '2026-10-14', 'amount' => '80', 'category' => 'compra_anterior', 'method' => 'dinheiro', 'description' => 'Boleto de setembro da ferragem'], $desk);
        $this->book()->addLoose(['direction' => 'entrada', 'entry_date' => '2026-10-15', 'amount' => '500', 'category' => 'aporte', 'description' => 'Aporte do Gabriel'], $desk);
        $this->assertTrue($out->isLoose());

        $balance = $this->book()->balance('2026-09-30', 100000, '2026-10-15');
        $this->assertSame([50000, 8000, 142000], [$balance['in'], $balance['out'], $balance['balance']]);
        // Um dia antes da entrada: só a saída conta.
        $this->assertSame(92000, $this->book()->balance('2026-09-30', 100000, '2026-10-14')['balance']);

        $period = $this->book()->period('2026-10-01', '2026-10-31', 'saida');
        $this->assertSame([1, 8000], [$period['entries']->count(), $period['out']]);

        $this->assertThrows(fn () => $this->book()->deleteLoose($out, $desk), DomainException::class, 'gestor');
        $this->book()->deleteLoose($out, $gestor);
        $this->assertSame(1, CashEntry::query()->count());
    }

    public function test_linha_com_origem_nao_se_apaga_pelo_caixa_e_refazer_nao_duplica(): void
    {
        $payable = $this->payable();
        app(Payables::class)->markPaid($payable, '2026-10-14', $this->financeUser());
        $entry = $this->entry(CashEntry::SOURCE_PAYABLE, $payable->id);

        $this->assertThrows(fn () => $this->book()->deleteLoose($entry, User::factory()->gestor()->create()), DomainException::class, 'baixa');

        $this->book()->rebuild();
        $this->book()->rebuild();
        $this->assertSame(1, CashEntry::query()->count());

        // Linha perdida (dado antigo): refazer recria.
        CashEntry::query()->delete();
        $this->book()->rebuild();
        $this->assertSame(1, CashEntry::query()->count());
    }

    public function test_tela_do_caixa_lanca_avulso_e_mecanico_nao_entra(): void
    {
        $payable = $this->payable(['description' => 'Pastilhas']);
        app(Payables::class)->markPaid($payable, '2026-10-14', $this->financeUser());

        Livewire::actingAs($this->financeUser())->test('pages::auth.finance.cash')
            ->assertSee('Auto Peças Teste')
            ->assertSee('falta o saldo inicial')
            ->call('add', 'saida')
            ->set('form.amount', '35,50')
            ->set('form.description', 'Estopa no mercado')
            ->call('save')
            ->assertHasErrors('form')
            ->set('form.category', 'outros')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Estopa no mercado')
            ->assertSee('sem vínculo');

        $this->assertSame(3550, CashEntry::query()->whereNull('source_type')->value('amount_cents'));

        $this->actingAs(User::factory()->mecanico()->create())->get('/financeiro/caixa')->assertForbidden();
    }
}
