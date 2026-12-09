<?php

namespace App\Services\Finance;

use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\CashEntry;
use App\Models\Payable;
use App\Models\ProviderPayment;
use App\Models\ReceivablePayment;
use App\Models\Unit;
use App\Models\User;
use App\Services\Import\SpreadsheetImport;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Livro-caixa. As linhas com origem são um espelho das baixas: toda vez que um recebimento, uma conta ou um
 * pagamento de prestador é gravado ou apagado (por qualquer tela), a linha dele é refeita aqui (`sync*`,
 * chamados pelos eventos dos modelos em AppServiceProvider). Desfazer a baixa apaga a linha. O que a pessoa
 * escolheu na linha (forma de pagamento e observação) é preservado.
 *
 * Não entra no caixa: recebimento pela matriz, quitação histórica da importação da planilha e boleto que outra
 * empresa do grupo pagou do bolso dela.
 */
final class CashBook
{
    public function syncReceipt(ReceivablePayment $payment): void
    {
        $receivable = $payment->exists ? $payment->receivable : null;
        $historic = str_starts_with((string) $payment->legacy_id, SpreadsheetImport::PREFIX);

        if (! $receivable || $historic || $receivable->received_by_matrix || $payment->amount_cents <= 0) {
            $this->forget(CashEntry::SOURCE_RECEIPT, $payment->getKey());

            return;
        }

        $receivable->loadMissing('customer');
        $this->put(CashEntry::SOURCE_RECEIPT, $payment->id, [
            'entry_date' => $payment->paid_on->toDateString(),
            'direction' => CashEntry::IN,
            'amount_cents' => $payment->amount_cents,
            'category' => $receivable->opening_balance ? 'saldo_anterior' : 'recebimento',
            'description' => mb_substr(trim(($receivable->customer?->name ?? 'Cliente').($receivable->order_number ? ' · OS '.$receivable->order_number : '').($receivable->plate ? ' · '.$receivable->plate : '')), 0, 255),
            'created_by' => $payment->created_by,
        ], $receivable->payment_method instanceof PaymentMethod ? $receivable->payment_method->value : ($receivable->payment_method ?: null));
    }

    public function syncPayable(Payable $payable): void
    {
        $slip = $payable->exists ? $payable->bankSlip()->first() : null;
        $byOtherCompany = $slip && filled($slip->paid_by_party) && $slip->paid_by_party !== 'oficina';

        if (! $payable->exists || ! $payable->isPaid() || ! $payable->paid_on || $byOtherCompany) {
            $this->forget(CashEntry::SOURCE_PAYABLE, $payable->getKey());

            return;
        }

        $payable->loadMissing('supplier');
        $this->put(CashEntry::SOURCE_PAYABLE, $payable->id, [
            'entry_date' => $payable->paid_on->toDateString(),
            'direction' => CashEntry::OUT,
            // Boleto da conferência de compras: vale o valor realmente pago (juros, multa, desconto).
            'amount_cents' => (int) ($slip?->paid_cents ?: $payable->amount_cents),
            // Boleto de compra anterior à virada (pela emissão): categoria própria, para não parecer "pago sem nota".
            'category' => $payable->category?->value ?? ($payable->issue_date && Closing::cutover() && $payable->issue_date->toDateString() < Closing::cutover() ? 'compra_anterior' : 'pecas'),
            'description' => mb_substr(trim(($payable->supplier?->name ?? 'Conta').($payable->document_number ? ' · doc. '.$payable->document_number : '').($payable->description ? ' · '.$payable->description : '')), 0, 255),
            'created_by' => $payable->paid_by,
        ]);
    }

    public function syncProvider(ProviderPayment $payment): void
    {
        if (! $payment->exists || ! $payment->isPaid() || ! $payment->paid_on) {
            $this->forget(CashEntry::SOURCE_PROVIDER, $payment->getKey());

            return;
        }

        $payment->loadMissing('supplier');
        $this->put(CashEntry::SOURCE_PROVIDER, $payment->id, [
            'entry_date' => $payment->paid_on->toDateString(),
            'direction' => CashEntry::OUT,
            'amount_cents' => $payment->amount_cents,
            'category' => 'prestador',
            'description' => mb_substr(trim(($payment->supplier?->name ?? 'Prestador').($payment->order_number ? ' · OS '.$payment->order_number : '').($payment->description ? ' · '.$payment->description : '')), 0, 255),
            'created_by' => $payment->paid_by,
        ]);
    }

    /** Refaz todas as linhas com origem a partir das baixas (as avulsas não mudam). Pode rodar de novo. */
    public function rebuild(): void
    {
        ReceivablePayment::query()->with('receivable.customer')->chunkById(500, fn ($rows) => $rows->each(fn ($row) => $this->syncReceipt($row)));
        Payable::query()->paid()->with('supplier')->chunkById(500, fn ($rows) => $rows->each(fn ($row) => $this->syncPayable($row)));
        ProviderPayment::query()->paid()->with('supplier')->chunkById(500, fn ($rows) => $rows->each(fn ($row) => $this->syncProvider($row)));
    }

