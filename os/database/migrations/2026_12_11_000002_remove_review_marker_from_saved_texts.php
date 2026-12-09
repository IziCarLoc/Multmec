<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tira a primeira linha "[REVISAR]" / "[REVISAR COM ADVOGADO]" dos textos dos termos que já foram gravados
 * em Ajustes > Textos (decisão do Gabriel, dez/2026). O resto de cada texto fica como está.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        foreach (DB::table('settings')->where('key', 'like', 'texts.%')->get() as $row) {
            $text = json_decode((string) $row->value, true);

            if (! is_string($text)) {
                continue;
            }

            $clean = preg_replace('/\A\s*\[REVISAR[^\]\n]*\]\s*/u', '', $text);

            if ($clean !== null && $clean !== $text) {
                DB::table('settings')->where('key', $row->key)->update(['value' => json_encode($clean, JSON_UNESCAPED_UNICODE)]);
            }
        }
    }

    public function down(): void
    {
        // Não volta: a marca era só um lembrete.
    }
};
