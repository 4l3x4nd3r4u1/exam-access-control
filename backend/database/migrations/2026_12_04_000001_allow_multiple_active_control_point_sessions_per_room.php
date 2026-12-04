<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'DROP INDEX IF EXISTS examen_punto_control_sesion_active_room_unique'
        );
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'CREATE UNIQUE INDEX examen_punto_control_sesion_active_room_unique
             ON examen_punto_control_sesion (examen_id, aula_id)
             WHERE activo = true'
        );
    }
};
