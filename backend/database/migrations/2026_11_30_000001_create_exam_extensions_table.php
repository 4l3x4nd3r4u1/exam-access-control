<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('examen_extension', function (Blueprint $table) {
            $table->id();
            $table->foreignId('examen_id')->constrained('examen')->cascadeOnDelete();
            $table->foreignId('usuario_id_docente')->constrained('usuario')->restrictOnDelete();
            $table->unsignedSmallInteger('minutos');
            $table->timestamp('hora_fin_anterior');
            $table->timestamp('hora_fin_nueva');
            $table->timestamps();

            $table->unique('examen_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('examen_extension');
    }
};
