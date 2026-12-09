<?php

namespace App\Services\Items;

use App\Enums\MediaKind;
use App\Enums\PartOrigin;
use App\Enums\Stage;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Media;
use App\Models\OrderItem;
use App\Models\PurchaseAllocation;
use App\Models\PurchaseInvoice;
use App\Models\ServiceOrder;
use App\Models\SupplyItem;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Media\MediaStore;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Insumos: o catálogo (Ajustes, só o gestor) e o lançamento rápido na execução ("Usei mais alguma coisa").
 * O mecânico escolhe da lista e informa a quantidade; o preço vem do catálogo e ele nunca vê. Item fora da
 * lista entra com texto (e foto opcional) e fica "a precificar" para o atendimento. O item lançado é um item
 * novo da OS: segue a regra do adendo como qualquer outro.
 */
final class Supplies
{
    /** Itens que vêm prontos, sem preço: a tabela de preços é da oficina (ficam "revisar"). [descrição, unidade] */
    private const DEFAULTS = [
        ['Óleo de motor 5W30', 'L'],
        ['Óleo de motor 5W40', 'L'],
        ['Óleo de motor 15W40', 'L'],
        ['Óleo de motor 10W40', 'L'],
        ['Óleo de motor 0W20', 'L'],
        ['Óleo de câmbio', 'L'],
        ['Óleo de direção', 'L'],
        ['Aditivo de radiador', 'L'],
        ['Fluido de freio DOT 4', 'un'],
        ['Lâmpada H7', 'un'],
        ['Lâmpada H4', 'un'],
        ['Lâmpada pingo', 'un'],
        ['Mangueira', 'm'],
        ['Sensor', 'un'],
        ['Conector', 'un'],
        ['Abraçadeira metálica', 'un'],
        ['Parafuso especial', 'un'],
    ];

    /** Onde se lança insumo: com o serviço aprovado, em execução e na conferência (a pergunta "usou algo além?"). */
    public const STAGES = [...Execution::STAGES, Stage::EmConferencia];

    public function __construct(private readonly MediaStore $store) {}

    /** Limite pré-aprovado desta OS: o que o cliente aceitou no orçamento (0 = sem limite). */
    public function limit(ServiceOrder $order): int
    {
        $budget = $order->budgets()->where('kind', Budget::KIND_BUDGET)->where('status', Budget::STATUS_APPROVED)->reorder('number', 'desc')->first();

        return (int) ($budget?->snapshot['miudos']['limite'] ?? 0);
    }

    /**
     * Refaz quem cabe no limite: os insumos com preço, na ordem em que foram lançados, até completar o valor
     * aprovado. O que cabe já fica aprovado (sem adendo); o que passa, ou está sem preço, segue o adendo normal.
     */
    public function rebalance(ServiceOrder $order): void
    {
        $left = $this->limit($order);

        foreach ($order->items()->where('is_supply', true)->whereNull('budget_id')->orderBy('id')->get() as $item) {
            $total = $item->lineTotalCents();
            $fits = $total !== null && ! $item->needs_pricing && $total <= $left;

            if ($fits) {
                $left -= $total;
            }

            if ($item->within_supplies_limit !== $fits) {
                $item->update(['within_supplies_limit' => $fits, 'approval' => $fits ? OrderItem::APPROVED : null]);
                AuditLog::record($order, $fits ? 'supply.within_limit' : 'supply.over_limit', null, ['item' => $item->id, 'descricao' => $item->description]);
            }
        }
    }

    /** Quanto do limite já foi usado pelos insumos que couberam nele. */
    public function used(ServiceOrder $order): int
    {
        return (int) $order->items()->where('within_supplies_limit', true)->get()->sum(fn (OrderItem $item) => (int) $item->lineTotalCents());
    }

    public static function seedDefaults(): void
    {
        if (SupplyItem::query()->exists()) {
            return;
        }

        foreach (self::DEFAULTS as [$description, $unit]) {
            SupplyItem::create(['description' => $description, 'unit' => $unit, 'needs_review' => true]);
        }
    }

