<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Colunas novas por tabela: nome => como criar. */
    private function columns(): array
    {
        return [
            // Linha "Materiais de oficina" do orçamento (entra sozinha pela regra de Ajustes > Insumos).
            'os_items' => ['is_materials_fee' => fn (Blueprint $t) => $t->boolean('is_materials_fee')->default(false)],
            'service_orders' => [
                // Valor de materiais que o atendimento pôs nesta OS (0 = não cobrar); vazio = a regra de Ajustes.
                'materials_fee_override_cents' => fn (Blueprint $t) => $t->unsignedInteger('materials_fee_override_cents')->nullable(),
                // Nota emitida pela oficina: data e valor de cada uma (os números já existiam).
                'invoice_service_date' => fn (Blueprint $t) => $t->date('invoice_service_date')->nullable(),
                'invoice_service_cents' => fn (Blueprint $t) => $t->unsignedBigInteger('invoice_service_cents')->nullable(),
                'invoice_parts_date' => fn (Blueprint $t) => $t->date('invoice_parts_date')->nullable(),
                'invoice_parts_cents' => fn (Blueprint $t) => $t->unsignedBigInteger('invoice_parts_cents')->nullable(),
            ],
            // Compra com destino "estoque" pode dizer qual item do catálogo de insumos ela repõe (saldo do item).
            'purchase_allocations' => ['supply_item_id' => fn (Blueprint $t) => $t->foreignId('supply_item_id')->nullable()->constrained('supply_items')->nullOnDelete()],
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $table => $columns) {
            foreach ($columns as $name => $add) {
                if (! Schema::hasColumn($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $add($t));
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_allocations', 'supply_item_id')) {
            Schema::table('purchase_allocations', function (Blueprint $t) {
                $t->dropConstrainedForeignId('supply_item_id');
            });
        }

        foreach (['os_items' => ['is_materials_fee'], 'service_orders' => ['materials_fee_override_cents', 'invoice_service_date', 'invoice_service_cents', 'invoice_parts_date', 'invoice_parts_cents']] as $table => $names) {
            foreach ($names as $name) {
                if (Schema::hasColumn($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($name));
                }
            }
        }
    }
};
