<?php

namespace App\Modules;

use App\DTOs\ProcessedRosterSummary;
use App\DTOs\ProcessedRosterDetail;
use App\DTOs\RawFileData;
use App\DTOs\ImportSummary;
use App\DTOs\UserSession;
use App\DTOs\UserSummary;
use App\DTOs\CourseGroupSummary;
use App\DTOs\EnrolledStudentSummary;
use App\DTOs\RoomSummary;
use App\DTOs\ExamSummary;
use App\DTOs\AllExamRoomSummary;
use App\DTOs\AllExamSummary;
use App\DTOs\ExamAccessResult;
use App\DTOs\ExpulsionHistoryItem;
use App\DTOs\ExamStudentObservationResult;
use App\DTOs\ExceptionalEntryResult;
use App\DTOs\ExamStudentExpulsionResult;
use App\DTOs\DuringExamResult;
use App\DTOs\ExamRoomSummary;
use App\DTOs\UserPersonalData;
use App\Exceptions\InvalidCredentialsException;
use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\EmailDomain;
use App\Models\EnrollmentStatus;
use App\Models\Exam;
use App\Models\ExamControlPointSession;
use App\Models\ExamInvitation;
use App\Models\ExamRoom;
use App\Models\ExamStudent;
use App\Models\ExamRule;
use App\Models\ExamStudentStatus;
use App\Models\ExamType;
use App\Models\Room;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentCourseEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use App\DTOs\UserRegistrationData;
use App\DTOs\UserRolesData;
use App\DTOs\ExamRegistrationData;
use App\DTOs\OperationResult;
use PhpOffice\PhpSpreadsheet\IOFactory;


class CoreDataStorage
{
    /**
     * Authenticates a user by email and password, returning an authenticated UserSession with JWT.
     *
     * @param string $email User email
     * @param string $password Plaintext password
     * @return UserSession
     * @throws InvalidCredentialsException
     */
    public function authenticate(string $email, string $password): UserSession
    {
        $user = User::where('email', strtolower(trim($email)))->first();

        if (!$user) {
            throw new InvalidCredentialsException('Credenciales incorrectas');
        }

        if (!Hash::check($password, $user->contrasena)) {
            throw new InvalidCredentialsException('Credenciales incorrectas');
        }

        if (!$user->activo) {
            throw new InvalidCredentialsException('Usuario inactivo o deshabilitado');
        }

        $token = JWTAuth::fromUser($user);
        $ttlMinutes = (int) config('jwt.ttl', 360);

        // Record session in 'sesion' table
        \App\Models\UserSession::create([
            'usuario_id' => $user->id,
            'pid' => (string) getmypid(),
            'fecha' => now(),
            'activo' => true,
        ]);

        return new UserSession(
            token: $token,
            isActive: (bool) $user->activo,
            tokenType: 'bearer',
            expiresIn: $ttlMinutes * 60,
        );
    }

    /**
     * Registers a new academic user in the system.
     *
     * @param UserRegistrationData $data
     * @return OperationResult
     */
    public function registerAcademicUser(UserRegistrationData $data): OperationResult
    {
        $email = strtolower(trim($data->email));

        $emailDomain = EmailDomain::where('activo', true)
            ->get()
            ->first(fn($d) => str_ends_with($email, $d->dominio));

        if (!$emailDomain) {
            return new OperationResult(
                isSuccessful: false,
                message: 'El correo debe pertenecer a un dominio institucional válido (@umss.edu.bo)'
            );
        }

        if (User::where('email', $email)->exists()) {
            return new OperationResult(
                isSuccessful: false,
                message: 'El correo ya está registrado'
            );
        }

        $roleNames = array_map(fn($r) => strtoupper(trim($r)), $data->roles);
        $roles = Role::whereIn('nombre', $roleNames)->get();

        if ($roles->isEmpty()) {
            return new OperationResult(
                isSuccessful: false,
                message: 'Rol no válido'
            );
        }

        try {
            DB::transaction(function () use ($data, $email, $emailDomain, $roles) {
                $user = User::create([
                    'nombre' => trim($data->fullName),
                    'email' => $email,
                    'email_id' => $emailDomain->id,
                    'contrasena' => Hash::make($data->password),
                    'ci' => $data->ci,
                    'activo' => true,
                ]);

                $roleIds = $roles->pluck('id')->toArray();
                $user->roles()->attach($roleIds, [
                    'activo' => true,
                    'fecha_asignacion' => now(),
                ]);

                DB::table('registro_auditoria')->insert([
                    'usuario_id' => auth()->user()->id,
                    'accion' => 'REGISTRAR_USUARIO',
                    'entidad_tipo' => 'usuario',
                    'entidad_id' => $user->id,
                    'detalles' => json_encode([
                        'nombre' => $data->fullName,
                        'email' => $email,
                        'ci' => $data->ci,
                        'roles_asignados' => $roles->pluck('nombre')->toArray(),
                    ]),
                    'fecha' => now(),
                ]);
            });

            return new OperationResult(
                isSuccessful: true,
                message: 'Usuario registrado correctamente'
            );

        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return new OperationResult(
                isSuccessful: false,
                message: 'El correo o CI ya está registrado'
            );
        } catch (\Throwable $e) {
            return new OperationResult(
                isSuccessful: false,
                message: 'Error al registrar usuario: ' . $e->getMessage()
            );
        }
    }

    /**
     * Updates roles of a specific user. Only for admin use.
     *
     * @param int $userId
     * @param UserRolesData $data
     * @return OperationResult
     */
    public function updateUserRoles(int $userId, UserRolesData $data): OperationResult
    {
        if (auth()->id() === $userId) {
            return new OperationResult(
                isSuccessful: false,
                message: 'No puede cambiar sus propios roles'
            );
        }

        $user = User::find($userId);

        if (!$user) {
            return new OperationResult(
                isSuccessful: false,
                message: 'Usuario no encontrado'
            );
        }

        $roleNames = array_map(fn($r) => strtoupper(trim($r)), $data->roles);
        $roles = Role::whereIn('nombre', $roleNames)->get();

        if ($roles->isEmpty()) {
            return new OperationResult(
                isSuccessful: false,
                message: 'Rol no válido'
            );
        }

        try {
            DB::transaction(function () use ($user, $roles) {
                $roleIds = $roles->pluck('id')->toArray();

                $user->roles()->syncWithPivotValues($roleIds, [
                    'activo' => true,
                    'fecha_asignacion' => now(),
                ]);

                DB::table('registro_auditoria')->insert([
                    'usuario_id' => $user->id,
                    'accion' => 'MODIFICAR_ROLES',
                    'entidad_tipo' => 'usuario',
                    'entidad_id' => $user->id,
                    'detalles' => json_encode([
                        'roles_asignados' => $roles->pluck('nombre')->toArray(),
                    ]),
                    'fecha' => now(),
                ]);
            });

            return new OperationResult(
                isSuccessful: true,
                message: 'Roles actualizados correctamente'
            );
        } catch (\Throwable $e) {
            return new OperationResult(
                isSuccessful: false,
                message: 'Error al actualizar roles: ' . $e->getMessage()
            );
        }
    }

    /**
     * Updates personal data (name, CI, password) of the authenticated user.
     *
     * @param UserPersonalData $data
     * @return OperationResult
     */
    public function updatePersonalData(UserPersonalData $data): OperationResult
    {
        $user = auth()->user();

        try {
            DB::transaction(function () use ($user, $data) {
                $user->nombre = trim($data->fullName);

                if (!empty($data->ci)) {
                    $user->ci = trim($data->ci);
                }

                if (!empty($data->newPassword)) {
                    $user->contrasena = Hash::make($data->newPassword);
                }

                $user->save();

                DB::table('registro_auditoria')->insert([
                    'usuario_id' => $user->id,
                    'accion' => 'MODIFICAR_DATOS_PERSONALES',
                    'entidad_tipo' => 'usuario',
                    'entidad_id' => $user->id,
                    'detalles' => json_encode([
                        'nombre' => $data->fullName,
                        'ci' => $data->ci,
                        'cambio_password' => !empty($data->newPassword),
                    ]),
                    'fecha' => now(),
                ]);
            });

            return new OperationResult(
                isSuccessful: true,
                message: 'Datos actualizados correctamente'
            );

        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return new OperationResult(
                isSuccessful: false,
                message: 'El CI ya está registrado'
            );
        } catch (\Throwable $e) {
            return new OperationResult(
                isSuccessful: false,
                message: 'Error al actualizar datos: ' . $e->getMessage()
            );
        }
    }

