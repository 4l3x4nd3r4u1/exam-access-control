<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamControlPointSession;
use App\Models\ExamExtension;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ExamExtensionController extends Controller
{
    private const TIMEZONE = 'America/La_Paz';
    private const WARNING_MINUTES = 10;

    public function timer(int $examId): JsonResponse
    {
        $user = auth()->user();
        $exam = Exam::with('courseGroup')->find($examId);

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado.',
            ], 401);
        }

        if (!$exam) {
            return response()->json([
                'success' => false,
                'message' => 'El examen no existe.',
            ], 404);
        }

        if (!$this->userCanOperateExam($exam, (int) $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'No tiene autorización para consultar este examen.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->timerData($exam, (int) $user->id),
            'message' => 'Temporizador del examen obtenido correctamente.',
        ]);
    }

    public function extend(Request $request, int $examId): JsonResponse
    {
        $request->validate([
            'minutes' => ['required', 'integer', Rule::in([5, 10, 15])],
        ]);

        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado.',
            ], 401);
        }

        $result = DB::transaction(function () use ($examId, $user, $request) {
            /** @var Exam|null $exam */
            $exam = Exam::with('courseGroup')
                ->lockForUpdate()
                ->find($examId);

            if (!$exam) {
                return ['type' => 'not_found'];
            }

            if (!$this->isExamTeacher($exam, (int) $user->id)) {
                return ['type' => 'forbidden_teacher'];
            }

            if (!$exam->activo) {
                return [
                    'type' => 'invalid',
                    'message' => 'El examen no está activo.',
                ];
            }

            $activeSession = ExamControlPointSession::query()
                ->where('examen_id', $exam->id)
                ->where('usuario_id', $user->id)
                ->where('activo', true)
                ->lockForUpdate()
                ->exists();

            if (!$activeSession) {
                return [
                    'type' => 'forbidden_session',
                    'message' => 'El docente debe ocupar un punto de control activo.',
                ];
            }

            if (ExamExtension::where('examen_id', $exam->id)->exists()) {
                return [
                    'type' => 'already_extended',
                    'message' => 'Este examen ya tiene una extensión registrada.',
                ];
            }

            [$start, $end] = $this->examTimes($exam);
            $now = CarbonImmutable::now(self::TIMEZONE);

            if ($now->lessThan($start)) {
                return [
                    'type' => 'invalid',
                    'message' => 'El examen todavía no comenzó.',
                ];
            }

            if ($now->greaterThanOrEqualTo($end)) {
                return [
                    'type' => 'invalid',
                    'message' => 'El examen ya finalizó.',
                ];
            }

            $remainingSeconds = $end->getTimestamp() - $now->getTimestamp();
            if ($remainingSeconds > self::WARNING_MINUTES * 60) {
                return [
                    'type' => 'too_early',
                    'message' => 'La extensión solo puede solicitarse durante los últimos 10 minutos.',
                ];
            }

            $newEnd = $end->addMinutes((int) $request->integer('minutes'));

            $exam->update([
                'hora_fin' => $newEnd->format('H:i:s'),
            ]);

            $extension = ExamExtension::create([
                'examen_id' => $exam->id,
                'usuario_id_docente' => $user->id,
                'minutos' => (int) $request->integer('minutes'),
                'hora_fin_anterior' => $end,
                'hora_fin_nueva' => $newEnd,
            ]);

            $auditNow = now();
            DB::table('registro_auditoria')->insert([
                'usuario_id' => $user->id,
                'accion' => 'EXTENDER_EXAMEN',
                'entidad_tipo' => 'examen_extension',
                'entidad_id' => $extension->id,
                'detalles' => json_encode([
                    'examen_id' => $exam->id,
                    'minutos' => $extension->minutos,
                    'hora_fin_anterior' => $end->toIso8601String(),
                    'hora_fin_nueva' => $newEnd->toIso8601String(),
                ]),
                'fecha' => $auditNow,
                'created_at' => $auditNow,
                'updated_at' => $auditNow,
            ]);

            return [
                'type' => 'extended',
                'exam' => $exam->fresh('courseGroup'),
                'extension' => $extension->fresh(),
            ];
        });

        if ($result['type'] === 'not_found') {
            return response()->json([
                'success' => false,
                'message' => 'El examen no existe.',
            ], 404);
        }

        if ($result['type'] === 'forbidden_teacher') {
            return response()->json([
                'success' => false,
                'message' => 'Solo el docente responsable puede extender el examen.',
            ], 403);
        }

        if ($result['type'] === 'forbidden_session') {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 403);
        }

        if ($result['type'] !== 'extended') {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'exam_id' => $examId,
                'minutes' => (int) $result['extension']->minutos,
                'end_at' => $result['extension']->hora_fin_nueva
                    ->copy()
                    ->setTimezone(self::TIMEZONE)
                    ->toIso8601String(),
                'extension_id' => (int) $result['extension']->id,
            ],
            'message' => 'Examen extendido correctamente.',
        ], 201);
    }

    private function timerData(Exam $exam, int $userId): array
    {
        [, $end] = $this->examTimes($exam);
        $now = CarbonImmutable::now(self::TIMEZONE);
        $remainingSeconds = max(0, $end->getTimestamp() - $now->getTimestamp());
        $extension = $exam->extension;
        $isTeacher = $this->isExamTeacher($exam, $userId);
        $hasActiveSession = ExamControlPointSession::query()
            ->where('examen_id', $exam->id)
            ->where('usuario_id', $userId)
            ->where('activo', true)
            ->exists();

        return [
            'exam_id' => (int) $exam->id,
            'server_now' => $now->toIso8601String(),
            'end_at' => $end->toIso8601String(),
            'seconds_remaining' => $remainingSeconds,
            'warning_threshold_seconds' => self::WARNING_MINUTES * 60,
            'extension_used' => $extension !== null,
            'can_extend' => $isTeacher
                && $hasActiveSession
                && $remainingSeconds > 0
                && $remainingSeconds <= self::WARNING_MINUTES * 60
                && $extension === null,
            'extension' => $extension === null
                ? null
                : [
                    'id' => (int) $extension->id,
                    'minutes' => (int) $extension->minutos,
                    'end_at' => $extension->hora_fin_nueva
                        ->copy()
                        ->setTimezone(self::TIMEZONE)
                        ->toIso8601String(),
                ],
        ];
    }

    private function examTimes(Exam $exam): array
    {
        $date = $exam->fecha instanceof \DateTimeInterface
            ? $exam->fecha->format('Y-m-d')
            : (string) $exam->fecha;

        $start = CarbonImmutable::parse(
            $date . ' ' . $exam->hora_inicio,
            self::TIMEZONE,
        );
        $end = CarbonImmutable::parse(
            $date . ' ' . $exam->hora_fin,
            self::TIMEZONE,
        );

        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }

    private function userCanOperateExam(Exam $exam, int $userId): bool
    {
        return $this->isExamTeacher($exam, $userId)
            || ExamControlPointSession::query()
                ->where('examen_id', $exam->id)
                ->where('usuario_id', $userId)
                ->exists();
    }

    private function isExamTeacher(Exam $exam, int $userId): bool
    {
        return (int) ($exam->courseGroup?->docente_id ?? 0) === $userId;
    }
}
