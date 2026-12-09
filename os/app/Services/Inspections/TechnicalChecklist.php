<?php

namespace App\Services\Inspections;

use App\Enums\Stage;
use App\Models\ChecklistItem;
use App\Models\Media;
use App\Models\OrderChecklistItem;
use App\Models\ServiceOrder;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Vistoria de entrada, parte B (mecânico): os itens técnicos, um toque por item, cada um com as respostas do
 * seu tipo. Troca, defeito e abaixo do mínimo pedem foto; lâmpada com defeito pede dizer qual. O mecânico
 * pode acrescentar um ponto que observou (`addExtra`). A lista é copiada de Ajustes para a OS
 * na primeira vez que alguém abre a parte B (mudar Ajustes depois não muda OS antigas).
 */
final class TechnicalChecklist
{
    /**
     * Lista padrão: bloco, item, tipo de resposta (OrderChecklistItem::TYPES), pede dizer qual quando há defeito.
     * Cada item é um toque; o que mede de verdade (nível e umidade) não entra no "o resto está em ordem".
     */
    public const DEFAULTS = [
        ['Elétrica', 'Lâmpadas (faróis, lanternas, freio, setas, ré e placa)', 'funcao', true],
        ['Elétrica', 'Buzina', 'funcao', false],
        ['Elétrica', 'Palhetas do limpador', 'estado', false],
        ['Elétrica', 'Bateria (teste de carga)', 'estado', false],
        ['Elétrica', 'Terminais e cabos da bateria (aperto e oxidação)', 'condicao', false],
        ['Motor', 'Óleo do motor (nível)', 'nivel', false],
        ['Motor', 'Líquido de arrefecimento (nível)', 'nivel', false],
        ['Motor', 'Fluido de freio (nível)', 'nivel', false],
        ['Motor', 'Fluido de freio (umidade, com o medidor)', 'umidade', false],
        ['Motor', 'Fluido da direção hidráulica (nível)', 'nivel', false],
        ['Motor', 'Água do limpador (nível)', 'nivel', false],
        ['Motor', 'Filtro de ar', 'estado', false],
        ['Motor', 'Correias', 'estado', false],
        ['Motor', 'Mangueiras do arrefecimento', 'estado', false],
        ['Motor', 'Vazamentos (óleo, água ou fluido)', 'vazamento', false],
        ['Freios e pneus', 'Pastilhas e discos (o que dá para ver pela roda)', 'estado', false],
        ['Freios e pneus', 'Pneus (desgaste até o TWI, bolhas e cortes)', 'estado', false],
        ['Suspensão', 'Dianteira direita', 'condicao', false],
        ['Suspensão', 'Dianteira esquerda', 'condicao', false],
        ['Suspensão', 'Traseira direita', 'condicao', false],
        ['Suspensão', 'Traseira esquerda', 'condicao', false],
    ];

    /** Nome antigo (lista de out/2026) => nome novo, para a lista já gravada em Ajustes ganhar o tipo de resposta. */
    private const RENAMED = [
        'Lâmpadas' => 'Lâmpadas (faróis, lanternas, freio, setas, ré e placa)',
        'Bateria' => 'Bateria (teste de carga)',
        'Cabo da bateria' => 'Terminais e cabos da bateria (aperto e oxidação)',
        'Óleo do motor' => 'Óleo do motor (nível)',
        'Água do radiador (arrefecimento)' => 'Líquido de arrefecimento (nível)',
        'Fluido de freio' => 'Fluido de freio (nível)',
        'Fluido da direção hidráulica' => 'Fluido da direção hidráulica (nível)',
        'Água do limpador' => 'Água do limpador (nível)',
    ];

    /** Cria a configuração padrão em Ajustes, se ainda não houver (seeder e primeira OS). */
    public static function seedDefaults(): void
    {
        if (ChecklistItem::query()->where('kind', ChecklistItem::KIND_TECHNICAL)->exists()) {
            return;
        }

        foreach (self::DEFAULTS as $i => [$section, $label, $type, $detail]) {
            ChecklistItem::create([
                'kind' => ChecklistItem::KIND_TECHNICAL,
                'section' => $section,
                'label' => $label,
                'answer_type' => $type,
                'requires_detail' => $detail,
                'position' => $i + 1,
                'needs_review' => true,
            ]);
        }
    }

