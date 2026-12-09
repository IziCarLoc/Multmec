<?php

use App\Services\Finance\CashBook;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Livro-caixa: cada entrada e saída de dinheiro. Recebimento de cliente, conta paga e prestador pago geram a
 * linha sozinhos (origem + id, uma linha por origem); o resto é lançamento avulso ("sem vínculo").
 * O que já estava pago ou recebido antes desta tabela entra no fim (não apaga nem muda nada do que existe).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cash_entries')) {
            Schema::create('cash_entries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('unit_id')->nullable();
                $table->date('entry_date');
                $table->string('direction', 10);
                $table->integer('amount_cents');
                $table->string('category', 30);
                $table->string('method', 20)->nullable();
                $table->string('description', 255);
                $table->string('source_type', 20)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->string('notes', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['source_type', 'source_id'], 'cash_entries_source_uq');
                $table->index(['entry_date', 'id'], 'cash_entries_date_ix');
            });
        }

        app(CashBook::class)->rebuild();
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_entries');
    }
};
