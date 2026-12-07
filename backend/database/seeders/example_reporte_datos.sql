-- Script SQL para poblar datos de ejemplo en el Reporte de Examen
-- (20 Ingresos, 3 Observaciones, 2 Expulsiones y 1 Reporte de Incidencia General)

DO $$
DECLARE
    v_exam_id INT;
    v_operator_id INT;
    v_aula_id INT;
    v_status_presente INT;
    v_status_expulsado INT;
    v_student_rec RECORD;
    v_counter INT := 0;
    v_time TIME;
    v_timestamp TIMESTAMP;
    v_date DATE := CURRENT_DATE - INTERVAL '1 day';
BEGIN
    -- 1. Obtener el examen con estudiantes asignados (ej. el de 35 estudiantes)
    SELECT ee.examen_id INTO v_exam_id
    FROM examen_estudiante ee
    GROUP BY ee.examen_id
    ORDER BY COUNT(*) DESC
    LIMIT 1;

    IF v_exam_id IS NULL THEN
        RAISE NOTICE 'No se encontró ningún examen con estudiantes asignados.';
        RETURN;
    END IF;

    -- 2. Asegurar que la fecha sea en el pasado para que figure como FINALIZADO
    UPDATE examen SET fecha = v_date, hora_inicio = '08:00', hora_fin = '10:00', activo = true WHERE id = v_exam_id;

    -- 3. Obtener el operador (docente Juan Carlos o el primer usuario)
    SELECT id INTO v_operator_id FROM usuario WHERE email = 'juan.perez@umss.edu.bo' LIMIT 1;
    IF v_operator_id IS NULL THEN
        SELECT id INTO v_operator_id FROM usuario LIMIT 1;
    END IF;

    -- 4. Obtener un aula
    SELECT aula_id INTO v_aula_id FROM examen_aula WHERE examen_id = v_exam_id LIMIT 1;
    IF v_aula_id IS NULL THEN
        SELECT id INTO v_aula_id FROM aula LIMIT 1;
    END IF;

    -- 5. Obtener los IDs de estados
    SELECT id INTO v_status_presente FROM estado_examen_estudiante WHERE UPPER(nombre) LIKE '%PRESENTE%' LIMIT 1;
    SELECT id INTO v_status_expulsado FROM estado_examen_estudiante WHERE UPPER(nombre) LIKE '%EXPULS%' LIMIT 1;

    -- 6. Limpiar registros previos de prueba
    DELETE FROM registro_acceso_examen WHERE exam_id = v_exam_id;
    DELETE FROM registro_auditoria WHERE entidad_tipo = 'examen' AND entidad_id = v_exam_id 
        AND accion IN ('GENERAR_REPORTE_EXAMEN', 'REGISTRAR_INFORMACION_RELATIVA');

    -- 7. Recorrer los estudiantes del examen
    FOR v_student_rec IN 
        SELECT ee.id AS ee_id, ee.usuario_id, u.nombre AS student_name, COALESCE(e.codigo_sis, '202600001') AS sis
        FROM examen_estudiante ee
        JOIN usuario u ON u.id = ee.usuario_id
        LEFT JOIN estudiante e ON e.usuario_id = ee.usuario_id
        WHERE ee.examen_id = v_exam_id
        ORDER BY u.nombre ASC
    LOOP
        v_counter := v_counter + 1;

        -- Primeros 20 alumnos: Ingreso Normal (PERMITIDO)
        IF v_counter <= 20 THEN
            v_time := ('08:10:00'::TIME + (v_counter * INTERVAL '1 minute'))::TIME;
            v_timestamp := (v_date || ' ' || v_time)::TIMESTAMP;

            UPDATE examen_estudiante 
            SET hora_ingreso = v_timestamp,
                estado_id = COALESCE(v_status_presente, estado_id),
                observaciones = NULL,
                motivo_expulsion = NULL
            WHERE examen_id = v_exam_id AND usuario_id = v_student_rec.usuario_id;

            INSERT INTO registro_acceso_examen (exam_id, user_id_estudiante, user_id_operador, aula_id, resultado, observacion, fecha, hora, created_at, updated_at)
            VALUES (v_exam_id, v_student_rec.usuario_id, v_operator_id, v_aula_id, 'PERMITIDO', NULL, v_date, v_time, NOW(), NOW());

        -- Siguientes 3 alumnos: Observaciones / Autorización Excepcional
        ELSIF v_counter = 21 THEN
            v_time := '08:32:00';
            v_timestamp := (v_date || ' ' || v_time)::TIMESTAMP;

            UPDATE examen_estudiante 
            SET hora_ingreso = v_timestamp,
                estado_id = COALESCE(v_status_presente, estado_id),
                observaciones = 'Estudiante ingresa con credencial digital en dispositivo móvil'
            WHERE examen_id = v_exam_id AND usuario_id = v_student_rec.usuario_id;

            INSERT INTO registro_acceso_examen (exam_id, user_id_estudiante, user_id_operador, aula_id, resultado, observacion, fecha, hora, created_at, updated_at)
            VALUES (v_exam_id, v_student_rec.usuario_id, v_operator_id, v_aula_id, 'EXCEPCION', 'Estudiante ingresa con credencial digital en dispositivo móvil', v_date, v_time, NOW(), NOW());

            INSERT INTO registro_auditoria (usuario_id, accion, entidad_tipo, entidad_id, detalles, fecha, created_at, updated_at)
            VALUES (v_operator_id, 'REGISTRAR_INFORMACION_RELATIVA', 'examen', v_exam_id, 
                json_build_object(
                    'examen_id', v_exam_id,
                    'estudiante_id', v_student_rec.usuario_id,
                    'nombre_estudiante', v_student_rec.student_name,
                    'codigo_sis', v_student_rec.sis,
                    'aula', 'Aula 691A',
                    'fecha_hora', v_date || ' ' || v_time,
                    'descripcion', 'Estudiante ingresa con credencial digital en dispositivo móvil',
                    'responsable', 'Juan Carlos Perez Gomez'
                )::text,
                NOW(), NOW(), NOW());

        ELSIF v_counter = 22 THEN
            v_time := '08:35:00';
            v_timestamp := (v_date || ' ' || v_time)::TIMESTAMP;

            UPDATE examen_estudiante 
            SET hora_ingreso = v_timestamp,
                estado_id = COALESCE(v_status_presente, estado_id),
                observaciones = 'Estudiante inhabilitado administrativamente ingresa bajo autorización escrita del docente'
            WHERE examen_id = v_exam_id AND usuario_id = v_student_rec.usuario_id;

            INSERT INTO registro_acceso_examen (exam_id, user_id_estudiante, user_id_operador, aula_id, resultado, observacion, fecha, hora, created_at, updated_at)
            VALUES (v_exam_id, v_student_rec.usuario_id, v_operator_id, v_aula_id, 'EXCEPCION', 'Ingreso autorizado por el docente responsable', v_date, v_time, NOW(), NOW());

            INSERT INTO registro_auditoria (usuario_id, accion, entidad_tipo, entidad_id, detalles, fecha, created_at, updated_at)
            VALUES (v_operator_id, 'REGISTRAR_INFORMACION_RELATIVA', 'examen', v_exam_id, 
                json_build_object(
                    'examen_id', v_exam_id,
                    'estudiante_id', v_student_rec.usuario_id,
                    'nombre_estudiante', v_student_rec.student_name,
                    'codigo_sis', v_student_rec.sis,
                    'aula', 'Aula 691A',
                    'fecha_hora', v_date || ' ' || v_time,
                    'descripcion', 'Ingreso autorizado por el docente responsable',
                    'responsable', 'Juan Carlos Perez Gomez'
                )::text,
                NOW(), NOW(), NOW());

        ELSIF v_counter = 23 THEN
            v_time := '08:40:00';
            v_timestamp := (v_date || ' ' || v_time)::TIMESTAMP;

            UPDATE examen_estudiante 
            SET hora_ingreso = v_timestamp,
                estado_id = COALESCE(v_status_presente, estado_id),
                observaciones = 'Estudiante ingresa 15 minutos tarde con permiso especial de jefatura'
            WHERE examen_id = v_exam_id AND usuario_id = v_student_rec.usuario_id;

            INSERT INTO registro_acceso_examen (exam_id, user_id_estudiante, user_id_operador, aula_id, resultado, observacion, fecha, hora, created_at, updated_at)
            VALUES (v_exam_id, v_student_rec.usuario_id, v_operator_id, v_aula_id, 'EXCEPCION', 'Ingreso tardío autorizado con permiso', v_date, v_time, NOW(), NOW());

        -- Siguientes 2 alumnos: Expulsiones (EXPULSION)
        ELSIF v_counter = 24 THEN
            v_time := '08:50:00';
            v_timestamp := (v_date || ' ' || v_time)::TIMESTAMP;

            UPDATE examen_estudiante 
            SET hora_ingreso = v_timestamp,
                estado_id = COALESCE(v_status_expulsado, estado_id),
                motivo_expulsion = 'Intento de suplantación de identidad detectado al momento del control'
            WHERE examen_id = v_exam_id AND usuario_id = v_student_rec.usuario_id;

            INSERT INTO registro_acceso_examen (exam_id, user_id_estudiante, user_id_operador, aula_id, resultado, observacion, fecha, hora, created_at, updated_at)
            VALUES (v_exam_id, v_student_rec.usuario_id, v_operator_id, v_aula_id, 'EXPULSION', 'Intento de suplantación de identidad detectado al momento del control', v_date, v_time, NOW(), NOW());

        ELSIF v_counter = 25 THEN
            v_time := '08:55:00';
            v_timestamp := (v_date || ' ' || v_time)::TIMESTAMP;

            UPDATE examen_estudiante 
            SET hora_ingreso = v_timestamp,
                estado_id = COALESCE(v_status_expulsado, estado_id),
                motivo_expulsion = 'Uso no autorizado de material de apoyo y celular durante la evaluación'
            WHERE examen_id = v_exam_id AND usuario_id = v_student_rec.usuario_id;

            INSERT INTO registro_acceso_examen (exam_id, user_id_estudiante, user_id_operador, aula_id, resultado, observacion, fecha, hora, created_at, updated_at)
            VALUES (v_exam_id, v_student_rec.usuario_id, v_operator_id, v_aula_id, 'EXPULSION', 'Uso no autorizado de material de apoyo y celular durante la evaluación', v_date, v_time, NOW(), NOW());

        -- Los restantes quedan como ausentes (sin hora_ingreso)
        END IF;
    END LOOP;

    -- 8. Registrar 1 Reporte de Incidente General del examen
    INSERT INTO registro_auditoria (usuario_id, accion, entidad_tipo, entidad_id, detalles, fecha, created_at, updated_at)
    VALUES (v_operator_id, 'GENERAR_REPORTE_EXAMEN', 'examen', v_exam_id,
        json_build_object(
            'examen_id', v_exam_id,
            'descripcion', 'A las 09:15 se registró un corte transitorio de energía eléctrica en el pabellón de aulas por 10 minutos. Se mantuvo el orden y se extendió el horario de finalización.',
            'fecha_hora', v_date || ' 09:20:00',
            'responsable', 'Juan Carlos Perez Gomez'
        )::text,
        NOW(), NOW(), NOW());

    RAISE NOTICE 'Datos de ejemplo cargados exitosamente para el examen ID %: 20 Ingresos, 3 Observaciones, 2 Expulsiones y 1 Incidente.', v_exam_id;
END $$;