    /**
     * Leva a lista já gravada em Ajustes para o padrão novo sem apagar nada: o item antigo ganha o tipo de
     * resposta (e o nome novo), o que falta entra marcado "revisar", e o item que a oficina criou continua no fim.
     * Pode rodar de novo. As OS que já receberam a lista não mudam.
     */
    public static function upgradeDefaults(): void
    {
        $existing = ChecklistItem::query()->where('kind', ChecklistItem::KIND_TECHNICAL)->get();

        if ($existing->isEmpty()) {
            return;
        }

        $old = array_flip(self::RENAMED);
        $position = 0;
        $kept = [];

        foreach (self::DEFAULTS as [$section, $label, $type, $detail]) {
            $position++;
            $item = $existing->first(fn (ChecklistItem $i) => $i->label === $label || (isset($old[$label]) && $i->label === $old[$label]));

            if ($item) {
                $kept[] = $item->id;
                $item->update([
                    'label' => $label,
                    'answer_type' => $item->answer_type ?? $type,
                    'is_fluid' => false,
                    'needs_review' => $item->needs_review || $item->answer_type === null,
                    'position' => $position,
                ]);

                continue;
            }

            ChecklistItem::create([
                'kind' => ChecklistItem::KIND_TECHNICAL,
                'section' => $section,
                'label' => $label,
                'answer_type' => $type,
                'requires_detail' => $detail,
                'position' => $position,
                'needs_review' => true,
            ]);
        }

        foreach ($existing->whereNotIn('id', $kept)->sortBy('position') as $custom) {
            $custom->update(['position' => ++$position, 'answer_type' => $custom->answer_type ?? ($custom->is_fluid ? 'nivel' : 'estado'), 'is_fluid' => false]);
        }
    }

    /** @return Collection<int, OrderChecklistItem> */
    public function itemsFor(ServiceOrder $order): Collection
    {
        if (! $order->checklistItems()->where('kind', ChecklistItem::KIND_TECHNICAL)->exists()) {
            self::seedDefaults();

            DB::transaction(function () use ($order) {
                // Outra aba pode ter criado no mesmo instante: confere de novo dentro da transação.
                if (ServiceOrder::query()->lockForUpdate()->find($order->id) && ! $order->checklistItems()->where('kind', ChecklistItem::KIND_TECHNICAL)->exists()) {
                    foreach (ChecklistItem::query()->technical()->get() as $item) {
                        OrderChecklistItem::create([
                            'service_order_id' => $order->id,
                            'checklist_item_id' => $item->id,
                            'kind' => ChecklistItem::KIND_TECHNICAL,
                            'section' => $item->section,
                            'label' => $item->label,
                            'is_fluid' => $item->is_fluid,
                            'answer_type' => $item->answer_type,
                            'requires_detail' => $item->requires_detail,
                            'position' => $item->position,
                        ]);
                    }
                }
            });
        }

        return $order->checklistItems()->with(['media', 'answerer'])->where('kind', ChecklistItem::KIND_TECHNICAL)->get();
    }

    public function answer(OrderChecklistItem $item, string $state, ?string $detail, User $by): OrderChecklistItem
    {
        $this->assertCanEdit($item, $by);

        if (! array_key_exists($state, $item->options())) {
            throw new DomainException('Resposta inválida para "'.$item->label.'".');
        }

        $item->fill([
            'state' => $state,
            'detail' => in_array(OrderChecklistItem::tone($state), ['warn', 'bad'], true) ? (mb_substr(trim((string) $detail), 0, 255) ?: $item->detail) : null,
            'answered_by' => $by->id,
            'answered_at' => now(),
        ]);

        // Voltou a ficar conforme: a foto da não conformidade sai do item (continua guardada na OS).
        if (! $item->isNonConformity()) {
            $item->media_id = null;
        }

        $item->save();

        return $item;
    }

    public function detail(OrderChecklistItem $item, ?string $detail, User $by): OrderChecklistItem
    {
        $this->assertCanEdit($item, $by);
        $item->update(['detail' => mb_substr(trim((string) $detail), 0, 255) ?: null]);

        return $item;
    }

    public function attachPhoto(OrderChecklistItem $item, Media $media, User $by): OrderChecklistItem
    {
        $this->assertCanAttachPhoto($item, $by);
        $item->update(['media_id' => $media->id]);

        return $item;
    }

