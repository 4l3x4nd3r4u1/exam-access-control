<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\EmailDomain;
use App\Models\Exam;
use App\Models\ExamRoom;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class ExamExtensionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_teacher_can_extend_exam_during_last_ten_minutes(): void
    {
        [$exam, $room, $teacher] = $this->createExamNearEnd();

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/claim")
            ->assertCreated();

        $extension = $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/extend", ['minutes' => 10]);

        $extension->assertCreated()
            ->assertJsonPath('data.exam_id', $exam->id)
            ->assertJsonPath('data.minutes', 10);

        $this->assertDatabaseHas('examen_extension', [
            'examen_id' => $exam->id,
            'usuario_id_docente' => $teacher->id,
            'minutos' => 10,
        ]);

        $this->withHeaders($this->authHeaders($teacher))
            ->getJson("/api/exams/{$exam->id}/control-point-timer")
            ->assertOk()
            ->assertJsonPath('data.extension_used', true)
            ->assertJsonPath('data.can_extend', false);

        $this->withHeaders($this->authHeaders($teacher))
            ->postJson("/api/exams/{$exam->id}/extend", ['minutes' => 5])
            ->assertStatus(422);
    }

    public function test_only_the_teacher_with_an_active_point_can_extend(): void
    {
        [$exam, $room, , $assistant] = $this->createExamNearEnd();

        $this->withHeaders($this->authHeaders($assistant))
            ->postJson("/api/exams/{$exam->id}/control-points/{$room->id}/claim")
            ->assertCreated();

        $this->withHeaders($this->authHeaders($assistant))
            ->postJson("/api/exams/{$exam->id}/extend", ['minutes' => 10])
            ->assertForbidden();
    }

    private function createExamNearEnd(): array
    {
        $emailDomain = EmailDomain::first();
        $teacher = $this->createUser('Docente Extension', 'docente-extension@umss.edu.bo', $emailDomain?->id);
        $assistant = $this->createUser('Auxiliar Extension', 'auxiliar-extension@umss.edu.bo', $emailDomain?->id);
        $course = Course::first();
        $courseGroup = CourseGroup::create([
            'materia_id' => $course->id,
            'grupo' => '9',
            'gestion' => '2/2026',
            'docente_id' => $teacher->id,
            'activo' => true,
        ]);

        $now = CarbonImmutable::now('America/La_Paz');
        $exam = Exam::create([
            'materia_grupo_id' => $courseGroup->id,
            'tipo_examen_id' => 1,
            'fecha' => $now->format('Y-m-d'),
            'hora_inicio' => $now->subMinutes(30)->format('H:i:s'),
            'hora_fin' => $now->addMinutes(5)->format('H:i:s'),
            'activo' => true,
        ]);

        $room = Room::create([
            'nombre' => 'Aula de extensión temporal',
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
