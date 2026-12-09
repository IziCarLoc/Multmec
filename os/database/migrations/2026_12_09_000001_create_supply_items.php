<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de insumos (óleo por litro, lâmpada, abraçadeira...): o mecânico escolhe daqui na execução.
        // Preço e custo em branco = "revisar": nunca nasce valor inventado.
        if (! Schema::hasTable('supply_items')) {
            Schema::create('supply_items', function (Blueprint $table) {
                $table->id();
                $table->string('description', 160);
                $table->string('unit', 12)->default('un');
                $table->unsignedInteger('price_cents')->nullable();
                $table->unsignedInteger('cost_cents')->nullable();
                $table->boolean('needs_review')->default(false);
                $table->boolean('active')->default(true);
                $table->unsignedInteger('uses')->default(0);
                $table->timestamps();
                $table->index(['active', 'uses'], 'supply_items_active_uses_idx');
            });
        }

        // Item da OS lançado como insumo: de qual item do catálogo veio, a unidade e se espera preço do atendimento.
        Schema::table('os_items', function (Blueprint $table) {
            if (! Schema::hasColumn('os_items', 'supply_item_id')) {
                $table->foreignId('supply_item_id')->nullable()->after('supplier_id')->constrained('supply_items', 'id', 'os_items_supply_item_fk')->nullOnDelete();
            }
            if (! Schema::hasColumn('os_items', 'is_supply')) {
                $table->boolean('is_supply')->default(false)->after('requires_photos');
            }
            if (! Schema::hasColumn('os_items', 'needs_pricing')) {
                $table->boolean('needs_pricing')->default(false)->after('is_supply');
            }
            if (! Schema::hasColumn('os_items', 'unit')) {
                $table->string('unit', 12)->nullable()->after('quantity');
            }
        });
    }

    public function down(): void
    {
        Schema::table('os_items', function (Blueprint $table) {
            if (Schema::hasColumn('os_items', 'supply_item_id')) {
                $table->dropForeign('os_items_supply_item_fk');
                $table->dropColumn('supply_item_id');
            }
            foreach (['is_supply', 'needs_pricing', 'unit'] as $column) {
                if (Schema::hasColumn('os_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('supply_items');
    }
};
