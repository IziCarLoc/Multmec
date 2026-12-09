<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Comprado e não cobrado" na entrega: o que foi comprado para a OS (ou usado nela) sem estar na cobrança
 * precisa de uma decisão: cobrar, cortesia, garantia ou voltar para o estoque. Quem decidiu, quando e por quê.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['os_items', 'purchase_allocations'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                if (! Schema::hasColumn($name, 'charge_decision')) {
                    $table->string('charge_decision', 20)->nullable();
                }
                if (! Schema::hasColumn($name, 'charge_reason')) {
                    $table->string('charge_reason', 255)->nullable();
                }
                if (! Schema::hasColumn($name, 'charge_decided_by')) {
                    $table->unsignedBigInteger('charge_decided_by')->nullable();
                }
                if (! Schema::hasColumn($name, 'charge_decided_at')) {
                    $table->timestamp('charge_decided_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['os_items', 'purchase_allocations'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                foreach (['charge_decision', 'charge_reason', 'charge_decided_by', 'charge_decided_at'] as $column) {
                    if (Schema::hasColumn($name, $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
