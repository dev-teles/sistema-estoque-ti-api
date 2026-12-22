<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Todo equipamento fica num local: a Sede ou uma clínica. Os já cadastrados estão na Sede.
 * Numa clínica não há setor do prédio, então `setor` passa a aceitar vazio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipamentos', function (Blueprint $table) {
            $table->foreignId('clinica_id')->nullable()->after('item_id')->constrained('clinicas')->restrictOnDelete();
            $table->string('setor', 100)->nullable()->change();
        });

        DB::table('equipamentos')->update(['clinica_id' => DB::table('clinicas')->where('sede', true)->value('id')]);
    }

    public function down(): void
    {
        DB::table('equipamentos')->whereNull('setor')->update(['setor' => 'Sem setor']);

        Schema::table('equipamentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('clinica_id');
            $table->string('setor', 100)->nullable(false)->change();
        });
    }
};