    /**
     * Registers a new exam with room assignments and rules.
     *
     * @param ExamRegistrationData $data
     * @return OperationResult
     */
    public function registerExam(ExamRegistrationData $data, ?int $auditUserId = null): OperationResult
    {
        try {
            DB::transaction(function () use ($data, $auditUserId) {
                $now = now();

                // Validate course group exists
                $courseGroup = CourseGroup::find($data->courseGroupId);
                if (!$courseGroup) {
                    throw new \Exception("El grupo de materia con ID {$data->courseGroupId} no existe.");
                }

                // Validate exam type exists
                $examType = ExamType::find($data->examTypeId);
                if (!$examType) {
                    throw new \Exception("El tipo de examen con ID {$data->examTypeId} no existe.");
                }

                // Resolve or create rooms (standard catalog room or custom manual room)
                $resolvedRooms = [];
                foreach ($data->rooms as $roomInput) {
                    if (!empty($roomInput->roomId)) {
                        $roomModel = Room::find($roomInput->roomId);
                        if (!$roomModel) {
                            throw new \Exception("Una o más aulas seleccionadas no existen.");
                        }
                    } else {
                        $customName = trim((string) ($roomInput->customRoomName ?? ''));
                        if ($customName === '') {
                            throw new \Exception("Cada aula debe tener un identificador o nombre válido.");
                        }

                        $requestedCap = max(
                            1,
                            (int) ($roomInput->customRoomCapacity
                                ?? $roomInput->assignedCapacity
                                ?? max(count($roomInput->students), 1))
                        );

                        $roomModel = Room::whereRaw('LOWER(nombre) = ?', [mb_strtolower($customName)])->first();
                        if (!$roomModel) {
                            $roomModel = Room::create([
                                'nombre' => $customName,
                                'capacidad' => $requestedCap,
                                'activo' => true,
                            ]);
                        }
                    }

                    $resolvedRooms[] = [
                        'room' => $roomModel,
                        'students' => $roomInput->students,
                        'auxiliarId' => $roomInput->auxiliarId,
                        'assignedCapacity' => $roomInput->assignedCapacity,
                    ];
                }

                // Validate exam type ID
                if (empty($data->examTypeId)) {
                    throw new \Exception("El tipo de examen es requerido.");
                }

                // Check for duplicate exam (same course group, exam type, and date)
                $allGroupIds = array_unique(array_filter(array_merge([$data->courseGroupId], $data->courseGroupIds ?? [])));

                $existingExam = Exam::where(function ($query) use ($allGroupIds) {
                        $query->whereIn('materia_grupo_id', $allGroupIds);
                        if (\Illuminate\Support\Facades\Schema::hasColumn('examen', 'materia_grupo_ids')) {
                            foreach ($allGroupIds as $gid) {
                                $query->orWhereJsonContains('materia_grupo_ids', $gid);
                            }
                        }
                    })
                    ->where('tipo_examen_id', $data->examTypeId)
                    ->where('fecha', $data->date)
                    ->where('activo', true)
                    ->first();

                if ($existingExam) {
                    throw new \Exception("Ya existe un examen programado para esta materia, tipo y fecha.");
                }

                // Calculate end time (custom end time or start + 1:30h)
                $endTime = $data->endTime && trim($data->endTime) !== ''
                    ? \Carbon\Carbon::parse($data->endTime)->format('H:i')
                    : \Carbon\Carbon::parse($data->startTime)->addMinutes(90)->format('H:i');

                // Get default status: AUSENTE
                $ausenteStatus = ExamStudentStatus::where('nombre', 'AUSENTE')->first();
                if (!$ausenteStatus) {
                    throw new \Exception("El estado 'AUSENTE' no está configurado en el sistema.");
                }

                // Create exam
                $examAttributes = [
                    'materia_grupo_id' => $data->courseGroupId,
                    'tipo_examen_id' => $data->examTypeId,
                    'fecha' => $data->date,
                    'hora_inicio' => $data->startTime,
                    'hora_fin' => $endTime,
                    'activo' => true,
                ];
                if (\Illuminate\Support\Facades\Schema::hasColumn('examen', 'materia_grupo_ids')) {
                    $examAttributes['materia_grupo_ids'] = $allGroupIds;
                }

                $exam = Exam::create($examAttributes);

                if (!$exam || !$exam->id) {
                    throw new \Exception("No se pudo crear el examen.");
                }

                // Validate student IDs exist in database
                $allStudentIds = [];
                foreach ($data->rooms as $room) {
                    $allStudentIds = array_merge($allStudentIds, $room->students);
                }
                $existingStudents = User::whereIn('id', array_unique($allStudentIds))->count();
                if ($existingStudents !== count(array_unique($allStudentIds))) {
                    throw new \Exception("Uno o más estudiantes no existen en la base de datos.");
                }

                // Assign rooms with students and assistants
                $auxiliarIds = $data->auxiliarIds ?? [];
                $numAux = count($auxiliarIds);
                $numRooms = count($resolvedRooms);

                foreach ($resolvedRooms as $index => $resolved) {
                    $roomModel = $resolved['room'];
                    $students = $resolved['students'];
                    $assignedCap = $resolved['assignedCapacity'] !== null && $resolved['assignedCapacity'] > 0
                        ? (int) $resolved['assignedCapacity']
                        : count($students);

                    $roomAuxId = $resolved['auxiliarId']
                        ?? ($numAux > 0 ? $auxiliarIds[$index % $numAux] : null);

                    $examRoom = ExamRoom::create([
                        'examen_id' => $exam->id,
                        'aula_id' => $roomModel->id,
                        'cupo_asignado' => $assignedCap,
                        'auxiliar_id' => $roomAuxId,
                    ]);
                    
                    $roomAuxiliarIds = $roomAuxId !== null
                        ? [(int) $roomAuxId]
                        : [];

                    if ($numAux > $numRooms) {
                        for ($i = $index + $numRooms; $i < $numAux; $i += $numRooms) {
                            $roomAuxiliarIds[] = (int) $auxiliarIds[$i];
                        }
                    }

                foreach (array_unique($roomAuxiliarIds) as $auxiliarId) {
                    $examRoom->assistantAssignments()->insert([
                        'examen_id' => $exam->id,
                        'aula_id' => $roomModel->id,
                        'auxiliar_id' => $auxiliarId,
                    ]);
                }

                // Assign students to this room
                foreach ($students as $studentId) {
                    ExamStudent::create([
                        'examen_id' => $exam->id,
                        'usuario_id' => $studentId,
                        'aula_id' => $roomModel->id,
                        'estado_id' => $ausenteStatus->id,
                        'observaciones' => null,
                    ]);
                }
            }

                // Create general rules
                foreach ($data->generalRules as $rule) {
                    ExamRule::create([
                        'examen_id' => $exam->id,
                        'descripcion' => $rule,
                    ]);
                }

                // Create student-specific rules (normas particulares)
                foreach ($data->studentRules as $studentRule) {
                    ExamStudent::where('examen_id', $exam->id)
                        ->where('usuario_id', $studentRule->studentId)
                        ->update([
                            'norma_particular' => $studentRule->rule,
                        ]);
                }

                // Audit
                if ($auditUserId) {
                    DB::table('registro_auditoria')->insert([
                        'usuario_id' => $auditUserId,
                        'accion' => 'PROGRAMAR_EXAMEN',
                        'entidad_tipo' => 'examen',
                        'entidad_id' => $exam->id,
                        'detalles' => json_encode([
                            'course_group_id' => $data->courseGroupId,
                            'exam_type_id' => $data->examTypeId,
                            'date' => $data->date,
                            'start_time' => $data->startTime,
                            'end_time' => $endTime,
                            'rooms_count' => count($data->rooms),
                            'general_rules_count' => count($data->generalRules),
                            'student_rules_count' => count($data->studentRules),
                        ]),
                        'fecha' => $now,
                    ]);
                }
            });

            return new OperationResult(
                isSuccessful: true,
                message: 'Examen programado correctamente'
            );
        } catch (\Throwable $e) {
            Log::error('Error registering exam: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . ' - Trace: ' . $e->getTraceAsString());
            return new OperationResult(
                isSuccessful: false,
                message: 'Error al programar el examen: ' . $e->getMessage()
            );
        }
    }

    /**
     * Retrieves all available (non-reserved) rooms for a specific date and time.
     * A room is unavailable if it has an exam that overlaps with the given time slot.
     *
     * @param string $date
     * @param string $startTime
     * @return array<RoomSummary>
     */
    public function getAvailableRooms(string $date, string $startTime, ?string $customEndTime = null): array
    {
        $endTime = $customEndTime && trim($customEndTime) !== ''
            ? \Carbon\Carbon::parse($customEndTime)->format('H:i')
            : \Carbon\Carbon::parse($startTime)->addMinutes(90)->format('H:i');

        // Find rooms that have exams overlapping with the requested time slot
        $reservedRoomIds = ExamRoom::whereHas('exam', function ($query) use ($date, $startTime, $endTime) {
            $query->where('fecha', $date)
                ->where('hora_inicio', '<', $endTime)
                ->where('hora_fin', '>', $startTime);
        })->pluck('aula_id');

        return Room::whereNotIn('id', $reservedRoomIds)
            ->orderBy('capacidad', 'asc')
            ->get()
            ->map(fn(Room $room) => new RoomSummary(
                roomId: (string) $room->id,
                roomName: (string) $room->nombre,
                capacity: (int) $room->capacidad,
            ))->all();
    }

    /**
     * Retrieves all active exams for a specific course group with their assigned rooms.
     *
     * @param int $courseGroupId
     * @return array<ExamSummary>
     */
    public function getExamsByCourseGroup(int $courseGroupId): array
    {
        // Include shared exams only when the invited teacher has explicitly accepted the invitation
        $acceptedSharedExamIds = $this->getAcceptedSharedExamIdsForGroup($courseGroupId);

        return Exam::with(['examType', 'rooms'])
            ->where(function ($query) use ($courseGroupId, $acceptedSharedExamIds) {
                $query->where('materia_grupo_id', $courseGroupId);
                if (\Illuminate\Support\Facades\Schema::hasColumn('examen', 'materia_grupo_ids')) {
                    $query->orWhereJsonContains('materia_grupo_ids', $courseGroupId);
                }
                if (!empty($acceptedSharedExamIds)) {
                    $query->orWhereIn('id', $acceptedSharedExamIds);
                }
            })
            ->where('activo', true)
            ->orderBy('fecha', 'asc')
            ->get()
            ->map(fn(Exam $exam) => new ExamSummary(
                examId: (string) $exam->id,
                courseGroupId: (string) $exam->materia_grupo_id,
                examType: (string) ($exam->examType?->nombre ?? ''),
                date: $exam->fecha->format('Y-m-d'),
                startTime: (string) $exam->hora_inicio,
                endTime: (string) $exam->hora_fin,
                rooms: $exam->rooms->map(fn(Room $room) => new ExamRoomSummary(
                    roomId: (string) $room->pivot->aula_id,
                    roomName: (string) $room->nombre,
                    assignedCapacity: (int) $room->pivot->cupo_asignado,
                    assistantId: $room->pivot->auxiliar_id ? (int) $room->pivot->auxiliar_id : null,
                ))->toArray(),
            ))->all();
    }

    /**
     * Returns exam IDs where the given course group joined via an accepted shared exam invitation.
     *
     * @return array<int>
     */
    private function getAcceptedSharedExamIdsForGroup(int $courseGroupId): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('examen_invitacion')) {
            return [];
        }

        $query = ExamInvitation::query();
        if (\Illuminate\Support\Facades\Schema::hasColumn('examen_invitacion', 'estado')) {
            $query->where('estado', 'ACEPTADO');
        } elseif (\Illuminate\Support\Facades\Schema::hasColumn('examen_invitacion', 'materia_grupo_id')) {
            $query->whereNotNull('materia_grupo_id');
        } else {
            return [];
        }

        return $query->get()
            ->filter(function (ExamInvitation $inv) use ($courseGroupId): bool {
                if ((int) ($inv->materia_grupo_id ?? 0) === $courseGroupId) {
                    return true;
                }
                if (!empty($inv->materia_grupo_ids)) {
                    $decoded = is_array($inv->materia_grupo_ids)
                        ? $inv->materia_grupo_ids
                        : json_decode((string) $inv->materia_grupo_ids, true);
                    if (is_array($decoded) && in_array($courseGroupId, array_map('intval', $decoded), true)) {
                        return true;
                    }
                }
                return false;
            })
            ->pluck('examen_id')
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Retrieves all active exams with their course and assigned control rooms.
     * The authenticated user's ID is used to calculate room-level access.
     *
     * @return array<AllExamSummary>
     */
    public function getAllExams(): array
    {
        $authenticatedUserId = (int) auth()->id();

        return Exam::with([
                'courseGroup.course',
                'examType',
                'rules',
                'examRooms.room',
                'controlPointSessions' => fn($query) => $query
                    ->where('activo', true)
                    ->with('user'),
            ])
            ->where('activo', true)
            ->orderBy('fecha', 'asc')
            ->orderBy('hora_inicio', 'asc')
            ->get()
            ->map(function (Exam $exam) use ($authenticatedUserId) {
                $isExamTeacher = (int) ($exam->courseGroup?->docente_id ?? 0) === $authenticatedUserId;
                $isExamAssistant = ExamRoom::where('examen_id', $exam->id)->assignedToAssistant($authenticatedUserId)->exists();
                $canInteract = $isExamTeacher || $isExamAssistant;
                $activeSessions = $exam->controlPointSessions->groupBy('aula_id');

                $rooms = $exam->examRooms
                    ->map(function (ExamRoom $examRoom) use (
                         $activeSessions,
                         $authenticatedUserId,
                         $canInteract
                    ) {
                        $roomSessions = $activeSessions->get($examRoom->aula_id, collect());
                        $mySession = $roomSessions->first(
                            fn (ExamControlPointSession $session) =>
                                (int) $session->usuario_id === $authenticatedUserId
                        );
                        $primarySession = $mySession ?? $roomSessions->first();

                        return new AllExamRoomSummary(
                            roomId: (string) $examRoom->aula_id,
                            roomName: (string) ($examRoom->room?->nombre ?? ''),
                            assistantId: $examRoom->auxiliar_id !== null
                                ? (int) $examRoom->auxiliar_id
                                : null,
                            canInteract: $canInteract,
                            currentOperatorId: $primarySession?->usuario_id !== null
                                ? (int) $primarySession->usuario_id
                                : null,
                            currentOperatorName: $primarySession?->user?->nombre,
                            occupiedSince: $primarySession?->inicio?->toIso8601String(),
                            occupiedByMe: $mySession !== null,
                            occupiedOperators: $roomSessions
                                ->map(fn (ExamControlPointSession $session) => [
                                    'user_id' => (int) $session->usuario_id,
                                    'full_name' => $session->user?->nombre,
                                    'since' => $session->inicio?->toIso8601String(),
                                ])
                                ->values()
                                ->all(),
                        );
                    })
                    ->values()
                    ->all();

                return new AllExamSummary(
                    examId: (string) $exam->id,
                    courseGroupId: (string) $exam->materia_grupo_id,
                    subjectName: (string) ($exam->courseGroup?->course?->nombre ?? ''),
                    group: (string) ($exam->courseGroup?->grupo ?? ''),
                    examType: (string) ($exam->examType?->nombre ?? ''),
                    date: $exam->fecha?->format('Y-m-d') ?? '',
                    startTime: (string) $exam->hora_inicio,
                    endTime: (string) $exam->hora_fin,
                    rooms: $rooms,
                    generalRules: $exam->rules
                        ->pluck('descripcion')
                        ->values()
                        ->all(),
                    canInteract: $canInteract,
                );
            })
            ->all();
    }

    /**
     * Obtiene los exámenes activos asignados al usuario autenticado.
     * Un examen estará disponible cuando el usuario sea el docente
     * responsable de la materia o un auxiliar asignado a una de sus aulas.
     *
     * @return array<AllExamSummary>
     */
    public function getAssignedExamsForReports(): array
    {
        $authenticatedUserId = (int) auth()->id();

        return Exam::with([
                'courseGroup.course',
                'examType',
                'rules',
                'examRooms.room',
            ])
            ->where('activo', true)
            ->where(function ($query) use ($authenticatedUserId) {
                $query
                    ->whereHas('courseGroup', function ($courseQuery) use ($authenticatedUserId) {
                        $courseQuery->where('docente_id', $authenticatedUserId);
                    })
                    ->orWhereHas('examRooms', function ($roomQuery) use ($authenticatedUserId) {
                        $roomQuery->assignedToAssistant($authenticatedUserId);
                    });
            })
            ->orderBy('fecha', 'asc')
            ->orderBy('hora_inicio', 'asc')
            ->get()
            ->map(function (Exam $exam) use ($authenticatedUserId) {
                $isTeacher = (int) ($exam->courseGroup?->docente_id ?? 0)
                    === $authenticatedUserId;

                $rooms = $exam->examRooms
                    ->map(fn(ExamRoom $examRoom) => new AllExamRoomSummary(
                        roomId: (string) $examRoom->aula_id,
                        roomName: (string) ($examRoom->room?->nombre ?? ''),
                        assistantId: $examRoom->auxiliar_id !== null
                            ? (int) $examRoom->auxiliar_id
                            : null,
                        canInteract: $isTeacher ||
                            ExamRoom::where('examen_id', $examRoom->examen_id)
                                ->where('aula_id', $examRoom->aula_id)
                                ->assignedToAssistant($authenticatedUserId)
                                ->exists(),
                    ))
                    ->values()
                    ->all();

                return new AllExamSummary(
                    examId: (string) $exam->id,
                    courseGroupId: (string) $exam->materia_grupo_id,
                    subjectName: (string) ($exam->courseGroup?->course?->nombre ?? ''),
                    group: (string) ($exam->courseGroup?->grupo ?? ''),
                    examType: (string) ($exam->examType?->nombre ?? ''),
                    date: $exam->fecha?->format('Y-m-d') ?? '',
                    startTime: (string) $exam->hora_inicio,
                    endTime: (string) $exam->hora_fin,
                    rooms: $rooms,
                    generalRules: $exam->rules
                        ->pluck('descripcion')
                        ->values()
                        ->all(),
                );
            })
            ->all();
    }

