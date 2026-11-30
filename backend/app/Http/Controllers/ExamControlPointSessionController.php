<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamControlPointSession;
use App\Models\ExamRoom;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ExamControlPointSessionController extends Controller
{
    private const TIMEZONE = 'America/La_Paz';

    public function claim(int $examId, int $roomId): JsonResponse
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado.',
            ], 401);
        }

        $exam = Exam::with('courseGroup')->find($examId);

        if (!$exam) {
            return response()->json([
                'success' => false,
                'message' => 'El examen no existe.',
            ], 404);
        }

        if (!$this->userCanOperateExam($exam, (int) $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'No tiene autorización para operar puntos de control en este examen.',
            ], 403);
        }

        if (!$exam->activo) {
            return response()->json([
                'success' => false,
                'message' => 'El examen no está activo.',
            ], 422);
        }

        if (!$this->isExamInProgress($exam)) {
            return response()->json([
                'success' => false,
                'message' => 'El punto de control solo puede ocuparse mientras el examen está en curso.',
            ], 422);
        }

        $result = DB::transaction(function () use ($exam, $roomId, $user) {
            $examRoom = ExamRoom::with('room')
                ->where('examen_id', $exam->id)
                ->where('aula_id', $roomId)
                ->lockForUpdate()
                ->first();

            if (!$examRoom) {
                return [
                    'type' => 'not_found',
                    'message' => 'El aula no pertenece a este examen.',
                ];
            }

            $activeUserSession = ExamControlPointSession::query()
                ->where('examen_id', $exam->id)
                ->where('usuario_id', $user->id)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if ($activeUserSession && (int) $activeUserSession->aula_id !== $roomId) {
                return [
                    'type' => 'conflict',
                    'message' => 'Ya estás ocupando otro punto de control en este examen.',
                    'session' => $activeUserSession,
                ];
            }

            $activeRoomSession = ExamControlPointSession::query()
                ->where('examen_id', $exam->id)
                ->where('aula_id', $roomId)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if ($activeRoomSession && (int) $activeRoomSession->usuario_id !== (int) $user->id) {
                return [
                    'type' => 'conflict',
                    'message' => 'Este punto de control ya está ocupado.',
                    'session' => $activeRoomSession,
                ];
            }

            $now = now();

            if ($activeRoomSession) {
                $activeRoomSession->update([
                    'ultima_actividad' => $now,
                ]);

                return [
                    'type' => 'existing',
                    'session' => $activeRoomSession->fresh(['room', 'user']),
                ];
            }

            $session = ExamControlPointSession::create([
                'examen_id' => $exam->id,
                'aula_id' => $roomId,
                'usuario_id' => $user->id,
                'inicio' => $now,
                'ultima_actividad' => $now,
                'activo' => true,
            ]);

            DB::table('registro_auditoria')->insert([
                'usuario_id' => $user->id,
                'accion' => 'OCUPAR_PUNTO_CONTROL',
                'entidad_tipo' => 'examen_punto_control_sesion',
                'entidad_id' => $session->id,
                'detalles' => json_encode([
                    'examen_id' => $exam->id,
                    'aula_id' => $roomId,
                ]),
                'fecha' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'type' => 'created',
                'session' => $session->fresh(['room', 'user']),
            ];
        });

        if ($result['type'] === 'not_found') {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 404);
        }

        if ($result['type'] === 'conflict') {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                'data' => [
                    'session' => $this->sessionData($result['session']),
                ],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'session' => $this->sessionData($result['session']),
            ],
            'message' => $result['type'] === 'existing'
                ? 'Ya estás ocupando este punto de control.'
                : 'Punto de control ocupado correctamente.',
        ], $result['type'] === 'created' ? 201 : 200);
    }

    public function release(int $examId, int $roomId): JsonResponse
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado.',
            ], 401);
        }

        $result = DB::transaction(function () use ($examId, $roomId, $user) {
            $session = ExamControlPointSession::query()
                ->where('examen_id', $examId)
                ->where('aula_id', $roomId)
                ->where('activo', true)
                ->lockForUpdate()
                ->first();

            if (!$session) {
                return ['type' => 'not_found'];
            }

            if ((int) $session->usuario_id !== (int) $user->id) {
                return ['type' => 'forbidden'];
            }

            $now = now();
            $session->update([
                'fin' => $now,
                'ultima_actividad' => $now,
                'activo' => false,
            ]);

            DB::table('registro_auditoria')->insert([
                'usuario_id' => $user->id,
                'accion' => 'LIBERAR_PUNTO_CONTROL',
                'entidad_tipo' => 'examen_punto_control_sesion',
                'entidad_id' => $session->id,
                'detalles' => json_encode([
                    'examen_id' => $examId,
                    'aula_id' => $roomId,
                ]),
                'fecha' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'type' => 'released',
                'session' => $session->fresh(['room', 'user']),
            ];
        });

        if ($result['type'] === 'not_found') {
            return response()->json([
                'success' => true,
                'data' => [
                    'session' => null,
                ],
                'message' => 'El punto de control ya estaba libre.',
            ]);
        }

        if ($result['type'] === 'forbidden') {
            return response()->json([
                'success' => false,
                'message' => 'Solo quien ocupa el punto de control puede liberarlo.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'session' => $this->sessionData($result['session']),
            ],
            'message' => 'Punto de control liberado correctamente.',
        ]);
    }

    private function userCanOperateExam(Exam $exam, int $userId): bool
    {
        if ((int) ($exam->courseGroup?->docente_id ?? 0) === $userId) {
            return true;
        }

        return ExamRoom::query()
            ->where('examen_id', $exam->id)
            ->where('auxiliar_id', $userId)
            ->exists();
    }

    private function isExamInProgress(Exam $exam): bool
    {
        if (!$exam->fecha || !$exam->hora_inicio || !$exam->hora_fin) {
            return false;
        }

        $date = $exam->fecha instanceof \DateTimeInterface
            ? $exam->fecha->format('Y-m-d')
            : (string) $exam->fecha;

        $start = CarbonImmutable::parse(
            $date . ' ' . $exam->hora_inicio,
            self::TIMEZONE
        );
        $end = CarbonImmutable::parse(
            $date . ' ' . $exam->hora_fin,
            self::TIMEZONE
        );

        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        $now = CarbonImmutable::now(self::TIMEZONE);

        return $now->greaterThanOrEqualTo($start) && $now->lessThan($end);
    }

    private function sessionData(ExamControlPointSession $session): array
    {
        return [
            'id' => (int) $session->id,
            'exam_id' => (int) $session->examen_id,
            'room_id' => (int) $session->aula_id,
            'room_name' => $session->room?->nombre,
            'operator_id' => (int) $session->usuario_id,
            'operator_name' => $session->user?->nombre,
            'started_at' => $session->inicio?->toIso8601String(),
            'ended_at' => $session->fin?->toIso8601String(),
            'last_activity_at' => $session->ultima_actividad?->toIso8601String(),
            'active' => (bool) $session->activo,
        ];
    }
}
