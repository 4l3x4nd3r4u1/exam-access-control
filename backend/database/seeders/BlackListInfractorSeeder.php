<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\EmailDomain;
use App\Models\EnrollmentStatus;
use App\Models\Exam;
use App\Models\ExamStudent;
use App\Models\ExamStudentStatus;
use App\Models\ExamType;
use App\Models\Room;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class BlackListInfractorSeeder extends Seeder
{
    /**
     * Crea estudiantes con antecedentes de expulsiones e inhabilitaciones
     * para verificar la HU 30 (Registro de infractores / Estudiantes con antecedentes).
     */
    public function run(): void
    {
        $emailDomainId = EmailDomain::where('dominio', '@est.umss.edu')->value('id')
            ?? EmailDomain::value('id');

        $teacher = User::where('email', 'ana.morales@umss.edu.bo')->first()
            ?? User::whereHas('roles', fn($q) => $q->where('nombre', 'DOCENTE'))->first()
            ?? User::first();

        $auxiliar = User::whereHas('roles', fn($q) => $q->where('nombre', 'AUXILIAR'))->first()
            ?? $teacher;

        // Materias y grupos
        $materia1 = Course::firstOrCreate(
            ['sigla' => 'INF110'],
            ['nombre' => 'Introduccion a la Programacion', 'activo' => true]
        );
        $materia2 = Course::firstOrCreate(
            ['sigla' => 'INF210'],
            ['nombre' => 'Estructura de Datos', 'activo' => true]
        );

        $grupo1 = CourseGroup::firstOrCreate(
            ['materia_id' => $materia1->id, 'grupo' => 'G:1', 'gestion' => '2/2026'],
            ['docente_id' => $teacher->id, 'activo' => true]
        );
        $grupo2 = CourseGroup::firstOrCreate(
            ['materia_id' => $materia2->id, 'grupo' => 'G:1', 'gestion' => '2/2026'],
            ['docente_id' => $teacher->id, 'activo' => true]
        );

        $aula1 = Room::firstOrCreate(
            ['nombre' => 'Aula 691-A'],
            ['capacidad' => 60, 'activo' => true]
        );
        $aula2 = Room::firstOrCreate(
            ['nombre' => 'Aula 691-B'],
            ['capacidad' => 50, 'activo' => true]
        );

        $tipoExamen = ExamType::firstOrCreate(
            ['nombre' => 'PRIMER_PARCIAL'],
            ['descripcion' => 'Primer Parcial']
        );

        $examen1 = Exam::firstOrCreate(
            ['materia_grupo_id' => $grupo1->id, 'tipo_examen_id' => $tipoExamen->id],
            [
                'fecha' => '2026-11-15',
                'hora_inicio' => '08:00:00',
                'hora_fin' => '10:00:00',
                'activo' => true,
            ]
        );

        $examen2 = Exam::firstOrCreate(
            ['materia_grupo_id' => $grupo2->id, 'tipo_examen_id' => $tipoExamen->id],
            [
                'fecha' => '2026-11-20',
                'hora_inicio' => '14:00:00',
                'hora_fin' => '16:00:00',
                'activo' => true,
            ]
        );

        $expelledStatusId = ExamStudentStatus::firstOrCreate(
            ['nombre' => 'EXPULSADO'],
            ['descripcion' => 'Expulsado por infracción de normas']
        )->id;

        $inhabStatusId = EnrollmentStatus::firstOrCreate(
            ['nombre' => 'INHABILITADO'],
            ['descripcion' => 'Inhabilitado para rendir examen']
        )->id;

        $password = Hash::make('password123');

        // Estudiante 1: Wendy Alvarez (4 antecedentes: 2 expulsiones + 2 inhabilitaciones)
        $userWendy = User::updateOrCreate(
            ['ci' => '7800127'],
            [
                'nombre' => 'ALVAREZ CESPEDES WENDY',
                'email' => 'wendy.alvarez@est.umss.edu',
                'email_id' => $emailDomainId,
                'contrasena' => $password,
                'activo' => true,
            ]
        );
        Student::updateOrCreate(
            ['usuario_id' => $userWendy->id],
            ['codigo_sis' => 202600127]
        );

        // Estudiante 2: Valeria Camacho (2 antecedentes: 1 expulsión + 1 inhabilitación)
        $userValeria = User::updateOrCreate(
            ['ci' => '8530003'],
            [
                'nombre' => 'CAMACHO QUISPE VALERIA',
                'email' => 'valeria.camacho@est.umss.edu',
                'email_id' => $emailDomainId,
                'contrasena' => $password,
                'activo' => true,
            ]
        );
        Student::updateOrCreate(
            ['usuario_id' => $userValeria->id],
            ['codigo_sis' => 202093003]
        );

        // Estudiante 3: Javier Mendoza (1 expulsión)
        $userJavier = User::updateOrCreate(
            ['ci' => '6458921'],
            [
                'nombre' => 'MENDOZA TORREZ JAVIER',
                'email' => 'javier.mendoza@est.umss.edu',
                'email_id' => $emailDomainId,
                'contrasena' => $password,
                'activo' => true,
            ]
        );
        Student::updateOrCreate(
            ['usuario_id' => $userJavier->id],
            ['codigo_sis' => 202601844]
        );

        // ==========================================
        // Registrar Expulsiones en registro_acceso_examen y examen_estudiante
        // ==========================================
        $expulsiones = [
            // Wendy en Examen 1
            [
                'exam_id' => $examen1->id,
                'aula_id' => $aula1->id,
                'user_id_estudiante' => $userWendy->id,
                'user_id_operador' => $auxiliar->id,
                'fecha' => '2026-11-15',
                'hora' => '08:45:00',
                'resultado' => 'EXPULSION',
                'observacion' => 'Uso de teléfono móvil con apuntes durante la prueba',
            ],
            // Wendy en Examen 2
            [
                'exam_id' => $examen2->id,
                'aula_id' => $aula2->id,
                'user_id_estudiante' => $userWendy->id,
                'user_id_operador' => $teacher->id,
                'fecha' => '2026-11-20',
                'hora' => '14:30:00',
                'resultado' => 'EXPULSION',
                'observacion' => 'Intento de suplantación y posesión de material no autorizado',
            ],
            // Valeria en Examen 2
            [
                'exam_id' => $examen2->id,
                'aula_id' => $aula2->id,
                'user_id_estudiante' => $userValeria->id,
                'user_id_operador' => $auxiliar->id,
                'fecha' => '2026-11-20',
                'hora' => '15:10:00',
                'resultado' => 'EXPULSION',
                'observacion' => 'Comunicación no autorizada entre estudiantes durante el examen',
            ],
            // Javier en Examen 1
            [
                'exam_id' => $examen1->id,
                'aula_id' => $aula1->id,
                'user_id_estudiante' => $userJavier->id,
                'user_id_operador' => $auxiliar->id,
                'fecha' => '2026-11-15',
                'hora' => '09:15:00',
                'resultado' => 'EXPULSION',
                'observacion' => 'Apuntes y fórmulas ocultas en el reverso de la calculadora',
            ],
        ];

        foreach ($expulsiones as $exp) {
            DB::table('registro_acceso_examen')->updateOrInsert(
                [
                    'exam_id' => $exp['exam_id'],
                    'user_id_estudiante' => $exp['user_id_estudiante'],
                    'resultado' => 'EXPULSION',
                ],
                array_merge($exp, [
                    'created_at' => "{$exp['fecha']} {$exp['hora']}",
                    'updated_at' => "{$exp['fecha']} {$exp['hora']}",
                ])
            );

            ExamStudent::updateOrCreate(
                [
                    'examen_id' => $exp['exam_id'],
                    'usuario_id' => $exp['user_id_estudiante'],
                ],
                [
                    'aula_id' => $exp['aula_id'],
                    'estado_id' => $expelledStatusId,
                    'motivo_expulsion' => $exp['observacion'],
                    'hora_ingreso' => "{$exp['fecha']} {$exp['hora']}",
                    'updated_at' => "{$exp['fecha']} {$exp['hora']}",
                ]
            );
        }

        // ==========================================
        // Registrar Inhabilitaciones en registro_auditoria
        // ==========================================
        $inhabilitaciones = [
            // Wendy inhabilitada en grupo 1
            [
                'usuario_id' => $teacher->id,
                'accion' => 'CAMBIAR_ESTADO_HABILITACION',
                'entidad_tipo' => 'inscripcion',
                'entidad_id' => null,
                'detalles' => json_encode([
                    'estudiante_id' => $userWendy->id,
                    'course_group_id' => $grupo1->id,
                    'estado_anterior' => 1,
                    'estado_nuevo' => $inhabStatusId,
                    'estado_nuevo_nombre' => 'INHABILITADO',
                    'motivo' => 'Infracción reiterada de normas académicas en laboratorios',
                ], JSON_UNESCAPED_UNICODE),
                'fecha' => '2026-11-10 10:00:00',
            ],
            // Wendy inhabilitada en grupo 2
            [
                'usuario_id' => $teacher->id,
                'accion' => 'CAMBIAR_ESTADO_HABILITACION',
                'entidad_tipo' => 'inscripcion',
                'entidad_id' => null,
                'detalles' => json_encode([
                    'estudiante_id' => $userWendy->id,
                    'course_group_id' => $grupo2->id,
                    'estado_anterior' => 1,
                    'estado_nuevo' => $inhabStatusId,
                    'estado_nuevo_nombre' => 'INHABILITADO',
                    'motivo' => 'Entrega de proyecto final plagiado',
                ], JSON_UNESCAPED_UNICODE),
                'fecha' => '2026-11-12 11:30:00',
            ],
            // Valeria inhabilitada en grupo 2
            [
                'usuario_id' => $teacher->id,
                'accion' => 'CAMBIAR_ESTADO_HABILITACION',
                'entidad_tipo' => 'inscripcion',
                'entidad_id' => null,
                'detalles' => json_encode([
                    'estudiante_id' => $userValeria->id,
                    'course_group_id' => $grupo2->id,
                    'estado_anterior' => 1,
                    'estado_nuevo' => $inhabStatusId,
                    'estado_nuevo_nombre' => 'INHABILITADO',
                    'motivo' => 'Incumplimiento del reglamento de evaluación continua',
                ], JSON_UNESCAPED_UNICODE),
                'fecha' => '2026-11-11 18:30:00',
            ],
        ];

        foreach ($inhabilitaciones as $inhab) {
            DB::table('registro_auditoria')->insert(array_merge($inhab, [
                'created_at' => $inhab['fecha'],
            ]));
        }
    }
}
