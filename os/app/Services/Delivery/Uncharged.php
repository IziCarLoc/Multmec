<?php

namespace App\Services\Delivery;

use App\Enums\Stage;
use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\PurchaseAllocation;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\Items\Supplies;
use App\Services\Purchases\Allocations;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * "Comprado e não cobrado": o que a oficina comprou para esta OS, ou usou nela, e que não está na cobrança.
 *  - compra com destino nesta OS sem peça cobrada correspondente (sem peça ligada, ou ligada a item recusado
 *    ou marcado "não usado");
 *  - insumo lançado pelo mecânico que ficou sem preço ou sem aceite.
 * A OS não é entregue enquanto cada linha não tiver uma decisão: cobrar, cortesia, garantia ou estoque.
 * Cortesia e garantia pedem o motivo e ficam registradas com o autor (aparecem nos relatórios).
 */
final class Uncharged
{
    public const CHARGE = 'cobrar';

    public const COURTESY = 'cortesia';

    public const WARRANTY = 'garantia';

    public const STOCK = 'estoque';

    public const DECISIONS = [
        self::CHARGE => 'Cobrar do cliente',
        self::COURTESY => 'Cortesia',
        self::WARRANTY => 'Garantia',
        self::STOCK => 'Voltou para o estoque (não foi usado)',
    ];