    /**
     * Checks a student's eligibility and exam room assignment without
     * registering an entry or changing any exam status.
     */
    public function checkExamAccess(string $identifier, int $examId, int $roomId): ExamAccessResult
    {
        $student = $this->findStudentBySisOrCi($identifier);

        if ($student === null) {
            return new ExamAccessResult(
                isSuccessful: false,
                data: [
                    'student' => null,
                    'access' => [
                        'result' => 'ESTUDIANTE NO ENCONTRADO',
                        'assigned_room_id' => null,
                        'assigned_room_name' => null,
                        'check_in_time' => null,
                    ],
                    'expulsion_history' => [],
                ],
                message: 'No se encontró un estudiante con el SIS o CI proporcionado.',
                httpStatus: 404,
            );
        }

        $exam = Exam::with('courseGroup')->find($examId);

        if ($exam === null) {
            return new ExamAccessResult(
                isSuccessful: false,
                data: [],
                message: 'El examen no existe.',
                httpStatus: 404,
            );
        }

        $studentData = [
            'user_id' => (int) $student->usuario_id,
            'codigo_sis' => (string) $student->codigo_sis,
            'ci' => (string) ($student->user?->ci ?? ''),
            'full_name' => (string) ($student->user?->nombre ?? ''),
        ];

        $expulsionHistory = $this->getStudentExpulsionHistory((int) $student->usuario_id);

        $examStudent = ExamStudent::with(['room', 'status'])
            ->where('examen_id', $examId)
            ->where('usuario_id', $student->usuario_id)
            ->first();

        if ($examStudent !== null) {
            $authenticatedUserId = (int) auth()->id();
            $isExamTeacher = (int) ($exam->courseGroup?->docente_id ?? 0) === $authenticatedUserId;
            $isAssignedAssistant = ExamRoom::where('examen_id', $examId)
                ->assignedToAssistant($authenticatedUserId)
                ->exists();

            if (!$isExamTeacher && !$isAssignedAssistant) {
                return new ExamAccessResult(
                    isSuccessful: false,
                    data: [],
                    message: 'No tiene permiso para validar el ingreso en este examen.',
                    httpStatus: 403,
                );
            }
        }

        // An exceptional entry or a previous normal entry takes precedence
        // over the current enrollment status: the student already entered
        // this specific exam.
        if ($examStudent !== null
            && ($examStudent->status?->nombre === 'PRESENTE'
                || $examStudent->status?->nombre === 'INGRESO EXCEPCIONAL'
                || $examStudent->hora_ingreso !== null)) {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'YA REGISTRÓ INGRESO',
                        'assigned_room_id' => $examStudent->aula_id !== null
                            ? (int) $examStudent->aula_id
                            : null,
                        'assigned_room_name' => $examStudent->room?->nombre,
                        'check_in_time' => $examStudent->hora_ingreso?->toDateTimeString(),
                        'norma_particular' => $examStudent->norma_particular,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante ya registró su ingreso.',
            );
        }

        $enrollment = StudentCourseEnrollment::with('enrollmentStatus')
            ->where('usuario_id', $student->usuario_id)
            ->where('materia_grupo_id', $exam->materia_grupo_id)
            ->first();

