<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\EmailDomain;
use App\Models\Exam;
use App\Models\ExamControlPointSession;
use App\Models\ExamRoom;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;

class ExamControlPointSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_teacher_can_claim_and_release_a_control_point(): void
    {
        [$exam, $room, $teacher] = $this->createExamWithOperator();

        $claim = $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/claim");

        $claim->assertCreated()
            ->assertJsonPath('data.session.exam_id', $exam->id)
            ->assertJsonPath('data.session.room_id', $room->id)
            ->assertJsonPath('data.session.operator_id', $teacher->id)
            ->assertJsonPath('data.session.active', true);

        $this->assertDatabaseHas('examen_punto_control_sesion', [
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'usuario_id' => $teacher->id,
            'activo' => true,
        ]);

        $release = $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/release");

        $release->assertOk()
            ->assertJsonPath('data.session.active', false);

        $this->assertDatabaseHas('examen_punto_control_sesion', [
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'usuario_id' => $teacher->id,
            'activo' => false,
        ]);

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/release")
            ->assertOk()
            ->assertJsonPath('data.session', null);
    }

    public function test_two_authorized_users_can_claim_the_same_control_point(): void
    {
        [$exam, $room, $teacher, $assistant] = $this->createExamWithOperator();

        $url = "/api/exams/{$exam->id}/control-points/{$room->id}/claim";

        $this->withHeaders($this->authHeaders($assistant))
            ->postJson($url)
            ->assertCreated();

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson($url)
            ->assertCreated()
            ->assertJsonPath('data.session.operator_id', $teacher->id);

        $this->assertDatabaseCount('examen_punto_control_sesion', 2);
        $this->assertDatabaseHas('examen_punto_control_sesion', [
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'usuario_id' => $assistant->id,
            'activo' => true,
        ]);
        $this->assertDatabaseHas('examen_punto_control_sesion', [
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'usuario_id' => $teacher->id,
            'activo' => true,
        ]);
    }

    public function test_exam_list_includes_the_active_control_point_operator(): void
    {
        [$exam, $room, $teacher] = $this->createExamWithOperator();

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/claim")
            ->assertCreated();

        $this->withHeaders($this->authHeaders($teacher))
            ->getJson('/api/exams')
            ->assertOk()
            ->assertJsonPath('data.0.can_interact', true)
            ->assertJsonPath('data.0.rooms.0.room_id', (string) $room->id)
            ->assertJsonPath('data.0.rooms.0.occupied', true)
            ->assertJsonPath('data.0.rooms.0.occupied_by.user_id', $teacher->id)
            ->assertJsonPath('data.0.rooms.0.occupied_by_me', true)
            ->assertJsonCount(1, 'data.0.rooms.0.occupied_operators');
    }

    public function test_exam_list_ignores_released_control_point_sessions(): void
    {
        [$exam, $room, $teacher] = $this->createExamWithOperator();

        ExamControlPointSession::create([
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'usuario_id' => $teacher->id,
            'inicio' => now()->subMinutes(10),
            'fin' => now()->subMinutes(5),
            'ultima_actividad' => now()->subMinutes(5),
            'activo' => false,
        ]);

        $this->withHeaders($this->authHeaders($teacher))
            ->getJson('/api/exams')
            ->assertOk()
            ->assertJsonPath('data.0.rooms.0.occupied', false)
            ->assertJsonPath('data.0.rooms.0.occupied_by', null)
            ->assertJsonPath('data.0.rooms.0.occupied_by_me', false);
    }
    
    public function test_multiple_assistants_can_operate_the_same_room_simultaneously(): void
    {
        [$exam, $room, $teacher, $assistant] = $this->createExamWithOperator();

        $additionalAssistant = $this->createUser(
            'Auxiliar Adicional',
            'auxiliar-adicional@umss.edu.bo',
            EmailDomain::first()?->id
        );

        DB::table('examen_aula_auxiliar')->insert([
            [
                'examen_id' => $exam->id,
                'aula_id' => $room->id,
                'auxiliar_id' => $assistant->id,
            ],
            [
                'examen_id' => $exam->id,
                'aula_id' => $room->id,
                'auxiliar_id' => $additionalAssistant->id,
            ],
        ]);

        $claimUrl = "/api/exams/{$exam->id}/control-points/{$room->id}/claim";
        $releaseUrl = "/api/exams/{$exam->id}/control-points/{$room->id}/release";

        $this->withHeaders($this->authHeaders($additionalAssistant))
            ->getJson('/api/exams')
            ->assertOk()
            ->assertJsonPath('data.0.can_interact', true);

        $this->withHeaders($this->authHeaders($assistant))
            ->postJson($claimUrl)
            ->assertCreated();

        $this->withHeaders($this->authHeaders($additionalAssistant))
            ->postJson($claimUrl)
            ->assertCreated()
            ->assertJsonPath('data.session.operator_id', $additionalAssistant->id);

        $this->assertDatabaseCount('examen_punto_control_sesion', 2);

        $this->withHeaders($this->authHeaders($assistant))
            ->postJson($releaseUrl)
            ->assertOk()
            ->assertJsonPath('data.session.active', false);

        $this->assertDatabaseHas('examen_punto_control_sesion', [
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'usuario_id' => $additionalAssistant->id,
            'activo' => true,
        ]);

        $this->withHeaders($this->authHeaders($additionalAssistant))
            ->postJson($releaseUrl)
            ->assertOk()
            ->assertJsonPath('data.session.active', false);
    }

    public function test_assistant_assigned_to_exam_can_claim_another_exam_room(): void
    {
        [$exam, $assignedRoom, $teacher, $assistant] = $this->createExamWithOperator();

        $otherAssistant = $this->createUser(
            'Auxiliar de otra aula',
            'auxiliar-otra-aula@umss.edu.bo',
            EmailDomain::first()?->id
        );

        $otherRoom = Room::create([
            'nombre' => 'Segunda aula de control temporal',
            'capacidad' => 30,
        ]);

        ExamRoom::create([
            'examen_id' => $exam->id,
            'aula_id' => $otherRoom->id,
            'cupo_asignado' => 30,
            'auxiliar_id' => $otherAssistant->id,
        ]);

        $this->withHeaders($this->authHeaders($assistant))
            ->postJson("/api/exams/{$exam->id}/control-points/{$otherRoom->id}/claim")
            ->assertCreated()
            ->assertJsonPath('data.session.exam_id', $exam->id)
            ->assertJsonPath('data.session.room_id', $otherRoom->id)
            ->assertJsonPath('data.session.operator_id', $assistant->id)
            ->assertJsonPath('data.session.active', true);
    }

    public function test_user_cannot_claim_two_different_rooms_in_the_same_exam(): void
    {
        [$exam, $room, $teacher] = $this->createExamWithOperator();

        $otherRoom = Room::create([
            'nombre' => 'Segunda aula',
            'capacidad' => 20,
        ]);

        ExamRoom::create([
            'examen_id' => $exam->id,
            'aula_id' => $otherRoom->id,
            'cupo_asignado' => 20,
            'auxiliar_id' => $teacher->id,
        ]);

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/claim")
            ->assertCreated();

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$otherRoom->id}/claim")
            ->assertStatus(409);

        $this->assertDatabaseCount('examen_punto_control_sesion', 1);
    }

    private function createExamWithOperator(): array
    {
        $emailDomain = EmailDomain::first();
        $teacher = $this->createUser('Docente Control', 'docente-control@umss.edu.bo', $emailDomain?->id);
        $assistant = $this->createUser('Auxiliar Control', 'auxiliar-control@umss.edu.bo', $emailDomain?->id);

        $course = Course::first();
        $courseGroup = CourseGroup::create([
            'materia_id' => $course->id,
            'grupo' => '1',
            'gestion' => '2/2026',
            'docente_id' => $teacher->id,
            'activo' => true,
        ]);

        $now = CarbonImmutable::now('America/La_Paz');
        $exam = Exam::create([
            'materia_grupo_id' => $courseGroup->id,
            'tipo_examen_id' => 1,
            'fecha' => $now->format('Y-m-d'),
            'hora_inicio' => $now->subMinutes(5)->format('H:i:s'),
            'hora_fin' => $now->addMinutes(55)->format('H:i:s'),
            'activo' => true,
        ]);

        $room = Room::create([
            'nombre' => 'Aula de control temporal',
            'capacidad' => 30,
        ]);

        ExamRoom::create([
            'examen_id' => $exam->id,
            'aula_id' => $room->id,
            'cupo_asignado' => 30,
            'auxiliar_id' => $assistant->id,
        ]);

        return [$exam, $room, $teacher, $assistant];
    }

    private function createUser(string $name, string $email, ?int $emailDomainId): User
    {
        return User::create([
            'nombre' => $name,
            'email' => $email,
            'contrasena' => bcrypt('password123'),
            'activo' => true,
            'email_id' => $emailDomainId,
        ]);
    }

    private function authHeaders(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . JWTAuth::fromUser($user),
        ];
    }
}