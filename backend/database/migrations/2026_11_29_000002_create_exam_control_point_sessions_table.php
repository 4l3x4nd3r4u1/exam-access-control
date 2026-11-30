<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('examen_punto_control_sesion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('examen_id')->constrained('examen')->cascadeOnDelete();
            $table->foreignId('aula_id')->constrained('aula')->cascadeOnDelete();
            $table->foreignId('usuario_id')->constrained('usuario')->cascadeOnDelete();
            $table->timestamp('inicio')->useCurrent();
            $table->timestamp('fin')->nullable();
            $table->timestamp('ultima_actividad')->useCurrent();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->index(['examen_id', 'aula_id', 'activo']);
            $table->index(['examen_id', 'usuario_id', 'activo']);
        });

        // Historical sessions are allowed, but an exam room and an operator
        // can each have only one active session at a time.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE UNIQUE INDEX examen_punto_control_sesion_active_room_unique
                 ON examen_punto_control_sesion (examen_id, aula_id)
                 WHERE activo = true'
            );
            DB::statement(
                'CREATE UNIQUE INDEX examen_punto_control_sesion_active_user_unique
                 ON examen_punto_control_sesion (examen_id, usuario_id)
                 WHERE activo = true'
            );
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS examen_punto_control_sesion_active_room_unique');
            DB::statement('DROP INDEX IF EXISTS examen_punto_control_sesion_active_user_unique');
        }

        Schema::dropIfExists('examen_punto_control_sesion');
    }
};