    /** Conferido antes de guardar a foto: a foto anterior só é substituída se a nova vai mesmo para o item. */
    public function assertCanAttachPhoto(OrderChecklistItem $item, User $by): void
    {
        $this->assertCanEdit($item, $by);

        if (! $item->isNonConformity()) {
            throw new DomainException('Foto só para item com troca, defeito ou abaixo do mínimo.');
        }
    }

    /** "O resto está em ordem": só o que se vê de relance. Nível e umidade o mecânico mede e marca um a um. */
    public function markRemainingOk(ServiceOrder $order, User $by): int
    {
        $items = $this->itemsFor($order)->filter(fn (OrderChecklistItem $item) => $item->state === null && ! $item->needsMeasuring() && ! $item->is_extra);

        foreach ($items as $item) {
            $this->answer($item, 'ok', null, $by);
        }

        return $items->count();
    }

    /** Ponto que o mecânico viu e não está na lista: entra só nesta OS, no bloco "Outros pontos observados". */
    public function addExtra(ServiceOrder $order, ?string $label, User $by): OrderChecklistItem
    {
        $this->assertCanEditOrder($order, $by);
        $label = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $label) ?? ''), 0, 160);

        if (mb_strlen($label) < 3) {
            throw new DomainException('Escreva o que você observou.');
        }

        $this->itemsFor($order);

        return OrderChecklistItem::create([
            'service_order_id' => $order->id,
            'kind' => ChecklistItem::KIND_TECHNICAL,
            'section' => OrderChecklistItem::EXTRA_SECTION,
            'label' => $label,
            'answer_type' => 'condicao',
            'is_extra' => true,
            'position' => (int) $order->checklistItems()->where('kind', ChecklistItem::KIND_TECHNICAL)->max('position') + 1,
            'state' => 'atencao',
            'answered_by' => $by->id,
            'answered_at' => now(),
        ]);
    }

    /** Só o ponto acrescentado na OS pode sair; item da lista de Ajustes fica (responde "não se aplica"). */
    public function removeExtra(OrderChecklistItem $item, User $by): void
    {
        $this->assertCanEdit($item, $by);

        if (! $item->is_extra) {
            throw new DomainException('Este item é da lista da oficina e não sai da OS.');
        }

        $item->delete();
    }

    /**
     * @return list<array{label: string, tab: string, field: ?string}>
     */
    public function missing(ServiceOrder $order): array
    {
        $items = $order->checklistItems()->where('kind', ChecklistItem::KIND_TECHNICAL)->get();

        if ($items->isEmpty()) {
            return [['label' => 'Checklist técnico (parte B)', 'tab' => 'vistoria', 'field' => 'parte-b']];
        }

        $missing = [];
        $open = $items->whereNull('state')->count();

        if ($open > 0) {
            $missing[] = ['label' => 'Checklist técnico: '.$open.' '.($open === 1 ? 'item sem resposta' : 'itens sem resposta'), 'tab' => 'vistoria', 'field' => 'parte-b'];
        }

        foreach ($items as $item) {
            if ($item->isNonConformity() && $item->media_id === null) {
                $missing[] = ['label' => 'Foto do item "'.$item->label.'" ('.mb_strtolower($item->stateLabel()).')', 'tab' => 'vistoria', 'field' => 'item-'.$item->id];
            }

            if ($item->requires_detail && $item->isNonConformity() && blank($item->detail)) {
                $missing[] = ['label' => 'Dizer qual: "'.$item->label.'" ('.mb_strtolower($item->stateLabel()).')', 'tab' => 'vistoria', 'field' => 'item-'.$item->id];
            }
        }

        return $missing;
    }

    private function assertCanEdit(OrderChecklistItem $item, User $by): void
    {
        $order = ServiceOrder::query()->findOrFail($item->service_order_id);

        if ($item->kind === ChecklistItem::KIND_TECHNICAL) {
            $this->assertCanEditOrder($order, $by);
        } elseif (! Gate::forUser($by)->allows('oficina')) {
            throw new DomainException('A parte B da vistoria é do mecânico.');
        }
    }

    private function assertCanEditOrder(ServiceOrder $order, User $by): void
    {
        if (! Gate::forUser($by)->allows('oficina')) {
            throw new DomainException('A parte B da vistoria é do mecânico.');
        }

        if ($order->stage !== Stage::EmVistoria) {
            throw new DomainException('O checklist técnico da entrada só muda na etapa "Em vistoria".');
        }
    }
}