    /**
     * Lançamento avulso ("sem vínculo"): dinheiro que entrou ou saiu sem conta lançada no sistema.
     *
     * @param  array{entry_date?: ?string, direction?: ?string, amount?: mixed, category?: ?string, method?: ?string, description?: ?string}  $data
     */
    public function addLoose(array $data, User $by): CashEntry
    {
        $this->assertDesk($by);
        $direction = (string) ($data['direction'] ?? '');

        if (! in_array($direction, [CashEntry::IN, CashEntry::OUT], true)) {
            throw new DomainException('Diga se o dinheiro entrou ou saiu.');
        }

        $date = FinanceInput::date((string) ($data['entry_date'] ?? ''), 'Informe a data do lançamento.');

        if ($date > CarbonImmutable::today()->toDateString()) {
            throw new DomainException('O caixa só registra o que já aconteceu: a data não pode ser futura.');
        }

        $amount = FinanceInput::cents($data['amount'] ?? null, 'o valor');

        if ($amount <= 0) {
            throw new DomainException('Informe o valor.');
        }

        $category = (string) ($data['category'] ?? '');

        if (! array_key_exists($category, CashEntry::categoriesFor($direction))) {
            throw new DomainException('Escolha a categoria.');
        }

        $description = trim((string) ($data['description'] ?? ''));

        if (mb_strlen($description) < 3) {
            throw new DomainException('Descreva o lançamento (o que foi e para quem).');
        }

        $entry = CashEntry::create([
            'unit_id' => Unit::default()?->id,
            'entry_date' => $date,
            'direction' => $direction,
            'amount_cents' => $amount,
            'category' => $category,
            'method' => PaymentMethod::tryFrom((string) ($data['method'] ?? ''))?->value,
            'description' => mb_substr($description, 0, 255),
            'created_by' => $by->id,
        ]);
        AuditLog::record($entry, 'cash.loose_added', null, ['data' => $date, 'sentido' => $direction, 'valor' => $amount, 'categoria' => $category]);

        return $entry;
    }

    /** Forma de pagamento de qualquer linha (a baixa das contas não pergunta; marca-se aqui). */
    public function setMethod(CashEntry $entry, ?string $method, User $by): CashEntry
    {
        $this->assertDesk($by);
        $entry->update(['method' => PaymentMethod::tryFrom((string) $method)?->value]);

        return $entry;
    }

    /** Só o avulso se apaga aqui (e só o gestor); linha com origem some quando a baixa é desfeita. */
    public function deleteLoose(CashEntry $entry, User $by): void
    {
        if (! $entry->isLoose()) {
            throw new DomainException('Esta linha vem de uma baixa: desfaça o pagamento ou o recebimento na tela dele.');
        }

        if (! $by->isGestor()) {
            throw new DomainException('Apagar lançamento do caixa é do gestor.');
        }

        AuditLog::record($entry, 'cash.loose_deleted', null, ['data' => $entry->entry_date->toDateString(), 'sentido' => $entry->direction, 'valor' => $entry->amount_cents, 'descricao' => $entry->description]);
        $entry->delete();
    }

    /**
     * Movimento de um período, do mais novo para o mais velho, com os totais.
     *
     * @return array{entries: Collection<int, CashEntry>, in: int, out: int}
     */
    public function period(string $from, string $to, ?string $direction = null, ?string $category = null): array
    {
        $entries = CashEntry::query()->whereBetween('entry_date', [$from, $to])
            ->when(in_array($direction, [CashEntry::IN, CashEntry::OUT], true), fn ($q) => $q->where('direction', $direction))
            ->when(filled($category), fn ($q) => $q->where('category', $category))
            ->with('creator:id,name,short_name')->orderByDesc('entry_date')->orderByDesc('id')->limit(1000)->get();

        return [
            'entries' => $entries,
            'in' => (int) $entries->where('direction', CashEntry::IN)->sum('amount_cents'),
            'out' => (int) $entries->where('direction', CashEntry::OUT)->sum('amount_cents'),
        ];
    }

    /**
     * Saldo do caixa no fim de um dia: saldo inicial (Ajustes da Meta: valor num dia) mais as entradas e menos
     * as saídas depois daquele dia. Sem saldo inicial informado, não há saldo (nunca supor).
     *
     * @return array{configured: bool, balance: ?int, in: int, out: int, since: ?string}
     */
    public function balance(?string $openingDate, ?int $openingCents, string $until): array
    {
        if ($openingDate === null) {
            return ['configured' => false, 'balance' => null, 'in' => 0, 'out' => 0, 'since' => null];
        }

        $sums = CashEntry::query()->where('entry_date', '>', $openingDate)->where('entry_date', '<=', $until)
            ->selectRaw('direction, COALESCE(SUM(amount_cents), 0) AS total')->groupBy('direction')->pluck('total', 'direction');
        $in = (int) ($sums[CashEntry::IN] ?? 0);
        $out = (int) ($sums[CashEntry::OUT] ?? 0);

        return ['configured' => true, 'balance' => ($openingCents ?? 0) + $in - $out, 'in' => $in, 'out' => $out, 'since' => $openingDate];
    }

    /** Cria ou atualiza a linha de uma origem, guardando a forma e a observação que alguém já marcou. */
    private function put(string $source, int $id, array $values, ?string $defaultMethod = null): void
    {
        $entry = CashEntry::query()->firstOrNew(['source_type' => $source, 'source_id' => $id]);
        $entry->fill($values);
        $entry->unit_id ??= Unit::default()?->id;
        $entry->method ??= $defaultMethod;
        $entry->save();
    }

    private function forget(string $source, mixed $id): void
    {
        if ($id !== null) {
            CashEntry::query()->where('source_type', $source)->where('source_id', $id)->delete();
        }
    }

    private function assertDesk(User $by): void
    {
        if (! Gate::forUser($by)->allows('atendimento')) {
            throw new DomainException('O caixa é com o atendimento e o gestor.');
        }
    }
}
