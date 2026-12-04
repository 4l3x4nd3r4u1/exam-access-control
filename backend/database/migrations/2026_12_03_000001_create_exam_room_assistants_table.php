<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('examen_aula_auxiliar', function (Blueprint $table) {
            $table->foreignId('examen_id');
            $table->foreignId('aula_id');

            $table->foreignId('auxiliar_id')
                ->constrained('usuario')
                ->cascadeOnDelete();

            $table->primary([
                'examen_id',
                'aula_id',
                'auxiliar_id'
            ]);

            $table->foreign(['examen_id', 'aula_id'])
                ->references(['examen_id', 'aula_id'])
                ->on('examen_aula')
                ->cascadeOnDelete();

            $table->index('auxiliar_id');
        });

        DB::table('examen_aula_auxiliar')->insertUsing(
            ['examen_id', 'aula_id', 'auxiliar_id'],
            DB::table('examen_aula')
                ->select('examen_id', 'aula_id', 'auxiliar_id')
                ->whereNotNull('auxiliar_id')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('examen_aula_auxiliar');
    }
};