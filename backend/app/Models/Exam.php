<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Exam extends Model
{
    use HasFactory;

    public const TIMEZONE = 'America/La_Paz';

    protected $table = 'examen';

    protected $fillable = [
        'materia_grupo_id',
        'materia_grupo_ids',
        'tipo_examen_id',
        'fecha',
        'hora_inicio',
        'hora_fin',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'activo' => 'boolean',
            'materia_grupo_ids' => 'array',
        ];
    }

    public function courseGroup(): BelongsTo
    {
        return $this->belongsTo(CourseGroup::class, 'materia_grupo_id');
    }

    public function examType(): BelongsTo
    {
        return $this->belongsTo(ExamType::class, 'tipo_examen_id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(ExamRule::class, 'examen_id');
    }

    public function rooms(): BelongsToMany
    {
        return $this->belongsToMany(
            Room::class,
            'examen_aula',
            'examen_id',
            'aula_id'
        )->withPivot('cupo_asignado', 'auxiliar_id')->withTimestamps();
    }

    public function examRooms(): HasMany
    {
        return $this->hasMany(ExamRoom::class, 'examen_id');
    }

    public function examStudents(): HasMany
    {
        return $this->hasMany(ExamStudent::class, 'examen_id');
    }

    public function controlPointSessions(): HasMany
    {
        return $this->hasMany(ExamControlPointSession::class, 'examen_id');
    }

    public function extension(): HasOne
    {
        return $this->hasOne(ExamExtension::class, 'examen_id');
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(ExamInvitation::class, 'examen_id');
    }

    public function acceptedInvitations(): HasMany
    {
        return $this->invitations()->where('estado', 'ACEPTADO');
    }

    public function isControlTeacher(int $userId): bool
    {
        return (int) $this->courseGroup?->docente_id === $userId
            || $this->acceptedInvitations->contains(
                fn (ExamInvitation $invitation) => (int) $invitation->docente_invitado_id === $userId,
            );
    }

    public function canOperateControlPoint(int $userId): bool
    {
        return $this->isControlTeacher($userId)
            || $this->examRooms()->assignedToAssistant($userId)->exists();
    }

    /** @return list<int> */
    public function participatingGroupIds(): array
    {
        $ids = [$this->materia_grupo_id, ...($this->materia_grupo_ids ?? [])];
        foreach ($this->acceptedInvitations as $invitation) {
            $shared = json_decode((string) $invitation->materia_grupo_ids, true);
            $ids[] = $invitation->materia_grupo_id;
            if (is_array($shared)) {
                array_push($ids, ...array_values($shared));
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public function controlPointWindow(): array
    {
        $date = $this->fecha->format('Y-m-d');
        $start = CarbonImmutable::parse($date.' '.$this->hora_inicio, self::TIMEZONE);
        $end = CarbonImmutable::parse($date.' '.$this->hora_fin, self::TIMEZONE);

        return [$start, $end->lessThanOrEqualTo($start) ? $end->addDay() : $end];
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AccessAuditLog::class, 'exam_id');
    }

    public function sharedInvitations(): HasMany
    {
        return $this->hasMany(SharedExamInvitation::class, 'examen_id');
    }

    // Accessors for backward compatibility
    public function getTitleAttribute(): string
    {
        return $this->examType?->nombre ?? 'Examen';
    }

    public function getExamDateAttribute(): mixed
    {
        return $this->fecha;
    }

    public function getStartTimeAttribute(): mixed
    {
        return $this->hora_inicio;
    }

    public function getEndTimeAttribute(): mixed
    {
        return $this->hora_fin;
    }

    public function getCourseGroupIdAttribute(): string
    {
        return (string) $this->materia_grupo_id;
    }
}
