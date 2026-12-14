<?php

namespace Tests\Feature;

use App\Mail\ExamTeacherInvitationMail;
use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\Exam;
use App\Models\ExamRoom;
use App\Models\ExamStudent;
use App\Models\ExamStudentStatus;
use App\Models\ExamType;
use App\Models\Room;
use App\Models\Student;
use App\Models\StudentCourseEnrollment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class ExamInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $invitee;
    private User $otherTeacher;
    private CourseGroup $courseGroup;
    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->owner = User::where('email', 'ana.morales@umss.edu.bo')->firstOrFail();
        $this->invitee = User::where('email', 'juan.perez@umss.edu.bo')->firstOrFail();
        $this->otherTeacher = User::where('email', 'carlos.mendoza@umss.edu.bo')->firstOrFail();

        $this->courseGroup = CourseGroup::create([
            'materia_id' => Course::firstOrFail()->id,
            'grupo' => 'INV-1',
            'gestion' => '2/2026',
            'docente_id' => $this->owner->id,
            'activo' => true,
        ]);

        $this->exam = Exam::create([
            'materia_grupo_id' => $this->courseGroup->id,
            'tipo_examen_id' => ExamType::firstOrFail()->id,
            'fecha' => now('America/La_Paz')->addDays(5)->format('Y-m-d'),
            'hora_inicio' => '09:00',
            'hora_fin' => '10:30',
            'activo' => true,
        ]);
    }

    private function headersFor(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . JWTAuth::fromUser($user),
            'Content-Type' => 'application/json',
        ];
    }

    public function test_responsible_teacher_can_invite_and_email_contains_custom_message(): void
    {
        Mail::fake();

        $message = 'Te invito a colaborar en el control y revisión del examen.';

        $response = $this->withHeaders($this->headersFor($this->owner))
            ->postJson("/api/exams/{$this->exam->id}/invitations", [
                'invitedTeacherId' => $this->invitee->id,
                'message' => $message,
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mail_sent', true)
            ->assertJsonPath('data.invited_teacher.email', $this->invitee->email);

        $this->assertDatabaseHas('examen_invitacion', [
            'examen_id' => $this->exam->id,
            'docente_invitado_id' => $this->invitee->id,
            'docente_invitador_id' => $this->owner->id,
            'mensaje' => $message,
            'correo_estado' => 'ENVIADO',
        ]);

        Mail::assertSent(
            ExamTeacherInvitationMail::class,
            function (ExamTeacherInvitationMail $mail) use ($message): bool {
                $mail->assertSeeInHtml($message);
                $mail->assertSeeInHtml('No necesitas aceptar la invitación.');

                return $mail->hasTo($this->invitee->email)
                    && $mail->invitation->mensaje === $message;
            }
        );
    }

    
    public function test_invited_teacher_can_see_pending_shared_exam_without_accepting(): void
    {
        Mail::fake();

        $this->withHeaders($this->headersFor($this->owner))
            ->postJson("/api/exams/{$this->exam->id}/invitations", [
                'invitedTeacherId' => $this->invitee->id,
                'message' => 'Participa en este examen, por favor.',
            ])
            ->assertCreated();

        $inviteeHeaders = $this->headersFor($this->invitee);

        $this->withHeaders($inviteeHeaders)
            ->getJson('/api/shared-exams')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'PENDIENTE')
            ->assertJsonPath('data.0.is_co_teacher', true)
            ->assertJsonPath('data.0.exam.exam_id', $this->exam->id);

        $this->withHeaders($inviteeHeaders)
            ->getJson("/api/courses/{$this->courseGroup->id}/exams")
            ->assertOk()
            ->assertJsonFragment([
            'exam_id' => (string) $this->exam->id,
        ]);

        $this->withHeaders($this->headersFor($this->otherTeacher))
            ->getJson('/api/shared-exams')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }


    public function test_invitation_cannot_be_duplicated(): void
    {
        Mail::fake();
        $payload = [
            'invitedTeacherId' => $this->invitee->id,
            'message' => 'Invitación de prueba.',
        ];

        $this->withHeaders($this->headersFor($this->owner))
            ->postJson("/api/exams/{$this->exam->id}/invitations", $payload)
            ->assertCreated();

        $this->withHeaders($this->headersFor($this->owner))
            ->postJson("/api/exams/{$this->exam->id}/invitations", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitedTeacherId');

        Mail::assertSentCount(1);
    }

    public function test_accepted_invitee_has_teacher_access_at_start_and_both_can_register_the_other_group(): void
    {
        Mail::fake();
        $this->exam->update(['hora_inicio' => '15:00:00', 'hora_fin' => '16:00:00']);
        $start = CarbonImmutable::parse($this->exam->fecha->format('Y-m-d').' 15:00:00', 'America/La_Paz');
        $this->travelTo($start->subSecond());

        $room = Room::create(['nombre' => 'Aula de examen compartido', 'capacidad' => 30]);
        ExamRoom::create([
            'examen_id' => $this->exam->id,
            'aula_id' => $room->id,
            'cupo_asignado' => 30,
        ]);
        $guestGroup = CourseGroup::create([
            'materia_id' => $this->courseGroup->materia_id,
            'grupo' => 'INV-2',
            'gestion' => $this->courseGroup->gestion,
            'docente_id' => $this->invitee->id,
            'activo' => true,
        ]);
        $hostStudent = $this->enrollStudent($this->courseGroup, 99001231);
        $guestStudent = $this->enrollStudent($guestGroup, 99001232);
        ExamStudent::create([
            'examen_id' => $this->exam->id,
            'usuario_id' => $hostStudent->usuario_id,
            'aula_id' => $room->id,
            'estado_id' => ExamStudentStatus::where('nombre', 'AUSENTE')->value('id'),
        ]);

        $base = "/api/exams/{$this->exam->id}";
        $claim = "{$base}/control-points/{$room->id}/claim";
        $hostHeaders = $this->headersFor($this->owner);
        $guestHeaders = $this->headersFor($this->invitee);
        $invitationId = $this->withHeaders($hostHeaders)->postJson("{$base}/invitations", [
            'invitedTeacherId' => $this->invitee->id,
            'message' => 'Colabora en el punto de control.',
        ])->assertCreated()->json('data.invitation_id');

        $this->withHeaders($guestHeaders)->getJson('/api/exams')
            ->assertOk()
            ->assertJsonPath('data.0.can_interact', false);
        $this->postJson($claim)->assertForbidden();
        $this->postJson("/api/shared-exams/invitations/{$invitationId}/accept", [
            'course_group_id' => $guestGroup->id,
        ])->assertOk();

        $this->getJson('/api/exams')->assertOk()
            ->assertJsonPath('server_now', $start->subSecond()->toISOString())
            ->assertJsonPath('data.0.starts_at', $start->toIso8601String())
            ->assertJsonPath('data.0.rooms.0.can_interact', true)
            ->assertJsonPath('data.0.student_group_ids', [$this->courseGroup->id, $guestGroup->id]);
        $this->postJson($claim)->assertUnprocessable();
        $this->travelTo($start);
        $this->postJson($claim)->assertCreated();

        foreach ([[$guestHeaders, $hostStudent], [$hostHeaders, $guestStudent]] as [$headers, $student]) {
            $this->withHeaders($headers)->postJson('/api/exam-access/check', [
                'identifier' => (string) $student->codigo_sis,
                'exam_id' => $this->exam->id,
                'room_id' => $room->id,
            ])->assertOk()->assertJsonPath('data.access.result', 'HABILITADO');
        }

        $this->withHeaders($guestHeaders)->postJson('/api/exam-access/during-exam/check', [
            'identifier' => (string) $guestStudent->codigo_sis,
            'exam_id' => $this->exam->id,
        ])->assertOk()->assertJsonPath('data.exam_student.result', 'PRESENTE');
        $this->travelTo($start->addMinutes(50));
        $this->getJson("{$base}/control-point-timer")->assertOk()->assertJsonPath('data.can_extend', true);
        $this->postJson("{$base}/extend", ['minutes' => 5])->assertCreated();
    }

    public function test_open_points_refresh_guest_groups_for_owner_and_assistant_after_acceptance(): void
    {
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse($this->exam->fecha->format('Y-m-d').' 09:05:00', Exam::TIMEZONE));
        $assistant = User::where('email', 'luis.herrera@umss.edu.bo')->firstOrFail();
        $room = Room::create(['nombre' => 'Control compartido', 'capacidad' => 30]);
        ExamRoom::create([
            'examen_id' => $this->exam->id,
            'aula_id' => $room->id,
            'auxiliar_id' => $assistant->id,
            'cupo_asignado' => 30,
        ]);
        $base = "/api/exams/{$this->exam->id}";
        $groupIds = [$this->courseGroup->id];
        $operators = [$this->owner, $assistant];
        foreach ($operators as $operator) {
            $this->withHeaders($this->headersFor($operator))
                ->postJson("{$base}/control-points/{$room->id}/claim")->assertCreated();
            $this->getJson("{$base}/control-point-timer")->assertOk()
                ->assertJsonPath('data.student_group_ids', $groupIds);
        }

        $students = [];
        foreach ([1, 2] as $number) {
            $group = CourseGroup::create([
                'materia_id' => $this->courseGroup->materia_id,
                'grupo' => "Compartido-{$number}",
                'gestion' => $this->courseGroup->gestion,
                'docente_id' => $this->invitee->id,
                'activo' => true,
            ]);
            $groupIds[] = $group->id;
            $students[] = $this->enrollStudent($group, 99002300 + $number);
        }
        $invitation = $this->withHeaders($this->headersFor($this->owner))
            ->postJson("{$base}/invitations", [
                'invitedTeacherId' => $this->invitee->id,
                'message' => 'Comparte tus dos grupos.',
            ])->assertCreated()->json('data.invitation_id');
        $this->withHeaders($this->headersFor($this->invitee))
            ->postJson("/api/shared-exams/invitations/{$invitation}/accept", [
                'course_group_ids' => array_slice($groupIds, 1),
            ])->assertOk();

        foreach ($operators as $index => $operator) {
            $this->withHeaders($this->headersFor($operator))
                ->getJson("{$base}/control-point-timer")->assertOk()
                ->assertJsonPath('data.student_group_ids', $groupIds);
            $student = $students[$index];
            $payload = ['exam_id' => $this->exam->id, 'identifier' => (string) $student->codigo_sis];
            $this->postJson('/api/exam-access/check', $payload + ['room_id' => $room->id])
                ->assertOk()->assertJsonPath('data.access.result', 'HABILITADO');
            $this->postJson('/api/exam-access/observations', $payload + ['observation' => 'Verificado'])
                ->assertSuccessful();
            $this->postJson('/api/exam-access/during-exam/check', $payload)->assertOk()
                ->assertJsonPath('data.exam_student.observations', 'Verificado');
        }
    }

    private function enrollStudent(CourseGroup $group, int $sis): Student
    {
        $user = User::create([
            'nombre' => "Estudiante {$sis}",
            'email' => "{$sis}@umss.edu.bo",
            'contrasena' => bcrypt('password123'),
            'activo' => true,
            'email_id' => $this->owner->email_id,
        ]);
        $student = Student::create(['codigo_sis' => $sis, 'usuario_id' => $user->id]);
        StudentCourseEnrollment::create(['usuario_id' => $user->id, 'materia_grupo_id' => $group->id]);

        return $student;
    }

    public function test_teacher_cannot_invite_to_an_exam_they_do_not_manage(): void
    {
        Mail::fake();

        $this->withHeaders($this->headersFor($this->otherTeacher))
            ->postJson("/api/exams/{$this->exam->id}/invitations", [
                'invitedTeacherId' => $this->invitee->id,
                'message' => 'Invitación no autorizada.',
            ])
            ->assertForbidden();

        Mail::assertNothingSent();
    }

    public function test_teacher_cannot_invite_themselves(): void
    {
        Mail::fake();

        $this->withHeaders($this->headersFor($this->owner))
            ->postJson("/api/exams/{$this->exam->id}/invitations", [
                'invitedTeacherId' => $this->owner->id,
                'message' => 'Invitación inválida.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invitedTeacherId');

        Mail::assertNothingSent();
    }
}
