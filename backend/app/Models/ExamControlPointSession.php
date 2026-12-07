<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExamControlPointSession extends Model
{
    use HasFactory;

    protected $table = 'examen_punto_control_sesion';

    protected $fillable = [
        'examen_id',
        'aula_id',
        'usuario_id',
        'inicio',
        'fin',
        'ultima_actividad',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'inicio' => 'datetime',
            'fin' => 'datetime',
            'ultima_actividad' => 'datetime',
            'activo' => 'boolean',
        ];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'examen_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'aula_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
