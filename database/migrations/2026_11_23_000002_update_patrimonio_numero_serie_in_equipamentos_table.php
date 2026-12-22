<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipamentos', function (Blueprint $table) {
            $table->dropUnique('equipamentos_numero_serie_unique');
            $table->string('numero_serie', 100)->nullable()->change();
            $table->string('patrimonio', 20)->nullable(false)->unique()->change();
        });
    }

    public function down(): void
    {
        Schema::table('equipamentos', function (Blueprint $table) {
            $table->dropUnique('equipamentos_patrimonio_unique');
            $table->string('patrimonio', 50)->nullable()->change();
            $table->string('numero_serie', 100)->nullable(false)->unique()->change();
        });
    }
};
