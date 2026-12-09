<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aceite pelo link com assinatura desenhada: localização do aparelho (opcional, só com a permissão do cliente)
 * no aceite e o PDF assinado (com a página de trilha) guardado no orçamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consents', function (Blueprint $table) {
            if (! Schema::hasColumn('consents', 'geo_status')) {
                $table->string('geo_status', 20)->nullable();
            }
            if (! Schema::hasColumn('consents', 'geo_lat')) {
                $table->decimal('geo_lat', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('consents', 'geo_lng')) {
                $table->decimal('geo_lng', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('consents', 'geo_accuracy_m')) {
                $table->unsignedInteger('geo_accuracy_m')->nullable();
            }
        });

        Schema::table('budgets', function (Blueprint $table) {
            if (! Schema::hasColumn('budgets', 'signed_pdf_path')) {
                $table->string('signed_pdf_path')->nullable();
            }
            if (! Schema::hasColumn('budgets', 'signed_pdf_sha256')) {
                $table->string('signed_pdf_sha256', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('consents', function (Blueprint $table) {
            foreach (['geo_status', 'geo_lat', 'geo_lng', 'geo_accuracy_m'] as $column) {
                if (Schema::hasColumn('consents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('budgets', function (Blueprint $table) {
            foreach (['signed_pdf_path', 'signed_pdf_sha256'] as $column) {
                if (Schema::hasColumn('budgets', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
