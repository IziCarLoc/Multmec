<?php

namespace App\Services\Items;

use App\Enums\PartOrigin;
use App\Enums\Stage;
use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\ServiceOrder;
use App\Support\Settings;

/**
 * Taxa de materiais (o que não se conta: cola, limpa-contato, estopa, cinta de nylon, produto de limpeza).
 * A linha "Materiais de oficina" entra sozinha no orçamento, visível para o cliente, pela regra de
 * Ajustes > Insumos: valor fixo por OS, ou percentual da mão de obra com teto. A regra nasce em branco
 * (nada é cobrado até o gestor preencher). O atendimento pode pôr outro valor ou zerar em cada OS
 * (`service_orders.materials_fee_override_cents`, registrado na auditoria).
 */
final class MaterialsFee
{
    public const DESCRIPTION = 'Materiais de oficina';

    public const MODES = ['' => 'Desligada', 'fixo' => 'Valor fixo por OS', 'percentual' => 'Percentual da mão de obra, com teto'];

    /** Enquanto o orçamento é montado a linha acompanha os serviços; depois de enviado, não muda mais. */
    private const STAGES = [Stage::EmVistoria, Stage::EmDiagnostico, Stage::AguardandoCotacao];

    /** Mão de obra da OS (serviços com preço), base do percentual. */
    public function labor(ServiceOrder $order): int
    {
        return (int) $order->items()->where('kind', OrderItem::KIND_SERVICE)->get()->sum(fn (OrderItem $i) => (int) $i->lineTotalCents());
    }

    /** O valor pela regra de Ajustes (nulo = regra desligada, incompleta ou OS sem serviço). */
    public function byRule(ServiceOrder $order): ?int
    {
        $labor = $this->labor($order);

        if ($labor <= 0) {
            return null;
        }

        $mode = (string) Settings::get('materials.mode');

        if ($mode === 'fixo') {
            return Settings::int('materials.fixed_cents') ?: null;
        }

        if ($mode === 'percentual') {
            $percent = Settings::int('materials.percent_hundredths');
            $cap = Settings::int('materials.cap_cents');

            if (! $percent || ! $cap) {
                return null;
            }

            return min($cap, (int) round($labor * $percent / 10000)) ?: null;
        }

        return null;
    }

    /** O valor que vale nesta OS: o que o atendimento pôs, ou a regra. */
    public function amount(ServiceOrder $order): ?int
    {
        return $order->materials_fee_override_cents ?? $this->byRule($order);
    }

    /** Cria, corrige ou tira a linha "Materiais de oficina" conforme os serviços e a regra. */
    public function sync(ServiceOrder $order): ?OrderItem
    {
        $line = $order->items()->where('is_materials_fee', true)->first();

        if (! in_array($order->stage, self::STAGES, true) || $line?->isFrozen()) {
            return $line;
        }

        $amount = (int) $this->amount($order);

        if ($amount <= 0) {
            if ($line) {
                $line->delete();
                AuditLog::record($order, 'materials_fee.removed', null, ['valor' => $line->price_cents]);
            }

            return null;
        }

        if (! $line) {
            $line = OrderItem::create([
                'service_order_id' => $order->id,
                'kind' => OrderItem::KIND_PART,
                'description' => self::DESCRIPTION,
                'quantity' => 1,
                'unit' => 'un',
                'priority' => 'necessario',
                'origin' => PartOrigin::Estoque,
                'needs_quote' => false,
                'requires_photos' => false,
                'is_materials_fee' => true,
                'price_cents' => $amount,
                'created_by' => auth()->id(),
                'position' => (int) $order->items()->max('position') + 1,
            ]);
            AuditLog::record($order, 'materials_fee.added', null, ['valor' => $amount]);
        } elseif ($line->price_cents !== $amount) {
            AuditLog::record($order, 'materials_fee.updated', null, ['valor' => ['antes' => $line->price_cents, 'depois' => $amount]]);
            $line->update(['price_cents' => $amount]);
        }

        return $line;
    }
}
