<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Trilha do link do orçamento: cada abertura com data e hora do servidor, IP e aparelho.
        if (! Schema::hasTable('public_link_views')) {
            Schema::create('public_link_views', function (Blueprint $table) {
                $table->id();
                $table->foreignId('public_link_id')->constrained('public_links', 'id', 'link_views_link_fk')->cascadeOnDelete();
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Para qual WhatsApp o link foi mandado e quem cancelou o link.
        Schema::table('public_links', function (Blueprint $table) {
            if (! Schema::hasColumn('public_links', 'sent_to_phone')) {
                $table->string('sent_to_phone', 20)->nullable();
            }
            if (! Schema::hasColumn('public_links', 'revoked_by')) {
                $table->unsignedBigInteger('revoked_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_link_views');

        Schema::table('public_links', function (Blueprint $table) {
            foreach (['sent_to_phone', 'revoked_by'] as $column) {
                if (Schema::hasColumn('public_links', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
