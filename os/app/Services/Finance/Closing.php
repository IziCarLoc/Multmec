<?php

namespace App\Services\Finance;

use App\Enums\Stage;
use App\Models\BankSlip;
use App\Models\CashEntry;
use App\Models\OrderItem;
use App\Models\Payable;
use App\Models\PurchaseAllocation;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\Receivable;
use App\Models\ServiceOrder;
use App\Services\Delivery\Uncharged;
use App\Support\Settings;
use Illuminate\Support\Collection;

/**
 * Relatórios que fecham a conta (compra → OS → recebimento → nota emitida), por mês. Só contam a partir da data
 * de virada (Ajustes `cutover_date`): o que é anterior fica de fora. Tudo lido em lote, sem consulta por OS.
 * O custo real e a margem por OS são só do gestor (a tela pergunta antes de chamar `orders()`).
 */
final class Closing
{
    /** Data de virada (AAAA-MM-DD) ou nulo se ainda não foi definida. */
    public static function cutover(): ?string
    {
        $date = Settings::get('cutover_date');

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /** O período pedido, cortado na data de virada. @return array{0: string, 1: string} */
    public function clamp(string $from, string $to): array
    {
        $cutover = self::cutover();

        return [$cutover !== null && $cutover > $from ? $cutover : $from, $to];
    }

    /**
     * Comprado no período (notas ativas de compra, pela data de emissão), por destino. "Sem destino" é o que ainda
     * falta apontar.
     *
     * @return array{total: int, rows: list<array{key: string, label: string, cents: int}>}
     */
    public function purchasesByDestination(string $from, string $to): array
    {
        [$from, $to] = $this->clamp($from, $to);
        $invoices = PurchaseInvoice::query()->chargeable()->whereBetween('issue_date', [$from, $to])->pluck('id');
        $items = PurchaseInvoiceItem::query()->whereIn('purchase_invoice_id', $invoices)->get(['id', 'cost_cents']);
        $allocated = PurchaseAllocation::query()->whereIn('purchase_invoice_item_id', $items->pluck('id'))->get(['destination', 'cost_cents'])->groupBy('destination');
        $rows = [];
        $sum = 0;

        foreach (PurchaseAllocation::DESTINATIONS as $key => $label) {
            $cents = (int) ($allocated[$key] ?? collect())->sum('cost_cents');
            $sum += $cents;
            $rows[] = ['key' => $key, 'label' => $label, 'cents' => $cents];
        }

        $total = (int) $items->sum('cost_cents');
        $rows[] = ['key' => 'sem_destino', 'label' => 'Sem destino', 'cents' => max(0, $total - $sum)];

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * "Comprado e não cobrado" resolvido como cortesia ou garantia no período (pela data da decisão), pelo custo.
     *
     * @return array{cents: int, rows: list<array{order: ?ServiceOrder, description: string, decision: string, reason: ?string, cents: int}>}
     */
    public function courtesies(string $from, string $to): array
    {
        [$from, $to] = $this->clamp($from, $to);
        $decisions = [Uncharged::COURTESY, Uncharged::WARRANTY];
        $between = [$from.' 00:00:00', $to.' 23:59:59'];
        $rows = [];

        foreach (PurchaseAllocation::query()->with(['serviceOrder', 'item:id,description'])->whereIn('charge_decision', $decisions)->whereBetween('charge_decided_at', $between)->get() as $allocation) {
            $rows[] = ['order' => $allocation->serviceOrder, 'description' => (string) $allocation->item?->description, 'decision' => $allocation->charge_decision, 'reason' => $allocation->charge_reason, 'cents' => (int) $allocation->cost_cents];
        }

        foreach (OrderItem::query()->with(['serviceOrder', 'supplyItem:id,cost_cents'])->whereIn('charge_decision', $decisions)->whereBetween('charge_decided_at', $between)->get() as $item) {
            $rows[] = ['order' => $item->serviceOrder, 'description' => $item->description, 'decision' => $item->charge_decision, 'reason' => $item->charge_reason, 'cents' => $this->supplyCost($item)];
        }

        return ['cents' => (int) array_sum(array_column($rows, 'cents')), 'rows' => $rows];
    }

    /**
     * Contas de peça pagas no período sem nota ligada: conta sem categoria de despesa (boleto de fornecedor) que não
     * tem boleto da conferência ligado a nota. Compra anterior à virada (pela emissão) fica de fora.
     *
     * @return array{cents: int, rows: Collection<int, Payable>}
     */
    public function paidWithoutInvoice(string $from, string $to): array
    {
        [$from, $to] = $this->clamp($from, $to);
        $cutover = self::cutover();
        $linked = BankSlip::query()->whereNotNull('payable_id')->whereHas('links')->pluck('payable_id');
        $rows = Payable::query()->with('supplier:id,name')->paid()->whereBetween('paid_on', [$from, $to])->whereNull('category')
            ->whereNotIn('id', $linked)
            ->when($cutover, fn ($q) => $q->where(fn ($w) => $w->whereNull('issue_date')->orWhere('issue_date', '>=', $cutover)))
            ->orderBy('paid_on')->limit(500)->get();

        return ['cents' => (int) $rows->sum('amount_cents'), 'rows' => $rows];
    }

    /**
     * OS entregues no período sem nota emitida registrada (saldo anterior não é OS e não entra).
     *
     * @return Collection<int, ServiceOrder>
     */
    public function deliveredWithoutInvoice(string $from, string $to)
    {
        [$from, $to] = $this->clamp($from, $to);

        return ServiceOrder::query()->with(['customer:id,name', 'vehicle'])->where('stage', Stage::Entregue->value)
            ->whereBetween('delivered_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->where(fn ($q) => $q->whereNull('invoice_status')->orWhere('invoice_status', '!=', 'emitida')
                ->orWhere(fn ($w) => $w->whereNull('invoice_service_number')->whereNull('invoice_parts_number')))
            ->orderBy('delivered_at')->limit(500)->get();
    }

    /**
     * Recebido de clientes no período (livro-caixa) e o que falta receber hoje (sem matriz).
     *
     * @return array{received: int, received_opening: int, open: int, open_opening: int}
     */
    public function receivedVsOpen(string $from, string $to): array
    {
        [$from, $to] = $this->clamp($from, $to);
        $in = CashEntry::query()->where('direction', CashEntry::IN)->whereBetween('entry_date', [$from, $to])
            ->whereIn('category', ['recebimento', 'saldo_anterior'])->get(['category', 'amount_cents'])->groupBy('category');
        $open = Receivable::query()->open()->counted()->get(['total_cents', 'paid_cents', 'opening_balance']);
        $balance = fn ($rows) => (int) $rows->sum(fn (Receivable $r) => $r->total_cents - $r->paid_cents);

        return [
            'received' => (int) ($in['recebimento'] ?? collect())->sum('amount_cents'),
            'received_opening' => (int) ($in['saldo_anterior'] ?? collect())->sum('amount_cents'),
            'open' => $balance($open->where('opening_balance', false)),
            'open_opening' => $balance($open->where('opening_balance', true)),
        ];
    }

    /**
     * Por OS entregue no período: custo real (compras apontadas para ela + insumos do catálogo pelo custo de
     * referência), valor cobrado e margem. SÓ O GESTOR.
     *
     * @return list<array{order: ServiceOrder, cost: int, purchases: int, supplies: int, charged: int, margin: int, invoiced: bool}>
     */
    public function orders(string $from, string $to): array
    {
        [$from, $to] = $this->clamp($from, $to);
        $orders = ServiceOrder::query()->with(['customer:id,name', 'vehicle'])->where('stage', Stage::Entregue->value)
            ->whereBetween('delivered_at', [$from.' 00:00:00', $to.' 23:59:59'])->orderBy('delivered_at')->limit(500)->get();
        $ids = $orders->pluck('id');
        $purchases = PurchaseAllocation::query()->where('destination', 'os')->whereIn('service_order_id', $ids)
            ->whereHas('item.invoice', fn ($q) => $q->where('status', PurchaseInvoice::ACTIVE))
            ->get(['service_order_id', 'cost_cents'])->groupBy('service_order_id');
        $items = OrderItem::query()->with('supplyItem:id,cost_cents')->whereIn('service_order_id', $ids)->where('not_used', false)->get()->groupBy('service_order_id');
        $rows = [];

        foreach ($orders as $order) {
            $own = $items[$order->id] ?? collect();
            $bought = (int) ($purchases[$order->id] ?? collect())->sum('cost_cents');
            $supplies = (int) $own->where('is_supply', true)->sum(fn (OrderItem $i) => $this->supplyCost($i));
            $charged = (int) $own->filter(fn (OrderItem $i) => $i->isApproved())->sum(fn (OrderItem $i) => (int) $i->lineTotalCents());
            $rows[] = [
                'order' => $order, 'purchases' => $bought, 'supplies' => $supplies, 'cost' => $bought + $supplies, 'charged' => $charged,
                'margin' => $charged - $bought - $supplies,
                'invoiced' => $order->invoice_status === 'emitida' && ($order->invoice_service_number || $order->invoice_parts_number),
            ];
        }

        return $rows;
    }

    /** Custo do insumo: o custo de referência do catálogo × quantidade (ou o custo que o atendimento digitou). */
    private function supplyCost(OrderItem $item): int
    {
        $unit = $item->cost_cents ?? $item->supplyItem?->cost_cents;

        return $unit === null ? 0 : (int) round($unit * (float) $item->quantity);
    }
}
