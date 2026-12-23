<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clínica (ou Sede) de cada baixa e de cada reserva. Linhas antigas ficam com NULL ("Não informada"):
 * acrescentar a coluna não altera nenhuma linha, então os triggers que bloqueiam UPDATE no livro-razão não disparam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimentacoes', function (Blueprint $table) {
            $table->foreignId('clinica_id')->nullable()->constrained('clinicas')->restrictOnDelete();
            $table->index(['clinica_id', 'created_at']);
        });

        Schema::table('reservas', function (Blueprint $table) {
            $table->foreignId('clinica_id')->nullable()->constrained('clinicas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('clinica_id');
        });

        // No MySQL o índice composto sustenta a chave estrangeira: ela sai primeiro, senão o índice não pode ser apagado.
        Schema::table('movimentacoes', function (Blueprint $table) {
            $table->dropForeign(['clinica_id']);
            $table->dropIndex(['clinica_id', 'created_at']);
            $table->dropColumn('clinica_id');
        });
    }
};
