<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Compra sem nota fiscal (balcão, recibo): entra como lançamento manual marcado, para aparecer em relatório.
        if (! Schema::hasColumn('purchase_invoices', 'no_document')) {
            Schema::table('purchase_invoices', function (Blueprint $table) {
                $table->boolean('no_document')->default(false)->after('source');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_invoices', 'no_document')) {
            Schema::table('purchase_invoices', fn (Blueprint $table) => $table->dropColumn('no_document'));
        }
    }
};