    /**
     * Lista para o mecânico escolher: só o que está ativo, os mais usados primeiro. Sem preço nem custo.
     *
     * @return Collection<int, array{id: int, description: string, unit: string}>
     */
    public function picker(?string $search = null, int $limit = 30): Collection
    {
        self::seedDefaults();
        $search = trim((string) $search);

        return SupplyItem::query()
            ->where('active', true)
            ->when($search !== '', fn ($query) => $query->where('description', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%'))
            ->orderByDesc('uses')
            ->orderBy('description')
            ->limit($limit)
            ->get(['id', 'description', 'unit'])
            ->map(fn (SupplyItem $item) => ['id' => $item->id, 'description' => $item->description, 'unit' => $item->unit]);
    }

    /** Insumos lançados na execução desta OS (para a tela mostrar e deixar desfazer o que ainda não foi ao cliente). */
    public function launched(ServiceOrder $order): Collection
    {
        return $order->items()->with(['mechanic', 'media'])->where('is_supply', true)->get();
    }

    /** O mecânico (ou o atendimento) lança um item do catálogo na OS: um toque, quantidade, pronto. */
    public function use(ServiceOrder $order, SupplyItem $supply, mixed $quantity, User $by): OrderItem
    {
        $this->assertCanLaunch($order, $by);

        if (! $supply->active) {
            throw new DomainException('"'.$supply->description.'" está desligado no catálogo.');
        }

        $quantity = $this->quantity($quantity);

        return DB::transaction(function () use ($order, $supply, $quantity, $by) {
            $item = $this->create($order, $by, [
                'description' => $supply->description,
                'quantity' => $quantity,
                'unit' => $supply->unit,
                'supply_item_id' => $supply->id,
                'price_cents' => $supply->price_cents,
                'cost_cents' => $supply->cost_cents,
                'needs_pricing' => $supply->price_cents === null,
            ]);
            $supply->increment('uses');
            $this->rebalance($order);

            return $item->refresh();
        });
    }

    /** Item que não está na lista: texto livre; fica para o atendimento pôr o preço. A foto é opcional (attachPhoto). */
    public function offList(ServiceOrder $order, mixed $description, mixed $quantity, User $by): OrderItem
    {
        $this->assertCanLaunch($order, $by);
        $description = $this->description($description);
        $quantity = $this->quantity($quantity);

        return DB::transaction(fn () => $this->create($order, $by, ['description' => $description, 'quantity' => $quantity, 'needs_pricing' => true]));
    }

    /** Foto do insumo lançado (ajuda o atendimento a saber o que é). */
    public function attachPhoto(OrderItem $item, UploadedFile $file, ?string $hash, ?int $takenAt, User $by): Media
    {
        $this->assertCanLaunch($item->serviceOrder, $by);

        if (! $item->is_supply) {
            throw new DomainException('Esta foto é para insumo lançado na execução.');
        }

        return $this->store->storePhoto($item->serviceOrder, MediaKind::Geral, $file, $hash, $takenAt, $by, ['os_item_id' => $item->id, 'caption' => $item->description]);
    }

    /** Tira o insumo lançado por engano (enquanto não foi ao cliente num adendo). */
    public function remove(OrderItem $item, User $by): void
    {
        $order = $item->serviceOrder;
        $this->assertCanLaunch($order, $by);

        if (! $item->is_supply || $item->isFrozen()) {
            throw new DomainException('Este item já foi para o cliente e não sai mais por aqui.');
        }

        AuditLog::record($order, 'supply.removed', null, ['item' => $item->id, 'descricao' => $item->description]);
        $item->delete();
        $this->rebalance($order);
    }

    /** @param array<string, mixed> $values */
    private function create(ServiceOrder $order, User $by, array $values): OrderItem
    {
        $item = OrderItem::create($values + [
            'service_order_id' => $order->id,
            'kind' => OrderItem::KIND_PART,
            'priority' => 'necessario',
            'origin' => PartOrigin::Estoque,
            'needs_quote' => false,
            'requires_photos' => false,
            'is_supply' => true,
            'mechanic_id' => $by->isMecanico() ? $by->id : null,
            'created_by' => $by->id,
            'position' => (int) $order->items()->max('position') + 1,
        ]);

        AuditLog::record($order, 'supply.used', null, ['item' => $item->id, 'descricao' => $item->description, 'quantidade' => (float) $item->quantity, 'fora_da_lista' => $item->supply_item_id === null]);

        return $item;
    }

    // ---- Catálogo (Ajustes, só o gestor) ----

    /** @return Collection<int, SupplyItem> */
    public function catalog(): Collection
    {
        self::seedDefaults();

        return SupplyItem::query()->orderByDesc('active')->orderBy('description')->get();
    }

    /**
     * Saldo de cada item do catálogo: entra pela compra com destino "estoque" apontada para o item, sai pelo
     * lançamento na OS (o que não foi usado e OS cancelada não contam). Sem inventário: saldo negativo é
     * permitido e indica compra que não foi lançada. Só traz item com algum movimento.
     *
     * @return array<int, float> id do item => saldo
     */
    public function stock(): array
    {
        $in = PurchaseAllocation::query()->where('destination', 'estoque')->whereNotNull('supply_item_id')
            ->whereHas('item.invoice', fn ($q) => $q->where('status', PurchaseInvoice::ACTIVE))
            ->get(['supply_item_id', 'quantity'])->groupBy('supply_item_id')->map(fn ($rows) => (float) $rows->sum('quantity'));
        $out = OrderItem::query()->whereNotNull('supply_item_id')->where('not_used', false)
            ->whereHas('serviceOrder', fn ($q) => $q->where('stage', '!=', Stage::Cancelada->value))
            ->get(['supply_item_id', 'quantity'])->groupBy('supply_item_id')->map(fn ($rows) => (float) $rows->sum(fn ($r) => (float) $r->quantity));
        $stock = [];

        foreach ($in->keys()->merge($out->keys())->unique() as $id) {
            $stock[(int) $id] = round(($in[$id] ?? 0.0) - ($out[$id] ?? 0.0), 2);
        }

        return $stock;
    }

    /** @param array{description?: mixed, unit?: mixed, price_cents?: ?int, cost_cents?: ?int} $data */
    public function save(?SupplyItem $item, array $data, User $by): SupplyItem
    {
        $this->assertGestor($by);
        $description = $this->description($data['description'] ?? '');
        $unit = mb_substr(trim((string) ($data['unit'] ?? '')), 0, 12) ?: 'un';

        if (SupplyItem::query()->where('description', $description)->when($item, fn ($query) => $query->whereKeyNot($item->id))->exists()) {
            throw new DomainException('Já existe "'.$description.'" no catálogo.');
        }

        $values = [
            'description' => $description,
            'unit' => $unit,
            'price_cents' => $this->cents($data['price_cents'] ?? null),
            'cost_cents' => $this->cents($data['cost_cents'] ?? null),
        ];
        $new = $item === null;
        $item ??= new SupplyItem;
        $item->fill($values + ['needs_review' => false])->save();
        AuditLog::record($item, $new ? 'supply.added' : 'supply.updated', null, ['item' => $description]);

        return $item;
    }

    /**
     * O atendimento pôs o preço num insumo da OS e o catálogo ainda não tinha preço: o catálogo guarda esse valor
     * para as próximas OS (o gestor pode mudar em Ajustes > Insumos). Preço que já existe no catálogo não muda aqui.
     */
    public function rememberPrice(OrderItem $item): void
    {
        if (! $item->is_supply || $item->supply_item_id === null || $item->price_cents === null) {
            return;
        }

        $supply = SupplyItem::query()->whereKey($item->supply_item_id)->whereNull('price_cents')->first();

        if ($supply !== null) {
            $supply->update(['price_cents' => (int) $item->price_cents, 'needs_review' => false]);
            AuditLog::record($supply, 'supply.priced_from_order', null, ['item' => $supply->description, 'os' => $item->service_order_id, 'preco' => (int) $item->price_cents]);
        }
    }

    public function toggle(SupplyItem $item, User $by): SupplyItem
    {
        $this->assertGestor($by);
        $item->update(['active' => ! $item->active]);
        AuditLog::record($item, $item->active ? 'supply.enabled' : 'supply.disabled', null, ['item' => $item->description]);

        return $item;
    }

    private function cents(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : max(0, (int) $value);
    }

    private function description(mixed $value): string
    {
        $text = trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');

        if (mb_strlen($text) < 2) {
            throw new DomainException('Escreva o que é.');
        }

        return mb_substr($text, 0, 160);
    }

    private function quantity(mixed $value): float
    {
        $number = (float) str_replace(',', '.', (string) $value);

        if ($number < 0.01 || $number > 9999) {
            throw new DomainException('Quantidade fora do normal.');
        }

        return round($number, 2);
    }

    private function assertCanLaunch(ServiceOrder $order, User $by): void
    {
        if (! Gate::forUser($by)->any(['oficina', 'atendimento'])) {
            throw new DomainException('Sem permissão para lançar insumos.');
        }

        if (! in_array($order->stage, self::STAGES, true)) {
            throw new DomainException('Insumo usado se lança com o serviço aprovado, em execução ou na conferência.');
        }
    }

    private function assertGestor(User $by): void
    {
        if (! Gate::forUser($by)->allows('gestor')) {
            throw new DomainException('Só o gestor muda o catálogo de insumos.');
        }
    }
}
