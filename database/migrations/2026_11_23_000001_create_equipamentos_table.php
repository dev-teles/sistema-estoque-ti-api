<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipamentos', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 30)->default('notebook'); // notebook | impressora | outro
            $table->foreignId('item_id')->nullable()->constrained('itens')->nullOnDelete();
            $table->string('modelo', 150);
            $table->string('numero_serie', 100)->unique();
            $table->string('patrimonio', 50)->nullable();
            $table->string('setor', 100)->index();
            $table->string('pessoa', 150)->nullable()->index();
            $table->string('status', 30)->default('em_uso')->index(); // em_uso | disponivel | manutencao | baixado
            $table->text('observacao')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipamentos');
    }
};