    /**
     * Todas as linhas desta OS: as que esperam decisão e as já resolvidas como cortesia ou garantia.
     *
     * @return Collection<int, array{key: string, type: string, id: int, description: string, quantity: string, cost_cents: ?int, source: ?string, decision: ?string, reason: ?string, pending: bool}>
     */
    public function lines(ServiceOrder $order): Collection
    {
        $items = $order->items()->where('is_supply', true)->where('not_used', false)->get()
            ->filter(fn (OrderItem $i) => ! $i->isApproved() || $i->needs_pricing || $i->price_cents === null);

        $allocations = PurchaseAllocation::query()
            ->where('destination', 'os')->where('service_order_id', $order->id)
            ->whereHas('item.invoice', fn ($q) => $q->chargeable())
            ->with(['item.invoice.supplier', 'orderItem'])->orderBy('id')->get()
            ->filter(fn (PurchaseAllocation $a) => $a->orderItem === null || ! $a->orderItem->isApproved() || $a->orderItem->not_used)
            ->reject(fn (PurchaseAllocation $a) => $a->os_item_id !== null && $items->contains('id', $a->os_item_id));

        return $allocations->map(fn (PurchaseAllocation $a) => [
            'key' => 'compra-'.$a->id,
            'type' => 'compra',
            'id' => $a->id,
            'description' => (string) $a->item->description,
            'quantity' => $a->item->quantityLabel((float) $a->quantity),
            'cost_cents' => (int) $a->cost_cents,
            'source' => 'Nota '.$a->item->invoice->number.($a->item->invoice->supplier ? ' · '.$a->item->invoice->supplier->name : '')
                .($a->orderItem ? ' · ligada a "'.$a->orderItem->description.'" ('.($a->orderItem->not_used ? 'não usada' : 'não aprovada').')' : ''),
            'decision' => $a->charge_decision,
            'reason' => $a->charge_reason,
            'pending' => $a->charge_decision === null,
        ])->values()->concat($items->map(fn (OrderItem $i) => [
            'key' => 'item-'.$i->id,
            'type' => 'item',
            'id' => $i->id,
            'description' => (string) $i->description,
            'quantity' => $i->quantityLabel(),
            'cost_cents' => $i->lineCostCents(),
            'source' => 'Insumo lançado na oficina'.($i->approval === OrderItem::REFUSED ? ' · o cliente não aprovou no adendo' : ($i->price_cents === null ? ' · sem preço' : '')),
            'decision' => $i->charge_decision,
            'reason' => $i->charge_reason,
            'pending' => $i->charge_decision === null,
        ])->values())->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function pending(ServiceOrder $order): Collection
    {
        return $this->lines($order)->where('pending', true)->values();
    }

    /**
     * Decide uma linha. Cobrar pede o preço unitário (o item entra na cobrança e no termo de retirada que o
     * cliente assina); cortesia e garantia pedem o motivo; estoque tira a compra desta OS.
     *
     * @param  array{price_cents?: mixed, reason?: ?string}  $data
     */
    public function resolve(ServiceOrder $order, string $key, string $decision, array $data, User $by): void
    {
        if (! Gate::forUser($by)->allows('atendimento')) {
            throw new DomainException('Quem decide o que cobrar é o atendimento.');
        }

        if ($order->stage !== Stage::ProntaRetirada) {
            throw new DomainException('Isso se decide com a OS "Pronta para retirada".');
        }

        if (! array_key_exists($decision, self::DECISIONS)) {
            throw new DomainException('Escolha o que fazer: cobrar, cortesia, garantia ou estoque.');
        }

        $line = $this->lines($order)->firstWhere('key', $key) ?? throw new DomainException('Esta linha já foi resolvida.');
        $reason = trim((string) ($data['reason'] ?? ''));
        $price = (int) ($data['price_cents'] ?? 0);

        if (in_array($decision, [self::COURTESY, self::WARRANTY], true) && mb_strlen($reason) < 5) {
            throw new DomainException('Escreva o motivo da '.($decision === self::COURTESY ? 'cortesia' : 'garantia').'.');
        }

        if ($decision === self::CHARGE && $price <= 0) {
            throw new DomainException('Informe o preço unitário para cobrar.');
        }

        $stamp = [
            'charge_decision' => $decision,
            'charge_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null,
            'charge_decided_by' => $by->id,
            'charge_decided_at' => now(),
        ];

        $relinked = DB::transaction(function () use ($order, $line, $decision, $price, $stamp, $by) {
            $relinked = null;

            if ($line['type'] === 'item') {
                $item = OrderItem::query()->where('service_order_id', $order->id)->findOrFail($line['id']);
                $item->update($stamp + match ($decision) {
                    self::CHARGE => ['price_cents' => $price, 'needs_pricing' => false, 'approval' => OrderItem::APPROVED],
                    self::STOCK => ['not_used' => true],
                    default => [],
                });

                if ($decision === self::CHARGE) {
                    app(Supplies::class)->rememberPrice($item);
                }
            } else {
                $allocation = PurchaseAllocation::query()->where('service_order_id', $order->id)->findOrFail($line['id']);
                $relinked = $allocation->orderItem;

                if ($decision === self::CHARGE) {
                    $quantity = max(0.01, (float) $allocation->quantity);
                    $item = OrderItem::create([
                        'service_order_id' => $order->id,
                        'kind' => OrderItem::KIND_PART,
                        'description' => mb_substr((string) $allocation->item->description, 0, 255),
                        'quantity' => $quantity,
                        'unit' => mb_strtolower((string) ($allocation->item->unit ?: 'un')),
                        'priority' => 'necessario',
                        'needs_quote' => false,
                        'supplier_id' => $allocation->item->invoice->supplier_id,
                        'cost_cents' => (int) round($allocation->cost_cents / $quantity),
                        'cost_from_invoice' => true,
                        'price_cents' => $price,
                        'approval' => OrderItem::APPROVED,
                        'created_by' => $by->id,
                        'position' => (int) $order->items()->max('position') + 1,
                    ] + $stamp);
                    $allocation->update($stamp + ['os_item_id' => $item->id]);
                } elseif ($decision === self::STOCK) {
                    $allocation->update($stamp + ['destination' => 'estoque', 'service_order_id' => null, 'os_item_id' => null]);
                } else {
                    $allocation->update($stamp);
                }
            }

            AuditLog::record($order, 'delivery.uncharged_resolved', $stamp['charge_reason'], [
                'por' => $by->id,
                'linha' => $line['key'], 'descricao' => $line['description'], 'decisao' => $decision,
                'motivo' => $stamp['charge_reason'], 'preco' => $decision === self::CHARGE ? $price : null,
                'custo' => $line['cost_cents'], 'perfil' => $by->role?->value,
            ]);

            return $relinked;
        });

        // A compra saiu da peça a que estava ligada: o custo dela volta a ser o das notas que restaram.
        if ($relinked && $decision !== self::COURTESY && $decision !== self::WARRANTY) {
            app(Allocations::class)->recalculateItemCost($relinked, $by);
        }
    }
}
