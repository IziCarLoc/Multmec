<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORDER_COLUMNS = ['supplies_limit_cents', 'supplies_answer', 'supplies_answered_by', 'supplies_answered_at'];

    public function up(): void
    {
        // Limite pré-aprovado de insumos desta OS (em branco = o padrão de Ajustes; 0 = desligado) e a resposta
        // obrigatória da conferência: "Usou algo além do que está na OS?" (quem respondeu e quando).
        Schema::table('service_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('service_orders', 'supplies_limit_cents')) {
                $table->unsignedInteger('supplies_limit_cents')->nullable();
            }
            if (! Schema::hasColumn('service_orders', 'supplies_answer')) {
                $table->string('supplies_answer', 3)->nullable();
            }
            if (! Schema::hasColumn('service_orders', 'supplies_answered_by')) {
                $table->unsignedBigInteger('supplies_answered_by')->nullable();
            }
            if (! Schema::hasColumn('service_orders', 'supplies_answered_at')) {
                $table->dateTime('supplies_answered_at')->nullable();
            }
        });

        // Insumo que coube no limite pré-aprovado: já conta como aprovado e não pede adendo.
        if (! Schema::hasColumn('os_items', 'within_supplies_limit')) {
            Schema::table('os_items', function (Blueprint $table) {
                $table->boolean('within_supplies_limit')->default(false)->after('needs_pricing');
            });
        }
    }

    public function down(): void
    {
        Schema::table('service_orders', function (Blueprint $table) {
            foreach (self::ORDER_COLUMNS as $column) {
                if (Schema::hasColumn('service_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        if (Schema::hasColumn('os_items', 'within_supplies_limit')) {
            Schema::table('os_items', function (Blueprint $table) {
                $table->dropColumn('within_supplies_limit');
            });
        }
    }
};
