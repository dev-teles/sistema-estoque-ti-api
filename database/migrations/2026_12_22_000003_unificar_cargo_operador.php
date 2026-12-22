<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cargo único: o antigo Gestor de TI passa a ser o Operador de TI (valor "gestor")
 * e quem era Operador passa para ele, sem perder o acesso.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'operador')->update(['role' => 'gestor']);

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'gestor'])->default('gestor')->change();
        });
    }

    /** Volta a aceitar o valor antigo; quem era Operador antes não tem como ser identificado. */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'gestor', 'operador'])->default('operador')->change();
        });
    }
};
