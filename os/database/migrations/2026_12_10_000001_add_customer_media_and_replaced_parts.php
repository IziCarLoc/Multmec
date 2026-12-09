<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Foto ou vídeo do diagnóstico que o cliente vê no link do orçamento (o atendimento pode tirar da lista).
        if (! Schema::hasColumn('media', 'show_to_customer')) {
            Schema::table('media', function (Blueprint $table) {
                $table->boolean('show_to_customer')->default(false);
            });
        }

        // Resposta do cliente no aceite: quer levar as peças substituídas? (nulo = não foi perguntado)
        if (! Schema::hasColumn('budgets', 'replaced_parts_wanted')) {
            Schema::table('budgets', function (Blueprint $table) {
                $table->boolean('replaced_parts_wanted')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('media', 'show_to_customer')) {
            Schema::table('media', function (Blueprint $table) {
                $table->dropColumn('show_to_customer');
            });
        }

        if (Schema::hasColumn('budgets', 'replaced_parts_wanted')) {
            Schema::table('budgets', function (Blueprint $table) {
                $table->dropColumn('replaced_parts_wanted');
            });
        }
    }
};