        if ($enrollment === null) {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'INHABILITADO',
                        'ineligibility_reason' => 'El estudiante no está inscrito en la materia del examen.',
                        'assigned_room_id' => null,
                        'assigned_room_name' => null,
                        'check_in_time' => null,
                        'norma_particular' => $examStudent?->norma_particular,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante no está inscrito en la materia del examen.',
            );
        }

        $enrollmentStatus = $enrollment->enrollmentStatus;

        if ($enrollmentStatus?->nombre === 'INHABILITADO') {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'INHABILITADO',
                        'ineligibility_reason' => $enrollment->motivo_inhabilitacion,
                        'assigned_room_id' => null,
                        'assigned_room_name' => null,
                        'check_in_time' => null,
                        'norma_particular' => $examStudent?->norma_particular,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante está inhabilitado.',
            );
        }

        if ($examStudent === null) {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'NO FIGURA EN EL EXAMEN',
                        'assigned_room_id' => null,
                        'assigned_room_name' => null,
                        'check_in_time' => null,
                        'norma_particular' => null,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante no figura en el examen.',
            );
        }

        $assignedRoomId = $examStudent->aula_id !== null
            ? (int) $examStudent->aula_id
            : null;
        $assignedRoomName = $examStudent->room?->nombre;
        $checkInTime = $examStudent->hora_ingreso?->toDateTimeString();

        if ($examStudent->status?->nombre === 'PRESENTE' || $examStudent->hora_ingreso !== null) {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'YA REGISTRÓ INGRESO',
                        'assigned_room_id' => $assignedRoomId,
                        'assigned_room_name' => $assignedRoomName,
                        'check_in_time' => $checkInTime,
                        'norma_particular' => $examStudent->norma_particular,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante ya registró su ingreso.',
            );
        }

        if ($assignedRoomId !== $roomId) {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'AULA INCORRECTA',
                        'assigned_room_id' => $assignedRoomId,
                        'assigned_room_name' => $assignedRoomName,
                        'check_in_time' => null,
                        'norma_particular' => $examStudent->norma_particular,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante pertenece a otra aula.',
            );
        }

        $presentStatusId = ExamStudentStatus::where('nombre', 'PRESENTE')->value('id');

        if ($presentStatusId === null) {
            return new ExamAccessResult(
                isSuccessful: false,
                data: [],
                message: "El estado 'PRESENTE' no está configurado en el sistema.",
                httpStatus: 500,
            );
        }

        $entryResult = DB::transaction(function () use ($examId, $student, $presentStatusId, $roomId) {
            $lockedExamStudent = ExamStudent::where('examen_id', $examId)
                ->where('usuario_id', $student->usuario_id)
                ->lockForUpdate()
                ->first();

            if ($lockedExamStudent === null) {
                return [
                    'alreadyRegistered' => false,
                    'checkInTime' => null,
                ];
            }

            if ($lockedExamStudent->hora_ingreso !== null || $lockedExamStudent->estado_id === $presentStatusId) {
                return [
                    'alreadyRegistered' => true,
                    'checkInTime' => $lockedExamStudent->hora_ingreso?->toDateTimeString(),
                ];
            }

            $entryTime = now();

            DB::table('examen_estudiante')
                ->where('examen_id', $examId)
                ->where('usuario_id', $student->usuario_id)
                ->where('aula_id', $roomId)
                ->update([
                    'estado_id' => $presentStatusId,
                    'hora_ingreso' => $entryTime,
                    'updated_at' => $entryTime,
                ]);

            DB::table('registro_acceso_examen')->insert([
                'exam_id' => $examId,
                'aula_id' => $roomId,
                'user_id_estudiante' => $student->usuario_id,
                'user_id_operador' => auth()->id(),
                'fecha' => $entryTime->toDateString(),
                'hora' => $entryTime->toTimeString(),
                'resultado' => 'PERMITIDO',
                'observacion' => null,
                'created_at' => $entryTime,
                'updated_at' => $entryTime,
            ]);

            return [
                'alreadyRegistered' => false,
                'checkInTime' => $entryTime->toDateTimeString(),
            ];
        });

        if ($entryResult['alreadyRegistered']) {
            return new ExamAccessResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'access' => [
                        'result' => 'YA REGISTRÓ INGRESO',
                        'assigned_room_id' => $assignedRoomId,
                        'assigned_room_name' => $assignedRoomName,
                        'check_in_time' => $entryResult['checkInTime'],
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante ya registró su ingreso.',
            );
        }

        return new ExamAccessResult(
            isSuccessful: true,
            data: [
                'student' => $studentData,
                'access' => [
                    'result' => 'HABILITADO',
                    'assigned_room_id' => $assignedRoomId,
                    'assigned_room_name' => $assignedRoomName,
                    'check_in_time' => $entryResult['checkInTime'],
                    'norma_particular' => $examStudent->norma_particular,
                ],
                'expulsion_history' => $expulsionHistory,
            ],
            message: 'Estudiante habilitado para ingresar.',
        );
    }

    private function findStudentBySisOrCi(string $identifier): ?Student
    {
        $students = collect();

        if (ctype_digit($identifier)) {
            $student = Student::with('user')
                ->where('codigo_sis', (int) $identifier)
                ->first();

            if ($student !== null) {
                $students->push($student);
            }
        }

        $studentsByCi = Student::with('user')
            ->whereHas('user', fn($query) => $query->where('ci', $identifier))
            ->get();

        $students = $students
            ->merge($studentsByCi)
            ->unique('usuario_id')
            ->values();

        return $students->count() === 1 ? $students->first() : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getStudentExpulsionHistory(int $userId): array
    {
        $expelledStatusId = ExamStudentStatus::where('nombre', 'EXPULSADO')->value('id');

        if ($expelledStatusId === null) {
            return [];
        }

        return ExamStudent::with(['exam.courseGroup.course', 'exam.examType', 'room'])
            ->where('usuario_id', $userId)
            ->where('estado_id', $expelledStatusId)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn(ExamStudent $examStudent) => (new ExpulsionHistoryItem(
                examId: (string) $examStudent->exam_id,
                subjectName: (string) ($examStudent->exam?->courseGroup?->course?->nombre ?? ''),
                group: (string) ($examStudent->exam?->courseGroup?->grupo ?? ''),
                academicTerm: (string) ($examStudent->exam?->courseGroup?->gestion ?? ''),
                examType: (string) ($examStudent->exam?->examType?->nombre ?? ''),
                date: $examStudent->exam?->fecha?->format('Y-m-d'),
                roomName: $examStudent->room?->nombre,
                reason: $examStudent->motivo_expulsion,
            ))->toArray())
            ->values()
            ->all();
    }

    /**
     * Stores an observation for a student already assigned to an exam.
     * Only the exam teacher or the assistant assigned to the student's room
     * can update this field.
     */
    public function storeExamStudentObservation(
        string $identifier,
        int $examId,
        string $observation,
    ): ExamStudentObservationResult {
        $student = $this->findStudentBySisOrCi(trim($identifier));

        if ($student === null) {
            return new ExamStudentObservationResult(
                isSuccessful: false,
                data: [],
                message: 'No se encontró un estudiante con el SIS o CI proporcionado.',
                httpStatus: 404,
            );
        }

        $exam = Exam::with('courseGroup')->find($examId);

        if ($exam === null) {
            return new ExamStudentObservationResult(
                isSuccessful: false,
                data: [],
                message: 'El examen no existe.',
                httpStatus: 404,
            );
        }

        $enrollment = StudentCourseEnrollment::with('enrollmentStatus')
            ->where('usuario_id', $student->usuario_id)
            ->where('materia_grupo_id', $exam->materia_grupo_id)
            ->first();

        if ($enrollment === null) {
            return new ExamStudentObservationResult(
                isSuccessful: false,
                data: [],
                message: 'El estudiante no está inscrito en la materia del examen.',
                httpStatus: 422,
            );
        }

        if ($enrollment->enrollmentStatus?->nombre !== 'HABILITADO') {
            return new ExamStudentObservationResult(
                isSuccessful: false,
                data: [
                    'status' => $enrollment->enrollmentStatus?->nombre,
                    'ineligibility_reason' => $enrollment->motivo_inhabilitacion,
                ],
                message: 'Solo se pueden registrar observaciones para estudiantes habilitados.',
                httpStatus: 422,
            );
        }

        $examStudent = ExamStudent::where('examen_id', $examId)
            ->where('usuario_id', $student->usuario_id)
            ->first();

        if ($examStudent === null) {
            return new ExamStudentObservationResult(
                isSuccessful: false,
                data: [],
                message: 'El estudiante no figura en el examen.',
                httpStatus: 404,
            );
        }

        $authenticatedUserId = (int) auth()->id();
        $isExamTeacher = (int) ($exam->courseGroup?->docente_id ?? 0) === $authenticatedUserId;
        $isAssignedAssistant = ExamRoom::where('examen_id', $examId)
            ->assignedToAssistant($authenticatedUserId)
            ->exists();

        if (!$isExamTeacher && !$isAssignedAssistant) {
            return new ExamStudentObservationResult(
                isSuccessful: false,
                data: [],
                message: 'No tiene permiso para registrar observaciones en este examen.',
                httpStatus: 403,
            );
        }

        $cleanObservation = trim($observation);

        DB::table('examen_estudiante')
            ->where('examen_id', $examId)
            ->where('usuario_id', $student->usuario_id)
            ->update([
                'observaciones' => $cleanObservation,
                'updated_at' => now(),
            ]);

        return new ExamStudentObservationResult(
            isSuccessful: true,
            data: [
                'student' => [
                    'user_id' => (int) $student->usuario_id,
                    'codigo_sis' => (string) $student->codigo_sis,
                    'ci' => (string) ($student->user?->ci ?? ''),
                    'full_name' => (string) ($student->user?->nombre ?? ''),
                ],
                'exam_id' => $examId,
                'observation' => $cleanObservation,
                'updated_at' => now()->toIso8601String(),
            ],
            message: 'Observación registrada correctamente.',
        );
    }

    /**
     * Registers an exceptional entry for an ineligible student already
     * assigned to an exam. The operation also records the entry time.
     */
    public function registerExceptionalEntry(
        string $identifier,
        int $examId,
        string $observation,
    ): ExceptionalEntryResult {
        $student = $this->findStudentBySisOrCi(trim($identifier));

        if ($student === null) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [],
                message: 'No se encontró un estudiante con el SIS o CI proporcionado.',
                httpStatus: 404,
            );
        }

        $exam = Exam::with('courseGroup')->find($examId);

        if ($exam === null) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [],
                message: 'El examen no existe.',
                httpStatus: 404,
            );
        }

        $enrollment = StudentCourseEnrollment::with('enrollmentStatus')
            ->where('usuario_id', $student->usuario_id)
            ->where('materia_grupo_id', $exam->materia_grupo_id)
            ->first();

        if ($enrollment === null) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [],
                message: 'El estudiante no está inscrito en la materia del examen.',
                httpStatus: 422,
            );
        }

        if ($enrollment->enrollmentStatus?->nombre !== 'INHABILITADO') {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [
                    'status' => $enrollment->enrollmentStatus?->nombre,
                ],
                message: 'El ingreso excepcional solo aplica a estudiantes inhabilitados.',
                httpStatus: 422,
            );
        }

        $examStudent = ExamStudent::where('examen_id', $examId)
            ->where('usuario_id', $student->usuario_id)
            ->first();

        if ($examStudent === null) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [],
                message: 'El estudiante no figura en el examen.',
                httpStatus: 404,
            );
        }

        $authenticatedUserId = (int) auth()->id();
        $isExamTeacher = (int) ($exam->courseGroup?->docente_id ?? 0) === $authenticatedUserId;
        $isAssignedAssistant = ExamRoom::where('examen_id', $examId)
            ->assignedToAssistant($authenticatedUserId)
            ->exists();

        if (!$isExamTeacher && !$isAssignedAssistant) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [],
                message: 'No tiene permiso para registrar un ingreso excepcional en este examen.',
                httpStatus: 403,
            );
        }

        if ($examStudent->hora_ingreso !== null
            || in_array($examStudent->status?->nombre, ['PRESENTE', 'INGRESO EXCEPCIONAL'], true)) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [
                    'check_in_time' => $examStudent->hora_ingreso?->toDateTimeString(),
                ],
                message: 'El estudiante ya tiene un ingreso registrado en este examen.',
                httpStatus: 409,
            );
        }

        $exceptionalStatusId = ExamStudentStatus::where('nombre', 'INGRESO EXCEPCIONAL')->value('id');

        if ($exceptionalStatusId === null) {
            return new ExceptionalEntryResult(
                isSuccessful: false,
                data: [],
                message: "El estado 'INGRESO EXCEPCIONAL' no está configurado en el sistema.",
                httpStatus: 500,
            );
        }

        $cleanObservation = trim($observation);
        $entryTime = now();

        DB::transaction(function () use ($examStudent, $exceptionalStatusId, $cleanObservation, $entryTime, $authenticatedUserId) {
            DB::table('examen_estudiante')
                ->where('examen_id', $examStudent->examen_id)
                ->where('usuario_id', $examStudent->usuario_id)
                ->update([
                    'estado_id' => $exceptionalStatusId,
                    'observaciones' => $cleanObservation,
                    'hora_ingreso' => $entryTime,
                    'updated_at' => $entryTime,
                ]);

            DB::table('registro_acceso_examen')->insert([
                'exam_id' => $examStudent->examen_id,
                'aula_id' => $examStudent->aula_id,
                'user_id_estudiante' => $examStudent->usuario_id,
                'user_id_operador' => $authenticatedUserId,
                'fecha' => $entryTime->toDateString(),
                'hora' => $entryTime->toTimeString(),
                'resultado' => 'EXCEPCION',
                'observacion' => $cleanObservation,
                'created_at' => $entryTime,
                'updated_at' => $entryTime,
            ]);
        });

        return new ExceptionalEntryResult(
            isSuccessful: true,
            data: [
                'student' => [
                    'user_id' => (int) $student->usuario_id,
                    'codigo_sis' => (string) $student->codigo_sis,
                    'ci' => (string) ($student->user?->ci ?? ''),
                    'full_name' => (string) ($student->user?->nombre ?? ''),
                ],
                'exam_id' => $examId,
                'status' => 'INGRESO EXCEPCIONAL',
                'observation' => $cleanObservation,
                'check_in_time' => $entryTime->toDateTimeString(),
            ],
            message: 'Ingreso excepcional registrado correctamente.',
        );
    }

    /**
     * Registers an expulsion for a student already assigned to an exam.
     */
    public function registerExamStudentExpulsion(
        string $identifier,
        int $examId,
        string $reason,
    ): ExamStudentExpulsionResult {
        $student = $this->findStudentBySisOrCi(trim($identifier));

        if ($student === null) {
            return new ExamStudentExpulsionResult(
                isSuccessful: false,
                data: [],
                message: 'No se encontró un estudiante con el SIS o CI proporcionado.',
                httpStatus: 404,
            );
        }

        $exam = Exam::with('courseGroup')->find($examId);

        if ($exam === null) {
            return new ExamStudentExpulsionResult(
                isSuccessful: false,
                data: [],
                message: 'El examen no existe.',
                httpStatus: 404,
            );
        }

        $examStudent = ExamStudent::with('room')
            ->where('examen_id', $examId)
            ->where('usuario_id', $student->usuario_id)
            ->first();

        if ($examStudent === null) {
            return new ExamStudentExpulsionResult(
                isSuccessful: false,
                data: [],
                message: 'El estudiante no figura en el examen.',
                httpStatus: 404,
            );
        }

        $authenticatedUserId = (int) auth()->id();
        $isExamTeacher = (int) ($exam->courseGroup?->docente_id ?? 0) === $authenticatedUserId;
        $isAssignedAssistant = ExamRoom::where('examen_id', $examId)
            ->assignedToAssistant($authenticatedUserId)
            ->exists();

        if (!$isExamTeacher && !$isAssignedAssistant) {
            return new ExamStudentExpulsionResult(
                isSuccessful: false,
                data: [],
                message: 'No tiene permiso para registrar expulsiones en este examen.',
                httpStatus: 403,
            );
        }

        $expelledStatusId = ExamStudentStatus::where('nombre', 'EXPULSADO')->value('id');

        if ($expelledStatusId === null) {
            return new ExamStudentExpulsionResult(
                isSuccessful: false,
                data: [],
                message: "El estado 'EXPULSADO' no está configurado en el sistema.",
                httpStatus: 500,
            );
        }

        if ((int) $examStudent->estado_id === (int) $expelledStatusId) {
            return new ExamStudentExpulsionResult(
                isSuccessful: false,
                data: [
                    'reason' => $examStudent->motivo_expulsion,
                ],
                message: 'El estudiante ya fue expulsado de este examen.',
                httpStatus: 409,
            );
        }

        $cleanReason = trim($reason);
        $eventTime = now();

        DB::transaction(function () use ($examStudent, $expelledStatusId, $cleanReason, $eventTime, $authenticatedUserId) {
            DB::table('examen_estudiante')
                ->where('examen_id', $examStudent->examen_id)
                ->where('usuario_id', $examStudent->usuario_id)
                ->update([
                    'estado_id' => $expelledStatusId,
                    'motivo_expulsion' => $cleanReason,
                    'updated_at' => $eventTime,
                ]);

            DB::table('registro_acceso_examen')->insert([
                'exam_id' => $examStudent->examen_id,
                'aula_id' => $examStudent->aula_id,
                'user_id_estudiante' => $examStudent->usuario_id,
                'user_id_operador' => $authenticatedUserId,
                'fecha' => $eventTime->toDateString(),
                'hora' => $eventTime->toTimeString(),
                'resultado' => 'EXPULSION',
                'observacion' => $cleanReason,
                'created_at' => $eventTime,
                'updated_at' => $eventTime,
            ]);
        });

        return new ExamStudentExpulsionResult(
            isSuccessful: true,
            data: [
                'student' => [
                    'user_id' => (int) $student->usuario_id,
                    'codigo_sis' => (string) $student->codigo_sis,
                    'ci' => (string) ($student->user?->ci ?? ''),
                    'full_name' => (string) ($student->user?->nombre ?? ''),
                ],
                'exam_id' => $examId,
                'status' => 'EXPULSADO',
                'reason' => $cleanReason,
                'room_id' => $examStudent->aula_id !== null ? (int) $examStudent->aula_id : null,
                'room_name' => $examStudent->room?->nombre,
                'event_time' => $eventTime->toDateTimeString(),
            ],
            message: 'Expulsión registrada correctamente.',
        );
    }

    /**
     * Reads the current exam status without changing the student's entry.
     */
    public function checkDuringExam(string $identifier, int $examId): DuringExamResult
    {
        $student = $this->findStudentBySisOrCi(trim($identifier));

        if ($student === null) {
            return new DuringExamResult(
                isSuccessful: false,
                data: [],
                message: 'No se encontró un estudiante con el SIS o CI proporcionado.',
                httpStatus: 404,
            );
        }

        $exam = Exam::with('courseGroup')->find($examId);

        if ($exam === null) {
            return new DuringExamResult(
                isSuccessful: false,
                data: [],
                message: 'El examen no existe.',
                httpStatus: 404,
            );
        }

        $examStudent = ExamStudent::with(['room', 'status'])
            ->where('examen_id', $examId)
            ->where('usuario_id', $student->usuario_id)
            ->first();

        $authenticatedUserId = (int) auth()->id();
        $isExamTeacher = (int) ($exam->courseGroup?->docente_id ?? 0) === $authenticatedUserId;
        $isAssignedAssistant = ExamRoom::where('examen_id', $examId)
            ->assignedToAssistant($authenticatedUserId)
            ->exists();

        if (!$isExamTeacher && !$isAssignedAssistant) {
            return new DuringExamResult(
                isSuccessful: false,
                data: [],
                message: 'No tiene permiso para consultar este examen.',
                httpStatus: 403,
            );
        }

        $studentData = [
            'user_id' => (int) $student->usuario_id,
            'codigo_sis' => (string) $student->codigo_sis,
            'ci' => (string) ($student->user?->ci ?? ''),
            'full_name' => (string) ($student->user?->nombre ?? ''),
        ];

        $expulsionHistory = $this->getStudentExpulsionHistory((int) $student->usuario_id);

        if ($examStudent === null) {
            return new DuringExamResult(
                isSuccessful: true,
                data: [
                    'student' => $studentData,
                    'exam_student' => [
                        'result' => 'NO FIGURA EN EL EXAMEN',
                        'status_id' => null,
                        'assigned_room_id' => null,
                        'assigned_room_name' => null,
                        'check_in_time' => null,
                        'norma_particular' => null,
                        'observations' => null,
                        'expulsion_reason' => null,
                    ],
                    'expulsion_history' => $expulsionHistory,
                ],
                message: 'El estudiante no figura en el examen.',
            );
        }

        $result = $examStudent->status?->nombre ?? 'AUSENTE';

        return new DuringExamResult(
            isSuccessful: true,
            data: [
                'student' => $studentData,
                'exam_student' => [
                    'result' => $result,
                    'status_id' => $examStudent->estado_id !== null
                        ? (int) $examStudent->estado_id
                        : null,
                    'assigned_room_id' => $examStudent->aula_id !== null
                        ? (int) $examStudent->aula_id
                        : null,
                    'assigned_room_name' => $examStudent->room?->nombre,
                    'check_in_time' => $examStudent->hora_ingreso?->toDateTimeString(),
                    'norma_particular' => $examStudent->norma_particular,
                    'observations' => $examStudent->observaciones,
                    'expulsion_reason' => $examStudent->motivo_expulsion,
                ],
                'expulsion_history' => $expulsionHistory,
            ],
            message: 'Estado del estudiante obtenido correctamente.',
        );
    }

    /**
     * Retrieves all active academic staff members ordered alphabetically by name.
     *
     * @return array<UserSummary>
     */
    public function getAcademicStaff(): array
    {
        return User::with(['roles' => function ($query) {
                $query->wherePivot('activo', true);
            }])
            ->where('activo', true)
            ->whereHas('roles', function ($query) {
                $query->where('rol.nombre', '!=', 'ESTUDIANTE');
            })
            ->orderBy('nombre', 'asc')
            ->get()
            ->map(fn(User $user) => new UserSummary(
                userId: (int) $user->id,
                fullName: (string) $user->nombre,
                email: (string) $user->email,
                roles: $user->roles->pluck('nombre')->toArray(),
                isActive: (bool) $user->activo,
            ))->all();
    }

    /**
     * Retrieves all course groups (materia_grupo) with optional filters.
     *
     * @param string|null $gestion
     * @param string|null $sigla
     * @return array<CourseGroupSummary>
     */
    public function getAllCourseGroups(?string $gestion = null, ?string $sigla = null): array
    {
        $query = CourseGroup::with('course')
            ->withCount('enrollments')
            ->where('activo', true);

        if ($gestion !== null) {
            $query->where('gestion', $gestion);
        }

        if ($sigla !== null) {
            $query->whereHas('course', fn($q) => $q->where('sigla', $sigla));
        }

        return $query->orderBy('id', 'asc')
            ->get()
            ->map(fn(CourseGroup $c) => new CourseGroupSummary(
                courseGroupId: (string) $c->id,
                subjectCode: (string) ($c->course?->sigla ?? ''),
                subjectName: (string) ($c->course?->nombre ?? ''),
                groupCode: (string) $c->grupo,
                academicTerm: (string) $c->gestion,
                totalEnrolled: (int) ($c->enrollments_count ?? 0),
                teacherId: $c->docente_id,
                canInteract: $c->docente_id === auth()->id(),
            ))->all();
    }

    /**
     * Retrieves all course groups assigned to a specific teacher with the enrolled student count.
     *
     * @param int $teacherId
     * @return array<CourseGroupSummary>
     */
    public function getTeacherCourses(int $teacherId, ?string $gestion = null): array
    {
        $currentUserId = auth()->id();

        $query = CourseGroup::with('course')
            ->withCount('enrollments')
            ->where('docente_id', $teacherId);

        if ($gestion !== null) {
            $query->where('gestion', $gestion);
        }

        return $query->orderBy('grupo', 'asc')
            ->get()
            ->map(fn(CourseGroup $c) => new CourseGroupSummary(
                courseGroupId: (string) $c->id,
                subjectCode: (string) ($c->course?->sigla ?? ''),
                subjectName: (string) ($c->course?->nombre ?? ''),
                groupCode: (string) $c->grupo,
                academicTerm: (string) $c->gestion,
                totalEnrolled: (int) ($c->enrollments_count ?? 0),
                teacherId: $c->docente_id,
                canInteract: $c->docente_id === $currentUserId,
            ))->all();
    }

    /**
     * Retrieves all processed course rosters with the enrolled student count.
     *
     *   @return array<ProcessedRosterSummary>
     */
    public function getProcessedRosters(): array
    {
        return CourseGroup::with(['course', 'teacher'])
            ->where('activo', true)
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn(CourseGroup $course) => new ProcessedRosterSummary(
                courseGroupId: (string) $course->id,
                subjectCode: (string) ($course->course?->sigla ?? ''),
                subjectName: (string) ($course->course?->nombre ?? ''),
                groupCode: (string) $course->grupo,
                academicTerm: (string) $course->gestion,
                teacherName: $course->teacher?->nombre,
            ))->all();
    }

    public function getProcessedRosterDetail(int $courseGroupId): ?ProcessedRosterDetail
    {
        $courseGroup = CourseGroup::with(['course', 'teacher'])
            ->where('id', $courseGroupId)
            ->first();

        if (!$courseGroup) {
            return null;
        }

        $metadata = new ProcessedRosterSummary(
            courseGroupId: (string) $courseGroup->id,
            subjectCode: (string) ($courseGroup->course?->sigla ?? ''),
            subjectName: (string) ($courseGroup->course?->nombre ?? ''),
            groupCode: (string) $courseGroup->grupo,
            academicTerm: (string) $courseGroup->gestion,
            teacherName: $courseGroup->teacher?->nombre,
        );

        $students = StudentCourseEnrollment::where('materia_grupo_id', $courseGroupId)
            ->with(['user.student', 'enrollmentStatus'])
            ->get()
            ->map(fn(StudentCourseEnrollment $e) => new EnrolledStudentSummary(
                studentKey: (string) ($e->user?->student?->codigo_sis ?? ''),
                ci: (string) ($e->user?->ci ?? ''),
                fullName: (string) ($e->user?->nombre ?? ''),
                status: (string) ($e->enrollmentStatus?->nombre ?? 'HABILITADO'),
                ineligibilityReason: $e->motivo_inhabilitacion,
            ))
            ->values()
            ->all();

        return new ProcessedRosterDetail($metadata, $students);
    }

    /**
     * Retrieves the list of enrolled students for a specific course group with their eligibility status.
     *
     * @param int|string $courseGroupId Course group numeric ID (materia_grupo.id) or composite key
     * @return array<EnrolledStudentSummary>
     */
    public function getEnrolledStudents(int $courseGroupId): array
    {
        return StudentCourseEnrollment::where('materia_grupo_id', $courseGroupId)
            ->with(['user.student', 'enrollmentStatus'])
            ->get()
            ->map(fn(StudentCourseEnrollment $enrollment) => new EnrolledStudentSummary(
                studentKey: (string) ($enrollment->user?->student?->codigo_sis ?? ''),
                ci: (string) ($enrollment->user?->ci ?? ''),
                fullName: (string) ($enrollment->user?->nombre ?? ''),
                status: (string) ($enrollment->enrollmentStatus?->nombre ?? 'HABILITADO'),
                ineligibilityReason: $enrollment->motivo_inhabilitacion,
                userId: (int) ($enrollment->usuario_id ?? 0),
            ))
            ->sortBy('fullName', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Checks if a student (by codigo_sis) is enrolled in a specific course group.
     *
     * @param string $codigoSis Student's SIS code
     * @param int $courseGroupId Course group ID (materia_grupo.id)
     * @return array{belongs: bool, message: string, enrollment?: array}
     */
    public function checkStudentBelongsToCourseGroup(string $codigoSis, int $courseGroupId): array
    {
        // Find student by codigo_sis
        $student = Student::where('codigo_sis', $codigoSis)->first();

        if (!$student) {
            return [
                'belongs' => false,
                'message' => "Estudiante con codigo_sis '{$codigoSis}' no encontrado.",
            ];
        }

        // Check enrollment
        $enrollment = StudentCourseEnrollment::where('usuario_id', $student->usuario_id)
            ->where('materia_grupo_id', $courseGroupId)
            ->first();

        if (!$enrollment) {
            return [
                'belongs' => false,
                'message' => "Estudiante '{$codigoSis}' no esta inscrito en la materia.",
            ];
        }

        return [
            'belongs' => true,
            'message' => "Estudiante '{$codigoSis}' esta inscrito en la materia.",
            'enrollment' => [
                'user_id' => $enrollment->usuario_id,
                'status' => $enrollment->enrollmentStatus?->nombre ?? 'HABILITADO',
                'ineligibility_reason' => $enrollment->motivo_inhabilitacion,
                'enrollment_date' => $enrollment->fecha_inscripcion?->format('Y-m-d'),
            ],
        ];
    }

    /**
     * Retrieves the list of enrolled students for a specific course group with their eligibility status.
     *
     * @param int|string $courseGroupId Course group numeric ID (materia_grupo.id) or composite key
     * @return array<EnrolledStudentSummary>
     */
    private const REQUIRED_COLUMNS = [
        'codigo_sis',
        'ci',
        'nombre_completo',
        'sigla_materia',
        'nombre_materia',
        'grupo',
        'gestion',
        'email_docente',
    ];

    /**
     * Imports official student roster from a CSV or Excel file.
     *
     * @param RawFileData $fileData Object containing uploaded file data
     * @return ImportSummary Structured processing summary
     */

 public function importStudentRoster(RawFileData $fileData): ImportSummary
    {
        $extension = strtolower(trim($fileData->extension, '. '));

        if ($extension === 'csv') {
            return $this->processCsv($fileData);
        }

        if (in_array($extension, ['xlsx', 'xls'])) {
            return $this->processExcel($fileData);
        }

        return new ImportSummary(
            totalProcessed: 0,
            successful: 0,
            skipped: 0,
            observations: ["Unsupported file format: .{$extension}. Supported formats are .csv and .xlsx"],
            isSuccessful: false,
            failedRows: []
        );
    }

    /**
     * Generates standard CSV template content for student roster import.
     */
    public function generateCsvTemplate(): string
    {
        return "Docente: Juan Carlos Perez Gomez\n"
            . "Email Docente: juan.perez@umss.edu.bo\n"
            . "Materia: INF110 - INTRODUCCION A LA PROGRAMACION\n"
            . "Grupo: 1\n"
            . "Gestion: 2/2026\n\n"
            . "Codigo SIS,CI,Nombre Completo\n"
            . "202001234,7891234,Alvarez Claros Pedro\n"
            . "202005678,6543210,Benitez Lopez Carmen\n"
            . "202109876,8912345,Castro Rojas Mario\n";
    }

    /**
     * Processes parsing and validation of a CSV file.
     */
    private function processCsv(RawFileData $fileData): ImportSummary
    {
        $content = trim($fileData->content);

        if (empty($content)) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['The CSV file is empty.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        $sample = substr($content, 0, 4096);
        $semicolons = substr_count($sample, ';');
        $commas = substr_count($sample, ',');
        $delimiter = ($semicolons > $commas) ? ';' : ',';

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, separator: $delimiter, escape: "\\")) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        if (empty($rows)) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['Unable to read headers from CSV file.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        // Detect if the file uses legacy flat format or template format with metadata
        $firstNonEmptyRow = null;
        foreach ($rows as $r) {
            if (!$this->isEmptyRow($r)) {
                $firstNonEmptyRow = $r;
                break;
            }
        }

        if ($firstNonEmptyRow === null) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['The CSV file is empty.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        $firstHeaderMap = $this->mapHeaders($firstNonEmptyRow);
        $isLegacyFlat = array_key_exists('codigo_sis', $firstHeaderMap)
            && array_key_exists('sigla_materia', $firstHeaderMap)
            && array_key_exists('email_docente', $firstHeaderMap);

        if ($isLegacyFlat) {
            return $this->processLegacyFlatCsv($rows, $firstHeaderMap);
        }

        if ($this->isOfficialSisFormat($rows)) {
            return $this->processOfficialSisCsv($rows);
        }

        return $this->processTemplateCsv($rows);
    }

    /**
     * Detects if the rows correspond to the official WebSIS UMSS sheet format.
     *
     * In this format:
     * - The student table has separate 'Apellidos' and 'Nombres' columns (unlike template or legacy flat).
     *
     * @param array<array<string|null>> $rows
     */
    private function isOfficialSisFormat(array $rows): bool
    {
        $maxScan = min(count($rows), 40);

        for ($i = 0; $i < $maxScan; $i++) {
            $row = $rows[$i];
            if ($this->isEmptyRow($row)) {
                continue;
            }

            $hasApellidos = false;
            $hasNombres = false;

            foreach ($row as $cell) {
                $c = strtolower(trim((string)$cell));
                if (str_contains($c, 'apellido')) {
                    $hasApellidos = true;
                }
                if (str_contains($c, 'nombre') && !str_contains($c, 'nombre_completo') && !str_contains($c, 'nombre completo') && !str_contains($c, 'materia')) {
                    $hasNombres = true;
                }
            }

            if ($hasApellidos && $hasNombres) {
                return true;
            }
        }

        return false;
    }

    /**
     * Processes official WebSIS UMSS format CSV or Excel containing header metadata block
     * and a student table with columns like (#, Estudiante, Apellidos, Nombres, Carrera, etc.).
     *
     * @param array<array<string|null>> $rows
     */
    private function processOfficialSisCsv(array $rows): ImportSummary
    {
        $teacherName = null;
        $teacherCode = null;
        $subjectName = null;
        $subjectCode = null;
        $groupCode = null;
        $academicTerm = null;
        $tableHeaderIndex = null;
        $studentHeaderMap = [];

        // 1. Scan rows to extract metadata and locate student table header
        foreach ($rows as $index => $row) {
            if ($this->isEmptyRow($row)) {
                continue;
            }

            // Check if this row is the student table header
            $hasApellidos = false;
            $hasNombres = false;
            foreach ($row as $cell) {
                $c = strtolower(trim((string)$cell));
                if (str_contains($c, 'apellido')) {
                    $hasApellidos = true;
                }
                if (str_contains($c, 'nombre') && !str_contains($c, 'nombre_completo') && !str_contains($c, 'nombre completo') && !str_contains($c, 'materia')) {
                    $hasNombres = true;
                }
            }

            if ($hasApellidos && $hasNombres) {
                $tableHeaderIndex = $index;
                $studentHeaderMap = $this->mapHeaders($row);
                break;
            }

            // Otherwise, extract metadata from this row
            $nonEmptyCells = array_filter(array_map('trim', array_map('strval', $row)));
            $lineText = implode(' ', $nonEmptyCells);

            // Docente: LETICIA BLANCO COCA (199300045)
            if ($teacherName === null && preg_match('/Docente:\s*([^(\n\r]+?)(?:\s*\(([0-9]+)\))?(?:\s*$|\s{2,})/iu', $lineText, $mDoc)) {
                $teacherName = trim($mDoc[1]);
                if (!empty($mDoc[2])) {
                    $teacherCode = trim($mDoc[2]);
                }
            }

            // Materia: ELEM. DE PROGRAMACION Y ESTRUC. DE DATOS (2010003)
            if ($subjectName === null && preg_match('/Materia:\s*([^(\n\r]+?)(?:\s*\(([0-9A-Za-z_-]+)\))?(?:\s*$|\s{2,})/iu', $lineText, $mMat)) {
                $subjectName = trim($mMat[1]);
                if (!empty($mMat[2])) {
                    $subjectCode = trim($mMat[2]);
                }
            }

            // Grupo: 2 Tipo: T Mod: N Gestión: 2/2026
            if ($groupCode === null && preg_match('/Grupo:\s*([A-Za-z0-9]+)/iu', $lineText, $mGrp)) {
                $groupCode = trim($mGrp[1]);
            }

            // Gestión: 2/2026
            if ($academicTerm === null && preg_match('/Gesti[oó]n:\s*([0-9]+\/[0-9]+|[0-9]{4}-[0-9]+|[0-9]{4})/iu', $lineText, $mGes)) {
                $academicTerm = trim($mGes[1]);
            }
        }

        // Validate table header presence
        if ($tableHeaderIndex === null) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['No se encontró la cabecera de la tabla de estudiantes con columnas de Apellidos y Nombres.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        // Identify column indices for student fields
        $sisCol = null;
        $apellidosCol = null;
        $nombresCol = null;

        foreach ($studentHeaderMap as $hdr => $idx) {
            if ($sisCol === null && (str_contains($hdr, 'estudiant') || str_contains($hdr, 'sis') || $hdr === 'cod')) {
                $sisCol = $idx;
            }
            if ($apellidosCol === null && str_contains($hdr, 'apellido')) {
                $apellidosCol = $idx;
            }
            if ($nombresCol === null && str_contains($hdr, 'nombre')) {
                $nombresCol = $idx;
            }
        }

        // Fallbacks for column positions if headers were slightly off
        if ($sisCol === null && isset($rows[$tableHeaderIndex][1])) {
            $sisCol = 1;
        }
        if ($apellidosCol === null && isset($rows[$tableHeaderIndex][2])) {
            $apellidosCol = 2;
        }
        if ($nombresCol === null && isset($rows[$tableHeaderIndex][3])) {
            $nombresCol = 3;
        }

        $totalProcessed = 0;
        $skipped = 0;
        $observations = [];
        $failedRows = [];
        $validRows = [];

        // 2. Iterate and parse student rows
        for ($i = $tableHeaderIndex + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNumber = $i + 1;

            if ($this->isEmptyRow($row)) {
                continue;
            }

            $sisRaw = ($sisCol !== null && isset($row[$sisCol])) ? trim((string)$row[$sisCol]) : '';
            $apellidos = ($apellidosCol !== null && isset($row[$apellidosCol])) ? trim((string)$row[$apellidosCol]) : '';
            $nombres = ($nombresCol !== null && isset($row[$nombresCol])) ? trim((string)$row[$nombresCol]) : '';

            // If there is no student identity (no SIS and no names), skip this empty or formatting row
            if (empty($sisRaw) && empty($apellidos) && empty($nombres)) {
                continue;
            }

            // Filter out footer/summary lines commonly at the bottom of SIS sheets
            $rowStr = implode(' ', array_filter(array_map('trim', array_map('strval', $row))));
            if (preg_match('/(total|aprobado|reprobado|abandono|firma|nota|resumen|carreras|licenciatura|promedio|observaci|fecha)/iu', $rowStr)) {
                continue;
            }

            if (!is_numeric($sisRaw)) {
                // If it has no student names either, it's just trailing non-student text or empty cells
                if (empty($apellidos) && empty($nombres)) {
                    continue;
                }

                $totalProcessed++;
                $skipped++;
                $failedRows[] = [
                    'rowNumber' => $rowNumber,
                    'reason' => 'Código SIS inválido o ausente.',
                    'data' => [
                        'codigo_sis' => $sisRaw,
                        'apellidos' => $apellidos,
                        'nombres' => $nombres,
                    ],
                ];
                $observations[] = "Row {$rowNumber}: Código SIS inválido o ausente.";
                continue;
            }

            $fullName = trim($apellidos . ' ' . $nombres);
            if (empty($fullName)) {
                $totalProcessed++;
                $skipped++;
                $failedRows[] = [
                    'rowNumber' => $rowNumber,
                    'reason' => 'Faltan nombres o apellidos del estudiante.',
                    'data' => [
                        'codigo_sis' => $sisRaw,
                        'apellidos' => $apellidos,
                        'nombres' => $nombres,
                    ],
                ];
                $observations[] = "Row {$rowNumber}: Faltan nombres o apellidos del estudiante.";
                continue;
            }

            $totalProcessed++;
            $validRows[] = [
                'rowNumber' => $rowNumber,
                'studentKey' => $sisRaw,
                'apellidos' => $apellidos,
                'nombres' => $nombres,
                'fullName' => $fullName,
            ];
        }

        // Apply defaults if any metadata was missing
        $finalSubjectCode = $subjectCode ?: ($subjectName ? strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $subjectName), 0, 10)) : 'MAT-SIS');
        $finalSubjectName = $subjectName ?: $finalSubjectCode;
        $finalGroupCode = $groupCode ?: '1';
        $finalAcademicTerm = $academicTerm ?: '2/2026';
        $finalTeacherName = $teacherName ?: 'Docente UMSS';

        $extractedMetadata = [
            'teacherName' => $finalTeacherName,
            'teacherEmail' => null,
            'subjectCode' => $finalSubjectCode,
            'subjectName' => $finalSubjectName,
            'groupCode' => $finalGroupCode,
            'academicTerm' => $finalAcademicTerm,
        ];

        if (empty($validRows)) {
            return new ImportSummary(
                totalProcessed: $totalProcessed,
                successful: 0,
                skipped: $skipped,
                observations: !empty($observations) ? $observations : ['No se encontraron estudiantes válidos en la planilla.'],
                isSuccessful: false,
                failedRows: $failedRows,
                metadata: $extractedMetadata
            );
        }

        // 3. Database Persistence in Transaction
        $successful = 0;
        try {
            DB::transaction(function () use (
                $finalSubjectCode,
                $finalSubjectName,
                $finalGroupCode,
                $finalAcademicTerm,
                $finalTeacherName,
                $teacherCode,
                $validRows,
                &$extractedMetadata
            ) {
                // Find or register Course
                $materia = Course::where('sigla', $finalSubjectCode)
                    ->orWhere('nombre', $finalSubjectName)
                    ->first();

                if (!$materia) {
                    $materia = Course::create([
                        'sigla' => $finalSubjectCode,
                        'nombre' => $finalSubjectName,
                        'activo' => true,
                    ]);
                }

                // Resolve Teacher
                $teacher = null;
                if (!empty($finalTeacherName)) {
                    $teacher = User::whereHas('roles', fn($q) => $q->where('rol.nombre', 'DOCENTE'))
                        ->where('nombre', 'LIKE', '%' . $finalTeacherName . '%')
                        ->first()
                        ?? User::where('nombre', 'LIKE', '%' . $finalTeacherName . '%')->first();
                }

                if (!$teacher && !empty($teacherCode)) {
                    $teacher = User::where('ci', $teacherCode)->first();
                }

                if (!$teacher && auth()->check()) {
                    $auth = auth()->user();
                    if ($auth && $auth->roles()->where('rol.nombre', 'DOCENTE')->exists()) {
                        $teacher = $auth;
                    }
                }

                if (!$teacher) {
                    $docenteEmailDomain = EmailDomain::where('dominio', '@fcyt.umss.edu.bo')->value('id')
                        ?? EmailDomain::where('dominio', '@umss.edu.bo')->value('id')
                        ?? EmailDomain::first()?->id;

                    $cleanParts = preg_split('/\s+/', strtolower(trim($finalTeacherName)));
                    $slug = (count($cleanParts) >= 2)
                        ? $cleanParts[0] . '.' . $cleanParts[1]
                        : ($teacherCode ? 'docente.' . $teacherCode : 'docente.' . uniqid());
                    $slug = preg_replace('/[^a-z0-9._-]/', '', $slug);
                    $generatedEmail = $slug . '@fcyt.umss.edu.bo';

                    if (User::where('email', $generatedEmail)->exists()) {
                        $generatedEmail = $slug . '.' . ($teacherCode ?: rand(100, 999)) . '@fcyt.umss.edu.bo';
                    }

                    $teacher = User::create([
                        'nombre' => $finalTeacherName,
                        'email' => $generatedEmail,
                        'contrasena' => bcrypt('password123'),
                        'activo' => true,
                        'ci' => $teacherCode ?: null,
                        'email_id' => $docenteEmailDomain,
                    ]);

                    $rolDocente = Role::where('nombre', 'DOCENTE')->first();
                    if ($rolDocente) {
                        $teacher->roles()->syncWithoutDetaching([$rolDocente->id => [
                            'activo' => true,
                            'fecha_asignacion' => now(),
                        ]]);
                    }
                }

                $extractedMetadata['teacherEmail'] = $teacher->email;
                $extractedMetadata['teacherName'] = $teacher->nombre;

                // Create or update CourseGroup
                $materiaGrupo = CourseGroup::updateOrCreate(
                    [
                        'materia_id' => $materia->id,
                        'grupo' => strtoupper(trim($finalGroupCode)),
                        'gestion' => trim($finalAcademicTerm),
                    ],
                    [
                        'docente_id' => $teacher->id,
                        'activo' => true,
                    ]
                );

                // Enrollment status
                $estadoHabilitado = EnrollmentStatus::firstOrCreate(
                    ['nombre' => 'HABILITADO'],
                    ['descripcion' => 'Estudiante habilitado para rendir examen']
                );

                $estudianteEmailId = EmailDomain::where('dominio', '@est.umss.edu')->value('id');
                $rolEstudiante = Role::where('nombre', 'ESTUDIANTE')->first();
                $defaultPasswordHash = bcrypt('password123');

                $sisKeys = array_map(fn($r) => (int)$r['studentKey'], $validRows);
                $existingStudents = Student::with('user')
                    ->whereIn('codigo_sis', $sisKeys)
                    ->get()
                    ->keyBy('codigo_sis');

                foreach ($validRows as $item) {
                    $sisInt = (int)$item['studentKey'];
                    $fullName = $item['fullName'];

                    $existingStudent = $existingStudents->get($sisInt);

                    if ($existingStudent && $existingStudent->user) {
                        $usuarioEstudiante = $existingStudent->user;
                        if (!empty($fullName) && $usuarioEstudiante->nombre !== $fullName) {
                            $usuarioEstudiante->nombre = $fullName;
                        }
                        // If CI was previously set to SIS code during earlier testing, reset it to null
                        if ($usuarioEstudiante->ci === (string)$sisInt || $usuarioEstudiante->ci === 'SIS-' . $sisInt) {
                            $usuarioEstudiante->ci = null;
                        }
                        $usuarioEstudiante->save();
                    } else {
                        $email = $sisInt . '@est.umss.edu';
                        $usuarioEstudiante = User::where('email', $email)->first();

                        if (!$usuarioEstudiante) {
                            $usuarioEstudiante = User::create([
                                'nombre' => $fullName,
                                'email' => $email,
                                'contrasena' => $defaultPasswordHash,
                                'activo' => true,
                                'ci' => null,
                                'email_id' => $estudianteEmailId,
                            ]);
                        } else {
                            if ($usuarioEstudiante->ci === (string)$sisInt || $usuarioEstudiante->ci === 'SIS-' . $sisInt) {
                                $usuarioEstudiante->ci = null;
                                $usuarioEstudiante->save();
                            }
                        }

                        Student::updateOrCreate(
                            ['codigo_sis' => $sisInt],
                            ['usuario_id' => $usuarioEstudiante->id]
                        );
                    }

                    if ($rolEstudiante) {
                        $usuarioEstudiante->roles()->syncWithoutDetaching([$rolEstudiante->id => [
                            'activo' => true,
                            'fecha_asignacion' => now(),
                        ]]);
                    }

                    DB::table('inscripcion')->updateOrInsert(
                        [
                            'usuario_id' => $usuarioEstudiante->id,
                            'materia_grupo_id' => $materiaGrupo->id,
                        ],
                        [
                            'estado_inscripcion_id' => $estadoHabilitado->id,
                            'motivo_inhabilitacion' => null,
                            'fecha_inscripcion' => now(),
                            'updated_at' => now(),
                        ]
                    );
                }
            });

            $successful = count($validRows);
        } catch (\Throwable $e) {
            $skipped += count($validRows);
            $observations[] = "Error al persistir la nómina en base de datos: " . $e->getMessage();
            $successful = 0;
        }

        return new ImportSummary(
            totalProcessed: $totalProcessed,
            successful: $successful,
            skipped: $skipped,
            observations: $observations,
            isSuccessful: $successful > 0,
            failedRows: $failedRows,
            metadata: $extractedMetadata
        );
    }

    /**
     * Processes template CSV containing metadata header block and student table.
     *
     * @param array<array<string|null>> $rows
     */
    private function processTemplateCsv(array $rows): ImportSummary
    {
        $metadata = [];
        $tableHeaderIndex = null;
        $studentHeaderMap = [];

        // 1. Scan for metadata and student table header
        foreach ($rows as $index => $row) {
            if ($this->isEmptyRow($row)) {
                continue;
            }

            $candidateMap = $this->mapHeaders($row);
            if (array_key_exists('codigo_sis', $candidateMap) && array_key_exists('ci', $candidateMap)) {
                $tableHeaderIndex = $index;
                $studentHeaderMap = $candidateMap;
                break;
            }

            $this->extractMetadataFromRow($row, $metadata);
        }

        // 2. Validate metadata
        $missingMeta = $this->findMissingMetadata($metadata);
        if (!empty($missingMeta)) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['Faltan metadatos requeridos en el encabezado: ' . implode(', ', $missingMeta) . '. Puede descargar la plantilla oficial.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        // 3. Validate student table headers
        if ($tableHeaderIndex === null) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['No se encontró la cabecera de la tabla de estudiantes (Codigo SIS, CI, Nombre Completo). Puede descargar la plantilla oficial.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        $missingCols = $this->findMissingStudentColumns($studentHeaderMap);
        if (!empty($missingCols)) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['Missing required column headers: ' . implode(', ', $missingCols)],
                isSuccessful: false,
                failedRows: []
            );
        }

        $materiaGrupoId = CourseGroup::whereHas('course', function ($query) use ($metadata) {
            $query->where('sigla', $metadata['materia.sigla']);
        })
        ->where('grupo', $metadata['grupo'])
        ->where('gestion', $metadata['gestion'])
        ->value('id');

        // Validate: if this materia_grupo already exists with a different teacher
        $teacherEmail = strtolower(trim($metadata['teacher_email']));

       $existingCourse = CourseGroup::whereHas('course', function ($query) use ($metadata) {
           $query->where('sigla', $metadata['materia.sigla']);
       })
       ->where('grupo', $metadata['grupo'])
       ->where('gestion', $metadata['gestion'])
       ->with('teacher')
       ->first();

        if ($existingCourse && $existingCourse->teacher) {

            $existingTeacherEmail = strtolower(trim($existingCourse->teacher->email));

            if ($existingTeacherEmail !== $teacherEmail) {

                $extractedMetadata = [
                    'teacherName' => $metadata['teacher_name'] ?? null,
                    'teacherEmail' => $metadata['teacher_email'] ?? null,
                    'subjectCode' => $metadata['materia.sigla'] ?? null,
                    'subjectName' => $metadata['materia.nombre'] ?? null,
                    'groupCode' => $metadata['grupo'] ?? null,
                    'academicTerm' => $metadata['gestion'] ?? null,
                ];

        return new ImportSummary(
            totalProcessed: 0,
            successful: 0,
            skipped: 0,
            observations: [
                "La materia {$metadata['materia.sigla']} grupo {$metadata['grupo']} ({$metadata['gestion']}) ya está asignada al docente {$existingCourse->teacher->nombre} ({$existingTeacherEmail})."
            ],
            isSuccessful: false,
            failedRows: [],
            metadata: $extractedMetadata
        );
    }
}

        $totalProcessed = 0;
        $skipped = 0;
        $observations = [];
        $failedRows = [];
        $validRows = [];

        // 4. Iterate student rows
        for ($i = $tableHeaderIndex + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNumber = $i + 1;

            if ($this->isEmptyRow($row)) {
                continue;
            }

            $totalProcessed++;

            $sisIndex = $studentHeaderMap['codigo_sis'] ?? null;
            $ciIndex = $studentHeaderMap['ci'] ?? null;
            $nameIndex = $studentHeaderMap['nombre_completo'] ?? null;

            $sis = ($sisIndex !== null && isset($row[$sisIndex])) ? trim((string)$row[$sisIndex]) : '';
            $ci = ($ciIndex !== null && isset($row[$ciIndex])) ? trim((string)$row[$ciIndex]) : '';
            $name = ($nameIndex !== null && isset($row[$nameIndex])) ? trim((string)$row[$nameIndex]) : '';

            $rawRowData = [
                'codigo_sis' => $sis,
                'ci' => $ci,
                'nombre_completo' => $name,
            ];

            $errors = [];
            if (empty($sis)) {
                $errors[] = 'Falta Código SIS del estudiante.';
            }
            if (empty($ci)) {
                $errors[] = 'Falta CI del estudiante.';
            }
            if (empty($name)) {
                $errors[] = 'Falta Nombre Completo del estudiante.';
            }

            if (!empty($errors)) {
                $skipped++;
                $reason = implode(' ', $errors);
                $observations[] = "Row {$rowNumber}: {$reason}";
                $failedRows[] = [
                    'rowNumber' => $rowNumber,
                    'reason' => $reason,
                    'data' => $rawRowData,
                ];
                continue;
            }

            $validRows[] = [
                'rowNumber' => $rowNumber,
                'studentKey' => $sis,
                'ci' => $ci,
                'fullName' => $name,
            ];
        }

        $extractedMetadata = [
            'teacherName' => $metadata['teacher_name'] ?? null,
            'teacherEmail' => $metadata['teacher_email'] ?? null,
            'subjectCode' => $metadata['materia.sigla'] ?? null,
            'subjectName' => $metadata['materia.nombre'] ?? null,
            'groupCode' => $metadata['grupo'] ?? null,
            'academicTerm' => $metadata['gestion'] ?? null,
        ];

        if (empty($validRows)) {
            return new ImportSummary(
                totalProcessed: $totalProcessed,
                successful: 0,
                skipped: $skipped,
                observations: $observations,
                isSuccessful: false,
                failedRows: $failedRows,
                metadata: $extractedMetadata
            );
        }

        // 5. Bulk Persistence in Database Transaction
        try {
            DB::transaction(function () use ($metadata, $validRows) {
                $now = now();

                // Teacher - must exist (pre-seeded)
                $email = strtolower(trim($metadata['teacher_email']));
                $teacher = User::where('email', $email)->first();

                if (!$teacher) {
                    throw new \Exception("El docente con email '{$email}' no está registrado en el sistema.");
                }
                // Materia - must exist (pre-seeded)
                $materia = Course::where('sigla', trim($metadata['materia.sigla']))->first();

                if (!$materia) {
                    throw new \Exception("La materia con sigla '{$metadata['materia.sigla']}' no está registrada en el sistema.");
                }

                // CourseGroup
               $materiaGrupo = CourseGroup::updateOrCreate(
                   [
                       'materia_id' => $materia->id,
                        'grupo' => trim($metadata['grupo']),
                        'gestion' => trim($metadata['gestion'])
                   ],
                   [
                       'docente_id' => $teacher->id,
                       'activo' => true
                   ]
                );

// Students
                $defaultPasswordHash = bcrypt('password123');
                $estudianteEmailId = EmailDomain::where('dominio', '@est.umss.edu')->value('id');
                $rolEstudiante = Role::where('nombre', 'ESTUDIANTE')->first();

                foreach ($validRows as $item) {
                    $sKey = $item['studentKey'];
                    $usuarioEstudiante = User::firstOrCreate(
                        [
                            'ci' => $item['ci']
                        ],
                        [
                            'nombre' => $item['fullName'],
                            'email' => $sKey . '@est.umss.edu',
                            'contrasena' => $defaultPasswordHash,
                            'activo' => false,
                            'email_id' => $estudianteEmailId
                        ]
                    );

                    if ($rolEstudiante) {
                        $usuarioEstudiante->roles()->syncWithoutDetaching([$rolEstudiante->id => [
                            'activo' => true,
                            'fecha_asignacion' => now()
                        ]]);
                    }

                    Student::updateOrCreate(
                        [
                            'codigo_sis' => $sKey
                        ],
                        [
                            'usuario_id' => $usuarioEstudiante->id
                        ]
                    );
                }

                // Enrollments
                $estadoHabilitado = EnrollmentStatus::firstOrCreate(
                    [
                        'nombre' => 'HABILITADO'
                    ],
                    [
                        'descripcion' => 'Estudiante habilitado para rendir examen'
                    ]
                );

                // Cargar todos los usuarios de una sola vez (evitar N+1)
                $ciList = array_column($validRows, 'ci');
                $usuarios = User::whereIn('ci', $ciList)->get()->keyBy('ci');

                foreach ($validRows as $item) {
                    $usuarioEstudiante = $usuarios->get($item['ci']);

                    if (!$usuarioEstudiante) {
                        continue;
                    }

                    StudentCourseEnrollment::updateOrCreate(
                        [
                            'usuario_id' => $usuarioEstudiante->id,
                            'materia_grupo_id' => $materiaGrupo->id
                        ],
                        [
                            'estado_inscripcion_id' => $estadoHabilitado->id,
                            'motivo_inhabilitacion' => null,
                            'fecha_inscripcion' => now()
                        ]
                    );
                }
            });

            $successful = count($validRows);
        } catch (\Throwable $e) {
            $skipped += count($validRows);
            $observations[] = "Bulk import transaction error: " . $e->getMessage();
            $successful = 0;
        }

        return new ImportSummary(
            totalProcessed: $totalProcessed,
            successful: $successful,
            skipped: $skipped,
            observations: $observations,
            isSuccessful: $successful > 0,
            failedRows: $failedRows,
            metadata: $extractedMetadata
        );
    }

    /**
     * Processes legacy flat CSV where all metadata was repeated in each row.
     *
     * @param array<array<string|null>> $rows
     * @param array<string, int> $headerMap
     */
    private function processLegacyFlatCsv(array $rows, array $headerMap): ImportSummary
    {
        $missingColumns = $this->findMissingColumns($headerMap);

        if (!empty($missingColumns)) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['Missing required column headers: ' . implode(', ', $missingColumns)],
                isSuccessful: false,
                failedRows: []
            );
        }

        $totalProcessed = 0;
        $successful = 0;
        $skipped = 0;
        $observations = [];
        $failedRows = [];
        $validRows = [];
        $expectedColumnCount = count($rows[0]);

        for ($i = 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNumber = $i + 1;

            if ($this->isEmptyRow($row)) {
                continue;
            }

            $totalProcessed++;

            if (count($row) !== $expectedColumnCount) {
                $skipped++;
                $reason = "Malformed row. Expected {$expectedColumnCount} columns, but found " . count($row) . ".";
                $observations[] = "Row {$rowNumber}: {$reason}";
                $failedRows[] = [
                    'rowNumber' => $rowNumber,
                    'reason' => $reason,
                    'data' => $this->extractRowData($row, $headerMap),
                ];
                continue;
            }

            $rowData = $this->extractRowData($row, $headerMap);
            $validationError = $this->validateRowData($rowData, $rowNumber);

            if ($validationError !== null) {
                $skipped++;
                $observations[] = $validationError;
                $failedRows[] = [
                    'rowNumber' => $rowNumber,
                    'reason' => $validationError,
                    'data' => $rowData,
                ];
                continue;
            }

            $studentKey = $rowData['codigo_sis'];
            $courseGroupId = $this->buildCourseGroupId(
                sigla: $rowData['sigla_materia'],
                grupo: $rowData['grupo'],
                gestion: $rowData['gestion']
            );

            $validRows[] = [
                'rowNumber' => $rowNumber,
                'rowData' => $rowData,
                'studentKey' => $studentKey,
            ];
        }

        if (empty($validRows)) {
            return new ImportSummary(
                totalProcessed: $totalProcessed,
                successful: 0,
                skipped: $skipped,
                observations: $observations,
                isSuccessful: false,
                failedRows: $failedRows
            );
        }

        // Validate: check if any course_group is already assigned to a different teacher
        $courseGroupsByFile = [];
        foreach ($validRows as $item) {
            $cgKey = strtoupper(trim($item['rowData']['sigla_materia']))
                . '-'
                . trim($item['rowData']['grupo'])
                . '-'
                . trim($item['rowData']['gestion']);
            if (!isset($courseGroupsByFile[$cgKey])) {
                $courseGroupsByFile[$cgKey] = [
                'email' => strtolower(trim($item['rowData']['email_docente'])),
                'sigla' => trim($item['rowData']['sigla_materia']),
                'grupo' => trim($item['rowData']['grupo']),
                'gestion' => trim($item['rowData']['gestion']),
                 ];
            }
        }

        $existingCourseGroups = collect();
        foreach ($courseGroupsByFile as $cgData) {
            $materia = Course::where(
                'sigla',
                strtoupper($cgData['sigla'])
            )->first();
            if ($materia) {
                $grupo = CourseGroup::where('materia_id', $materia->id)
                    ->where('grupo', $cgData['grupo'])
                    ->where('gestion', $cgData['gestion'])
                    ->with('teacher')
                    ->first();
            if ($grupo) {
                $existingCourseGroups->put(
                    $cgData['sigla'] . '-' . $cgData['grupo'] . '-' . $cgData['gestion'],
                    $grupo
                );
            }
        }
    }

        $conflictObservations = [];
        foreach ($courseGroupsByFile as $cgId => $fileData) {
            $existing = $existingCourseGroups->get($cgId);
            if ($existing && $existing->teacher) {
                $existingTeacherEmail = strtolower(trim($existing->teacher->email));
                if ($existingTeacherEmail !== $fileData['email']) {
                    $conflictObservations[] = "La materia {$fileData['sigla']} grupo {$fileData['grupo']} ({$fileData['gestion']}) ya está asignada al docente {$existing->teacher->name} ({$existingTeacherEmail}). No se puede registrar con otro docente.";
                }
            }
        }

        if (!empty($conflictObservations)) {
            return new ImportSummary(
                totalProcessed: $totalProcessed,
                successful: 0,
                skipped: $totalProcessed,
                observations: $conflictObservations,
                isSuccessful: false,
                failedRows: $failedRows
            );
        }

        try {
            DB::transaction(function () use ($validRows) {
                $now = now();
                $defaultPasswordHash = bcrypt('password123');

                $teacherEmails = array_values(array_unique(array_map(
                    fn($item) => strtolower(trim($item['rowData']['email_docente'])),
                    $validRows
                )));

                $existingTeachers = User::whereIn('email', $teacherEmails)
                ->get()
                ->keyBy('email');

                foreach ($teacherEmails as $email) {
                    if (!$existingTeachers->has($email)) {
                        $defaultPasswordHash ??= bcrypt('password123');
                        $newTeacher = User::create([
                            'nombre' => 'Docente ' . $email,
                            'email' => $email,
                            'ci' => 'DOC-' . md5($email),
                            'contrasena' => $defaultPasswordHash,
                            'activo' => true,
                        ]);
                        $existingTeachers->put($email, $newTeacher);
                    }
                }
                
                foreach ($validRows as $item) {

                    $r = $item['rowData'];

                    $materia = Course::firstOrCreate(
                        [
                            'sigla' => strtoupper(trim($r['sigla_materia']))
                        ],
                        [
                            'nombre' => trim($r['nombre_materia']),
                            'activo' => true
                        ]
                        );

                    $teacher = $existingTeachers->get(
                        strtolower(trim($r['email_docente']))
                    );

                    CourseGroup::updateOrCreate(
                        [
                            'materia_id' => $materia->id,
                            'grupo' => strtoupper(trim($r['grupo'])),
                            'gestion' => trim($r['gestion'])
                        ],
                        [
                            'docente_id' => $teacher?->id,
                            'activo' => true
                        ]
                    );
                }

                foreach ($validRows as $item) {

                    $sKey = $item['studentKey'];
                    $r = $item['rowData'];

                    $usuarioEstudiante = User::updateOrCreate(
                        [
                            'ci' => trim($r['ci'])
                        ],
                        [
                            'nombre' => trim($r['nombre_completo']),
                            'email' => trim($r['ci']) . '@estudiante.umss.edu.bo',
                            'contrasena' => $defaultPasswordHash,
                            'activo' => true
                        ]
                    );


                    Student::updateOrCreate(
                        [
                            'codigo_sis' => $sKey
                        ],
                        [
                            'usuario_id' => $usuarioEstudiante->id
                        ]
                    );
                }


                $estadoHabilitado = EnrollmentStatus::firstOrCreate(
                [
                    'nombre' => 'HABILITADO'
                ],
                [
                    'descripcion' => 'Estudiante habilitado para rendir examen'
                ]
            );


                foreach ($validRows as $item) {

                    $r = $item['rowData'];
                    $usuarioEstudiante = User::whereHas(
                        'estudiante',
                function ($query) use ($item) {
                    $query->where(
                        'codigo_sis',
                    $item['studentKey']
                );
            }
        )->first();


    $materia = Course::where(
        'sigla',
        strtoupper(trim($r['sigla_materia']))
    )->first();


    $materiaGrupo = CourseGroup::where(
        'materia_id',
        $materia?->id
    )
    ->where(
        'grupo',
        strtoupper(trim($r['grupo']))
    )
    ->where(
        'gestion',
        trim($r['gestion'])
    )
    ->first();


    if (!$usuarioEstudiante || !$materiaGrupo) {
        continue;
    }


    StudentCourseEnrollment::updateOrCreate(
            [
                'usuario_id' => $usuarioEstudiante->id,
                'materia_grupo_id' => $materiaGrupo->id
            ],
            [
                'estado_inscripcion_id' => $estadoHabilitado->id,
                'motivo_inhabilitacion' => null,
                'fecha_inscripcion' => now()
           ]
       );

    }
});

            $successful = count($validRows);
        } catch (\Throwable $e) {
            $skipped += count($validRows);
            $observations[] = "Bulk import transaction error: " . $e->getMessage();
            $successful = 0;
        }

        return new ImportSummary(
            totalProcessed: $totalProcessed,
            successful: $successful,
            skipped: $skipped,
            observations: $observations,
            isSuccessful: $successful > 0,
            failedRows: $failedRows
        );
    }

    /**
     * Extracts course/teacher metadata from key-value header line.
     *
     * @param array<string|null> $row
     * @param array<string, string> $metadata
     */
    private function extractMetadataFromRow(array $row, array &$metadata): void
    {
        $firstCell = trim((string)($row[0] ?? ''));
        $secondCell = trim((string)($row[1] ?? ''));

        $key = '';
        $val = '';

        if (str_contains($firstCell, ':')) {
            $parts = explode(':', $firstCell, 2);
            $key = $parts[0];
            $val = trim($parts[1]);
            if ($val === '' && $secondCell !== '') {
                $val = $secondCell;
            }
        } elseif ($secondCell !== '' && !str_contains($firstCell, ',')) {
            $key = rtrim(trim($firstCell), ':');
            $val = $secondCell;
        }

        if ($key === '') {
            return;
        }

        $normalizedKey = strtolower(preg_replace('/[^a-z0-9]/i', '', $key));

        if (in_array($normalizedKey, ['docente', 'nombredocente', 'profesor'])) {
            $metadata['teacher_name'] = $val;
        } elseif (in_array($normalizedKey, ['emaildocente', 'email', 'correo', 'correodocente'])) {
            $metadata['teacher_email'] = $val;
        } elseif (in_array($normalizedKey, ['materia', 'asignatura', 'siglamateria'])) {
            if (str_contains($val, '-')) {
                $parts = explode('-', $val, 2);
                $metadata['materia.sigla'] = strtoupper(trim($parts[0]));
                $metadata['materia.nombre'] = trim($parts[1]);
            } else {
                $metadata['materia.sigla'] = strtoupper(trim($val));
                $metadata['materia.nombre'] ??= trim($val);
            }
        } elseif ($normalizedKey === 'sigla') {
            $metadata['materia.sigla'] = strtoupper(trim($val));
        } elseif ($normalizedKey === 'nombremateria') {
            $metadata['materia.nombre'] = trim($val);
        } elseif (in_array($normalizedKey, ['grupo', 'paralelo'])) {
            $metadata['grupo'] = strtoupper(trim($val));
        } elseif (in_array($normalizedKey, ['gestion', 'periodo'])) {
            $metadata['gestion'] = trim($val);
        }
    }

    /**
     * Checks if any required metadata fields are missing.
     *
     * @param array<string, string> $metadata
     * @return array<string> List of missing metadata labels
     */
    private function findMissingMetadata(array $metadata): array
    {
        $missing = [];
        if (empty($metadata['teacher_name'])) {
            $missing[] = 'Docente';
        }
        if (empty($metadata['teacher_email'])) {
            $missing[] = 'Email Docente';
        }
        if (empty($metadata['materia.sigla'])) {
            $missing[] = 'Materia';
        }
        if (empty($metadata['grupo'])) {
            $missing[] = 'Grupo';
        }
        if (empty($metadata['gestion'])) {
            $missing[] = 'Gestion';
        }

        return $missing;
    }

    /**
     * Checks if any required student table columns are missing.
     *
     * @param array<string, int> $headerMap
     * @return array<string> List of missing column names
     */
    private function findMissingStudentColumns(array $headerMap): array
    {
        $missing = [];
        if (!array_key_exists('codigo_sis', $headerMap)) {
            $missing[] = 'codigo_sis';
        }
        if (!array_key_exists('ci', $headerMap)) {
            $missing[] = 'ci';
        }
        if (!array_key_exists('nombre_completo', $headerMap)) {
            $missing[] = 'nombre_completo';
        }

        return $missing;
    }

    /**
     * Processes parsing and persistence of an Excel file.
     */
    private function processExcel(RawFileData $fileData): ImportSummary
    {
        $extension = strtolower(trim($fileData->extension, '. '));
        $readerType = $extension === 'xls' ? 'Xls' : 'Xlsx';
        $temporaryPath = tempnam(sys_get_temp_dir(), 'student-roster-');

        if ($temporaryPath === false) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['No se pudo preparar el archivo Excel para su lectura.'],
                isSuccessful: false,
                failedRows: []
            );
        }

        try {
            file_put_contents($temporaryPath, $fileData->content);

            $rows = [];
            try {
                $reader = IOFactory::createReader($readerType);
                $reader->setReadDataOnly(true);
                $spreadsheet = $reader->load($temporaryPath);
                $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
                $spreadsheet->disconnectWorksheets();
            } catch (\Throwable $readEx) {
                // Fallback to native zip/xml parser in environments where is_readable() is restricted
                $rows = $this->parseXlsxNative($temporaryPath);
                if (empty($rows)) {
                    throw $readEx;
                }
            }

            // Se convierte la hoja a CSV en memoria para reutilizar exactamente
            // la misma detección de metadatos, validación y persistencia del CSV.
            $stream = fopen('php://memory', 'r+');
            foreach ($rows as $row) {
                fputcsv($stream, $row);
            }
            rewind($stream);
            $csvContent = stream_get_contents($stream);
            fclose($stream);

            return $this->processCsv(new RawFileData(
                content: $csvContent,
                fileName: $fileData->fileName . '.csv',
                extension: 'csv'
            ));
        } catch (\Throwable $exception) {
            return new ImportSummary(
                totalProcessed: 0,
                successful: 0,
                skipped: 0,
                observations: ['No se pudo leer el archivo Excel. Verifique que no esté dañado y vuelva a intentarlo.'],
                isSuccessful: false,
                failedRows: []
            );
        } finally {
            @unlink($temporaryPath);
        }
    }

    /**
     * Fallback parser for XLSX files when PhpSpreadsheet reader is restricted.
     *
     * @return array<array<string>>
     */
    private function parseXlsxNative(string $path): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return [];
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }

        $sharedStrings = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $xml = simplexml_load_string($ssXml);
            if ($xml !== false && isset($xml->si)) {
                foreach ($xml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } elseif (isset($si->r)) {
                        $text = '';
                        foreach ($si->r as $r) {
                            $text .= (string)$r->t;
                        }
                        $sharedStrings[] = $text;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $rows = [];
        if ($sheetXml !== false) {
            $xml = simplexml_load_string($sheetXml);
            if ($xml !== false && isset($xml->sheetData)) {
                foreach ($xml->sheetData->row as $row) {
                    $rowCells = [];
                    foreach ($row->c as $c) {
                        $ref = (string)$c['r'];
                        preg_match('/^([A-Z]+)/', $ref, $m);
                        $colLetters = $m[1] ?? 'A';
                        $colIdx = 0;
                        for ($k = 0; $k < strlen($colLetters); $k++) {
                            $colIdx = $colIdx * 26 + (ord($colLetters[$k]) - ord('A') + 1);
                        }
                        $colIdx -= 1;

                        $val = (string)$c->v;
                        $type = (string)$c['t'];
                        if ($type === 's' && isset($sharedStrings[(int)$val])) {
                            $val = $sharedStrings[(int)$val];
                        } elseif ($type === 'inlineStr' && isset($c->is->t)) {
                            $val = (string)$c->is->t;
                        }
                        $rowCells[$colIdx] = $val;
                    }
                    ksort($rowCells);
                    $maxKey = !empty($rowCells) ? max(array_keys($rowCells)) : 0;
                    $denseRow = [];
                    for ($ci = 0; $ci <= $maxKey; $ci++) {
                        $denseRow[] = $rowCells[$ci] ?? '';
                    }
                    $rows[] = $denseRow;
                }
            }
        }
        $zip->close();
        return $rows;
    }

    /**
     * Maps and normalizes raw headers to their corresponding column indices.
     *
     * @param array<string> $rawHeaders
     * @return array<string, int> Map of normalized header name to column index
     */
    private function mapHeaders(array $rawHeaders): array
    {
        $map = [];

        foreach ($rawHeaders as $index => $header) {
            $normalized = strtolower(trim($header));
            // Remove special characters, accents, and normalize spaces to underscores
            $normalized = preg_replace('/[^a-z0-9_]/', '_', $normalized);
            $normalized = trim(preg_replace('/_+/', '_', $normalized), '_');

            $map[$normalized] = $index;
        }

        return $map;
    }

    /**
     * Checks if any required columns are missing from the header map.
     *
     * @param array<string, int> $headerMap
     * @return array<string> List of missing column names
     */
    private function findMissingColumns(array $headerMap): array
    {
        $missing = [];

        foreach (self::REQUIRED_COLUMNS as $required) {
            if (!array_key_exists($required, $headerMap)) {
                $missing[] = $required;
            }
        }

        return $missing;
    }

    /**
     * Extracts values from a row according to header positions.
     *
     * @param array<string> $row
     * @param array<string, int> $headerMap
     * @return array<string, string>
     */
    private function extractRowData(array $row, array $headerMap): array
    {
        $data = [];

        foreach (self::REQUIRED_COLUMNS as $column) {
            $index = $headerMap[$column] ?? null;
            $data[$column] = ($index !== null && isset($row[$index])) ? trim($row[$index]) : '';
        }

        return $data;
    }

    /**
     * Validates that all required row fields contain non-empty values.
     *
     * @param array<string, string> $rowData
     * @param int $rowNumber
     * @return string|null Error description or null if valid
     */
    private function validateRowData(array $rowData, int $rowNumber): ?string
    {
        if (empty($rowData['codigo_sis'])) {
            return "Falta codigo sis del estudiante (codigo_sis).";
        }

        if (empty($rowData['ci'])) {
            return "Falta carnet CI del estudiante (ci).";
        }

        if (empty($rowData['nombre_completo'])) {
            return "Falta nombre del estudiante (nombre_completo).";
        }

        if (empty($rowData['sigla_materia'])) {
            return "Falta sigla de la materia (sigla_materia).";
        }

        if (empty($rowData['grupo'])) {
            return "Falta grupo de la materia (grupo).";
        }

        if (empty($rowData['gestion'])) {
            return "Falta gestion (gestion).";
        }

        if (empty($rowData['email_docente'])) {
            return "Falta correo del docente (email_docente).";
        }

        return null;
    }

    /**
     * Constructs canonical CourseGroupId (e.g. 'INF110-G1-2/2026').
     */
    private function buildCourseGroupId(string $sigla, string $grupo, string $gestion): string
    {
        $siglaClean = strtoupper(trim($sigla));
        $grupoClean = strtoupper(trim($grupo));
        $gestionClean = trim($gestion);

        return "{$siglaClean}-G{$grupoClean}-{$gestionClean}";
    }

    /**
     * Checks if a row is completely empty or contains only whitespace.
     *
     * @param array<string>|null $row
     */
    private function isEmptyRow(?array $row): bool
    {
        if ($row === null || empty($row)) {
            return true;
        }

        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}