<?php

use App\Services\Inspections\TechnicalChecklist;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tipo de resposta do item (funciona, estado, nível, umidade, vazamento, condição): cada item da vistoria
        // técnica passa a ter as palavras que combinam com ele. Em branco = item antigo, com as respostas de antes.
        foreach (['checklist_items', 'os_checklist_items'] as $name) {
            if (! Schema::hasColumn($name, 'answer_type')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('answer_type', 12)->nullable()->after('is_fluid');
                });
            }
        }

        // Ponto que o mecânico acrescentou na OS, fora da lista de Ajustes.
        if (! Schema::hasColumn('os_checklist_items', 'is_extra')) {
            Schema::table('os_checklist_items', function (Blueprint $table) {
                $table->boolean('is_extra')->default(false)->after('requires_detail');
            });
        }

        // A lista de Ajustes ganha o tipo de resposta e os itens novos (marcados "revisar"). Nada é apagado e as
        // OS que já receberam a lista continuam como estavam.
        TechnicalChecklist::upgradeDefaults();
    }

    public function down(): void
    {
        if (Schema::hasColumn('os_checklist_items', 'is_extra')) {
            Schema::table('os_checklist_items', fn (Blueprint $table) => $table->dropColumn('is_extra'));
        }

        foreach (['checklist_items', 'os_checklist_items'] as $name) {
            if (Schema::hasColumn($name, 'answer_type')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('answer_type'));
            }
        }
    }
};
