<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->unsignedBigInteger('auvo_task_id')->nullable()->after('user_id');
            // Reenvios do webhook não podem reservar o mesmo item duas vezes.
            $table->unique(['auvo_task_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->dropUnique(['auvo_task_id', 'item_id']);
            $table->dropColumn('auvo_task_id');
        });
    }
};
