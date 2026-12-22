<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clínicas atendidas e a Sede: toda baixa de estoque por uso ou transferência aponta para uma delas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinicas', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 150)->unique();
            $table->string('endereco')->nullable();
            $table->boolean('ativa')->default(true);
            $table->boolean('sede')->default(false); // a Sede vem primeiro nas listas e não pode ser desativada
            $table->timestamps();
        });

        DB::table('clinicas')->insert([
            'nome' => 'Sede Grupo RioMais', // único local que aceita setor do prédio
            'ativa' => true,
            'sede' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            try {
                foreach (['insert' => 'INSERT', 'update' => 'UPDATE'] as $evento => $sql) {
                    DB::unprepared("
                        CREATE TRIGGER rls_clinicas_before_{$evento} BEFORE {$sql} ON clinicas
                        FOR EACH ROW
                        BEGIN
                            IF @rls_user_role = 'operador' THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RLS: operador sem permissao de {$sql} em clinicas';
                            END IF;
                        END
                    ");
                }
            } catch (Throwable) {
                // Sem privilégio de TRIGGER, a restrição segue garantida no Model.
            }
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS rls_clinicas_before_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS rls_clinicas_before_update');
        }
        Schema::dropIfExists('clinicas');
    }
};
