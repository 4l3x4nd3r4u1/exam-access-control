<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExamExtension extends Model
{
    use HasFactory;

    protected $table = 'examen_extension';

    protected $fillable = [
        'examen_id',
        'usuario_id_docente',
        'minutos',
        'hora_fin_anterior',
        'hora_fin_nueva',
    ];

    protected function casts(): array
    {
        return [
            'minutos' => 'integer',
            'hora_fin_anterior' => 'datetime',
            'hora_fin_nueva' => 'datetime',
        ];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'examen_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id_docente');
    }
}
