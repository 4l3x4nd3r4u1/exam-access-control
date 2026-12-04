<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

class ExamRoom extends Model
{
    use HasFactory;

    protected $table = 'examen_aula';
    public $incrementing = false;
    protected $primaryKey = ['examen_id', 'aula_id'];

    protected $fillable = [
        'examen_id',
        'aula_id',
        'cupo_asignado',
        'auxiliar_id',
    ];

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'examen_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'aula_id');
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auxiliar_id');
    }
    
    public function assistantAssignments(): Builder
    {
        return DB::table('examen_aula_auxiliar')
            ->where('examen_id', $this->examen_id)
            ->where('aula_id', $this->aula_id);
    }
    
    public function scopeAssignedToAssistant(
        EloquentBuilder $query,
        int $userId
    ): EloquentBuilder {
        return $query->where(function ($query) use ($userId) {
            $query->where('examen_aula.auxiliar_id', $userId)
                ->orWhereExists(function ($subquery) use ($userId) {
                    $subquery->selectRaw('1')
                        ->from('examen_aula_auxiliar')
                        ->whereColumn(
                            'examen_aula_auxiliar.examen_id',
                            'examen_aula.examen_id'
                        )
                        ->whereColumn(
                            'examen_aula_auxiliar.aula_id',
                            'examen_aula.aula_id'
                        )
                        ->where('examen_aula_auxiliar.auxiliar_id', $userId);
                    });
                });
    }

    // Accessors for backward compatibility
    public function getAssignedCapacityAttribute(): int
    {
        return (int) ($this->cupo_asignado ?? 0);
    }

    public function getRoomIdAttribute(): mixed
    {
        return $this->aula_id;
    }
}
