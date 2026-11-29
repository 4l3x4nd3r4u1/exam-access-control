<?php

namespace Database\Seeders;

use App\Models\Exam;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DetailedReportExampleSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Encontrar el examen que tiene estudiantes asignados
        $examId = DB::table('examen_estudiante')
            ->select('examen_id', DB::raw('count(*) as total'))
            ->groupBy('examen_id')
            ->orderByDesc('total')
            ->value('examen_id');

        if (!$examId) {
            $this->command?->error('No se encontró ningún examen con estudiantes asignados.');
            return;
        }

        $exam = Exam::with(['courseGroup', 'examRooms'])->find($examId);
        if (!$exam) {
            $this->command?->error("Examen ID {$examId} no encontrado.");
            return;
        }

        // 2. Asegurar que el examen figure como finalizado (fecha pasada)
        $pastDate = Carbon::now('America/La_Paz')->subDays(2)->format('Y-m-d');
        DB::table('examen')->where('id', $exam->id)->update([
            'fecha' => $pastDate,
            'hora_inicio' => '08:00:00',
            'hora_fin' => '10:00:00',
            'activo' => true,
        ]);

        $operator = User::where('email', 'juan.perez@umss.edu.bo')->first()
            ?? User::first();

        $aulaId = DB::table('examen_aula')->where('examen_id', $exam->id)->value('aula_id')
            ?? DB::table('aula')->value('id')
            ?? 1;

        $presenteStatusId = DB::table('estado_examen_estudiante')->where('nombre', 'like', '%PRESENTE%')->value('id') ?? 2;
        $expulsadoStatusId = DB::table('estado_examen_estudiante')->where('nombre', 'like', '%EXPULS%')->value('id') ?? 4;

        $studentRows = DB::table('examen_estudiante')
            ->where('examen_id', $exam->id)
            ->get();

        if ($studentRows->isEmpty()) {
            $this->command?->warn("El examen {$exam->id} no tiene estudiantes.");
            return;
        }

        // Nombres reales para reemplazar los nombres genéricos "Estudiante G2 Número X"
        $realStudentNames = [
            'ALVAREZ CESPEDES WENDY',
            'CAMACHO QUISPE VALERIA',
            'ARCE GUTIERREZ LAURA',
            'FLORES MAMANI CARLOS',
            'QUISPE CONDORI JORGE',
            'TORREZ VARGAS MARIANA',
            'RODRIGUEZ LOPEZ KEVIN',
            'GUTIERREZ ROCHA DANIELA',
            'FERNANDEZ PEREZ CRISTIAN',
            'MORALES ROJAS ANDREA',
            'SANCHEZ CALLE RODRIGO',
            'VILLARROEL RIOS CAMILA',
            'CASTILLO CRUZ MATEO',
            'HERRERA CHAVEZ LUCIA',
            'MEDRANO SILVA GABRIEL',
            'PAREDES GUZMAN NATALIA',
            'SOLIZ DELGADO ADRIAN',
            'MENDOZA ORTIZ ELENA',
            'AYALA ZEBALLOS DIEGO',
            'CLAROS BENITEZ VALENTINA',
            'VARGAS CHOQUE SEBASTIAN',
            'NOGALES MIRANDA PAOLA',
            'SERRANO MONTAÑO ALEJANDRO',
            'CABALLERO LIMA SOFIA',
            'CORDOVA NAVARRO FABIAN',
            'RIVERA SALAZAR MELANIE',
            'PEÑALOZA TERCEROS BRUNO',
            'SALGUERO APONTE ISABELLA',
            'CHACON ESPINOZA LUCAS',
            'ZAMBRANA SOLARES CARLA',
            'MONTESINOS PRADO LEONARDO',
            'BARRIENTOS SUAREZ VALERY',
            'URQUIDI AGUILAR MARCO',
            'GUZMAN TARIFA FABIOLA',
            'ESCOBAR CACERES JAVIER',
        ];

        // 3. Asignar nombres reales y Códigos SIS únicos basados en el usuario_id
        $idx = 0;
        $students = [];
        foreach ($studentRows as $row) {
            $nombre = $realStudentNames[$idx % count($realStudentNames)];
            
            DB::table('usuario')->where('id', $row->usuario_id)->update([
                'nombre' => $nombre,
            ]);

            // Generar código SIS único de 9 dígitos derivado de su ID
            $sisNumber = (int) ('2026' . str_pad((string) $row->usuario_id, 5, '0', STR_PAD_LEFT));

            DB::table('estudiante')->updateOrInsert(
                ['usuario_id' => $row->usuario_id],
                [
                    'codigo_sis' => $sisNumber,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            $students[] = [
                'examen_id' => $row->examen_id,
                'usuario_id' => $row->usuario_id,
                'student_name' => $nombre,
                'codigo_sis' => (string) $sisNumber,
            ];
            $idx++;
        }

        // Limpiar registros previos de prueba
        DB::table('registro_acceso_examen')->where('exam_id', $exam->id)->delete();
        DB::table('registro_auditoria')
            ->where('entidad_tipo', 'examen')
            ->where('entidad_id', $exam->id)
            ->whereIn('accion', ['GENERAR_REPORTE_EXAMEN', 'REGISTRAR_INFORMACION_RELATIVA'])
            ->delete();

        // A. 20 Ingresos normales (PERMITIDO)
        $ingresos = array_slice($students, 0, 20);
        $min = 10;
        foreach ($ingresos as $st) {
            $time = sprintf('08:%02d:00', $min++);
            $timestamp = "{$pastDate} {$time}";

            DB::table('examen_estudiante')
                ->where('examen_id', $st['examen_id'])
                ->where('usuario_id', $st['usuario_id'])
                ->update([
                    'hora_ingreso' => $timestamp,
                    'estado_id' => $presenteStatusId,
                    'observaciones' => null,
                    'motivo_expulsion' => null,
                ]);

            DB::table('registro_acceso_examen')->insert([
                'exam_id' => $exam->id,
                'user_id_estudiante' => $st['usuario_id'],
                'user_id_operador' => $operator->id,
                'aula_id' => $aulaId,
                'resultado' => 'PERMITIDO',
                'observacion' => null,
                'fecha' => $pastDate,
                'hora' => $time,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // B. 3 Observaciones / Autorizaciones (EXCEPCION y REGISTRAR_INFORMACION_RELATIVA)
        $observados = array_slice($students, 20, 3);
        $obsTextos = [
            'Estudiante ingresa con credencial digital presentada en dispositivo móvil.',
            'Estudiante inhabilitado administrativamente ingresa bajo autorización escrita del docente.',
            'Estudiante ingresa 15 minutos tarde con permiso especial de jefatura de carrera.',
        ];
        $i = 0;
        foreach ($observados as $st) {
            $time = sprintf('08:%02d:00', 32 + $i * 4);
            $timestamp = "{$pastDate} {$time}";
            $texto = $obsTextos[$i % count($obsTextos)];

            DB::table('examen_estudiante')
                ->where('examen_id', $st['examen_id'])
                ->where('usuario_id', $st['usuario_id'])
                ->update([
                    'hora_ingreso' => $timestamp,
                    'estado_id' => $presenteStatusId,
                    'observaciones' => $texto,
                    'motivo_expulsion' => null,
                ]);

            DB::table('registro_acceso_examen')->insert([
                'exam_id' => $exam->id,
                'user_id_estudiante' => $st['usuario_id'],
                'user_id_operador' => $operator->id,
                'aula_id' => $aulaId,
                'resultado' => 'EXCEPCION',
                'observacion' => $texto,
                'fecha' => $pastDate,
                'hora' => $time,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('registro_auditoria')->insert([
                'usuario_id' => $operator->id,
                'accion' => 'REGISTRAR_INFORMACION_RELATIVA',
                'entidad_tipo' => 'examen',
                'entidad_id' => $exam->id,
                'detalles' => json_encode([
                    'examen_id' => $exam->id,
                    'estudiante_id' => $st['usuario_id'],
                    'nombre_estudiante' => $st['student_name'],
                    'codigo_sis' => $st['codigo_sis'],
                    'aula' => 'Aula 691A',
                    'fecha_hora' => $timestamp,
                    'descripcion' => $texto,
                    'responsable' => $operator->nombre,
                ], JSON_UNESCAPED_UNICODE),
                'fecha' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $i++;
        }

        // C. 2 Expulsiones (EXPULSION)
        $expulsados = array_slice($students, 23, 2);
        $motivos = [
            'Intento de suplantación de identidad detectado al momento del control en el aula.',
            'Uso no autorizado de material de apoyo y celular durante la evaluación.',
        ];
        $j = 0;
        foreach ($expulsados as $st) {
            $time = sprintf('08:%02d:00', 48 + $j * 4);
            $timestamp = "{$pastDate} {$time}";
            $motivo = $motivos[$j % count($motivos)];

            DB::table('examen_estudiante')
                ->where('examen_id', $st['examen_id'])
                ->where('usuario_id', $st['usuario_id'])
                ->update([
                    'hora_ingreso' => $timestamp,
                    'estado_id' => $expulsadoStatusId,
                    'motivo_expulsion' => $motivo,
                ]);

            DB::table('registro_acceso_examen')->insert([
                'exam_id' => $exam->id,
                'user_id_estudiante' => $st['usuario_id'],
                'user_id_operador' => $operator->id,
                'aula_id' => $aulaId,
                'resultado' => 'EXPULSION',
                'observacion' => $motivo,
                'fecha' => $pastDate,
                'hora' => $time,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $j++;
        }

        // D. 1 Reporte de Incidente General del examen
        DB::table('registro_auditoria')->insert([
            'usuario_id' => $operator->id,
            'accion' => 'GENERAR_REPORTE_EXAMEN',
            'entidad_tipo' => 'examen',
            'entidad_id' => $exam->id,
            'detalles' => json_encode([
                'examen_id' => $exam->id,
                'descripcion' => 'A las 09:15 se registró un corte transitorio del suministro eléctrico en el bloque norte por 10 minutos. Se mantuvo el orden en el aula y se extendió el horario de finalización.',
                'fecha_hora' => "{$pastDate} 09:20:00",
                'responsable' => $operator->nombre,
            ], JSON_UNESCAPED_UNICODE),
            'fecha' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->command?->info("¡Datos de prueba cargados con éxito para el examen ID {$exam->id} con nombres reales y Código SIS!");
    }
}
