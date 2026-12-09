<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Data de aniversário do cliente (para o relacionamento, no futuro). Opcional.
        if (! Schema::hasColumn('customers', 'birth_date')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->date('birth_date')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customers', 'birth_date')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('birth_date');
            });
        }
    }
};
