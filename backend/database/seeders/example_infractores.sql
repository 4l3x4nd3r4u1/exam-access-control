-- ====================================================================
-- Script SQL para insertar datos de prueba para HU 30 (Registro de Infractores)
-- Compatible con PostgreSQL (exam_access_control)
-- ====================================================================

-- 1. Asegurar Dominio de Correo y Docente
DO $$
DECLARE
    v_email_domain_id BIGINT;
    v_teacher_id BIGINT;
    v_auxiliar_id BIGINT;
    v_materia1_id BIGINT;
    v_materia2_id BIGINT;
    v_grupo1_id BIGINT;
    v_grupo2_id BIGINT;
    v_aula1_id BIGINT;
    v_aula2_id BIGINT;
    v_tipo_examen_id BIGINT;
    v_examen1_id BIGINT;
    v_examen2_id BIGINT;
    v_user_wendy_id BIGINT;
    v_user_valeria_id BIGINT;
    v_user_javier_id BIGINT;
    v_estado_expulsado_id BIGINT;
    v_estado_inhab_id BIGINT;
BEGIN
    -- Dominio
    SELECT id INTO v_email_domain_id FROM email WHERE dominio = '@est.umss.edu' LIMIT 1;
    IF v_email_domain_id IS NULL THEN
        SELECT id INTO v_email_domain_id FROM email LIMIT 1;
    END IF;

    -- Docente Ana Morales o primer usuario
    SELECT id INTO v_teacher_id FROM usuario WHERE email = 'ana.morales@umss.edu.bo' LIMIT 1;
    IF v_teacher_id IS NULL THEN
        SELECT id INTO v_teacher_id FROM usuario LIMIT 1;
    END IF;

    -- Auxiliar Carlos Mendoza o docente
    SELECT id INTO v_auxiliar_id FROM usuario WHERE email = 'carlos.mendoza@umss.edu.bo' LIMIT 1;
    IF v_auxiliar_id IS NULL THEN
        v_auxiliar_id := v_teacher_id;
    END IF;

    -- Materias
    INSERT INTO materia (sigla, nombre, activo, created_at, updated_at)
    VALUES ('INF110', 'Introduccion a la Programacion', true, NOW(), NOW())
    ON CONFLICT (sigla) DO UPDATE SET activo = true
    RETURNING id INTO v_materia1_id;

    INSERT INTO materia (sigla, nombre, activo, created_at, updated_at)
    VALUES ('INF210', 'Estructura de Datos', true, NOW(), NOW())
    ON CONFLICT (sigla) DO UPDATE SET activo = true
    RETURNING id INTO v_materia2_id;

    -- Grupos
    INSERT INTO materia_grupo (materia_id, grupo, gestion, docente_id, activo, created_at, updated_at)
    VALUES (v_materia1_id, 'G:1', '2/2026', v_teacher_id, true, NOW(), NOW())
    ON CONFLICT DO NOTHING;
    SELECT id INTO v_grupo1_id FROM materia_grupo WHERE materia_id = v_materia1_id AND grupo = 'G:1' AND gestion = '2/2026' LIMIT 1;

    INSERT INTO materia_grupo (materia_id, grupo, gestion, docente_id, activo, created_at, updated_at)
    VALUES (v_materia2_id, 'G:1', '2/2026', v_teacher_id, true, NOW(), NOW())
    ON CONFLICT DO NOTHING;
    SELECT id INTO v_grupo2_id FROM materia_grupo WHERE materia_id = v_materia2_id AND grupo = 'G:1' AND gestion = '2/2026' LIMIT 1;

    -- Aulas
    INSERT INTO aula (nombre, capacidad, activo, created_at, updated_at)
    VALUES ('Aula 691-A', 60, true, NOW(), NOW())
    ON CONFLICT (nombre) DO UPDATE SET activo = true
    RETURNING id INTO v_aula1_id;

    INSERT INTO aula (nombre, capacidad, activo, created_at, updated_at)
    VALUES ('Aula 691-B', 50, true, NOW(), NOW())
    ON CONFLICT (nombre) DO UPDATE SET activo = true
    RETURNING id INTO v_aula2_id;

    -- Tipo Examen
    SELECT id INTO v_tipo_examen_id FROM tipo_examen WHERE nombre = 'PRIMER_PARCIAL' LIMIT 1;
    IF v_tipo_examen_id IS NULL THEN
        SELECT id INTO v_tipo_examen_id FROM tipo_examen LIMIT 1;
    END IF;

    -- Exámenes
    INSERT INTO examen (materia_grupo_id, tipo_examen_id, fecha, hora_inicio, hora_fin, activo, created_at, updated_at)
    VALUES (v_grupo1_id, v_tipo_examen_id, '2026-11-15', '08:00:00', '10:00:00', true, NOW(), NOW())
    ON CONFLICT DO NOTHING;
    SELECT id INTO v_examen1_id FROM examen WHERE materia_grupo_id = v_grupo1_id AND fecha = '2026-11-15' LIMIT 1;

    INSERT INTO examen (materia_grupo_id, tipo_examen_id, fecha, hora_inicio, hora_fin, activo, created_at, updated_at)
    VALUES (v_grupo2_id, v_tipo_examen_id, '2026-11-20', '14:00:00', '16:00:00', true, NOW(), NOW())
    ON CONFLICT DO NOTHING;
    SELECT id INTO v_examen2_id FROM examen WHERE materia_grupo_id = v_grupo2_id AND fecha = '2026-11-20' LIMIT 1;

    -- Estados
    SELECT id INTO v_estado_expulsado_id FROM estado_examen_estudiante WHERE nombre = 'EXPULSADO' LIMIT 1;
    SELECT id INTO v_estado_inhab_id FROM estado_inscripcion WHERE nombre = 'INHABILITADO' LIMIT 1;

    -- 2. Estudiante 1: Wendy Alvarez (4 antecedentes: 2 expulsiones + 2 inhabilitaciones)
    INSERT INTO usuario (email, nombre, ci, contrasena, activo, email_id, created_at, updated_at)
    VALUES ('wendy.alvarez@est.umss.edu', 'ALVAREZ CESPEDES WENDY', '7800127', '$2y$12$f0/xOQJqjZ8VqN4Z1d2OSeZ8F9hA4/3o2B3c1D2E3F4G5H6I7J8K9', true, v_email_domain_id, NOW(), NOW())
    ON CONFLICT (ci) DO UPDATE SET nombre = 'ALVAREZ CESPEDES WENDY'
    RETURNING id INTO v_user_wendy_id;

    INSERT INTO estudiante (codigo_sis, usuario_id, created_at, updated_at)
    VALUES (202600127, v_user_wendy_id, NOW(), NOW())
    ON CONFLICT (usuario_id) DO UPDATE SET codigo_sis = 202600127;

    -- 3. Estudiante 2: Valeria Camacho (2 antecedentes: 1 expulsión + 1 inhabilitación)
    INSERT INTO usuario (email, nombre, ci, contrasena, activo, email_id, created_at, updated_at)
    VALUES ('valeria.camacho@est.umss.edu', 'CAMACHO QUISPE VALERIA', '8530003', '$2y$12$f0/xOQJqjZ8VqN4Z1d2OSeZ8F9hA4/3o2B3c1D2E3F4G5H6I7J8K9', true, v_email_domain_id, NOW(), NOW())
    ON CONFLICT (ci) DO UPDATE SET nombre = 'CAMACHO QUISPE VALERIA'
    RETURNING id INTO v_user_valeria_id;

    INSERT INTO estudiante (codigo_sis, usuario_id, created_at, updated_at)
    VALUES (202093003, v_user_valeria_id, NOW(), NOW())
    ON CONFLICT (usuario_id) DO UPDATE SET codigo_sis = 202093003;

    -- 4. Estudiante 3: Javier Mendoza (1 expulsión)
    INSERT INTO usuario (email, nombre, ci, contrasena, activo, email_id, created_at, updated_at)
    VALUES ('javier.mendoza@est.umss.edu', 'MENDOZA TORREZ JAVIER', '6458921', '$2y$12$f0/xOQJqjZ8VqN4Z1d2OSeZ8F9hA4/3o2B3c1D2E3F4G5H6I7J8K9', true, v_email_domain_id, NOW(), NOW())
    ON CONFLICT (ci) DO UPDATE SET nombre = 'MENDOZA TORREZ JAVIER'
    RETURNING id INTO v_user_javier_id;

    INSERT INTO estudiante (codigo_sis, usuario_id, created_at, updated_at)
    VALUES (202601844, v_user_javier_id, NOW(), NOW())
    ON CONFLICT (usuario_id) DO UPDATE SET codigo_sis = 202601844;

    -- 5. Insertar registros de expulsión en registro_acceso_examen
    INSERT INTO registro_acceso_examen (exam_id, aula_id, user_id_estudiante, user_id_operador, fecha, hora, resultado, observacion, created_at, updated_at)
    VALUES 
    (v_examen1_id, v_aula1_id, v_user_wendy_id, v_auxiliar_id, '2026-11-15', '08:45:00', 'EXPULSION', 'Uso de teléfono móvil con apuntes durante la prueba', '2026-11-15 08:45:00', '2026-11-15 08:45:00'),
    (v_examen2_id, v_aula2_id, v_user_wendy_id, v_teacher_id, '2026-11-20', '14:30:00', 'EXPULSION', 'Intento de suplantación y posesión de material no autorizado', '2026-11-20 14:30:00', '2026-11-20 14:30:00'),
    (v_examen2_id, v_aula2_id, v_user_valeria_id, v_auxiliar_id, '2026-11-20', '15:10:00', 'EXPULSION', 'Comunicación no autorizada entre estudiantes durante el examen', '2026-11-20 15:10:00', '2026-11-20 15:10:00'),
    (v_examen1_id, v_aula1_id, v_user_javier_id, v_auxiliar_id, '2026-11-15', '09:15:00', 'EXPULSION', 'Apuntes y fórmulas ocultas en el reverso de la calculadora', '2026-11-15 09:15:00', '2026-11-15 09:15:00');

    -- 6. Insertar registros de inhabilitación en registro_auditoria
    INSERT INTO registro_auditoria (usuario_id, accion, entidad_tipo, entidad_id, detalles, fecha, created_at)
    VALUES
    (v_teacher_id, 'CAMBIAR_ESTADO_HABILITACION', 'inscripcion', NULL, 
     json_build_object('estudiante_id', v_user_wendy_id, 'course_group_id', v_grupo1_id, 'estado_anterior', 1, 'estado_nuevo', v_estado_inhab_id, 'estado_nuevo_nombre', 'INHABILITADO', 'motivo', 'Infracción reiterada de normas académicas en laboratorios')::text,
     '2026-11-10 10:00:00', '2026-11-10 10:00:00'),
    (v_teacher_id, 'CAMBIAR_ESTADO_HABILITACION', 'inscripcion', NULL, 
     json_build_object('estudiante_id', v_user_wendy_id, 'course_group_id', v_grupo2_id, 'estado_anterior', 1, 'estado_nuevo', v_estado_inhab_id, 'estado_nuevo_nombre', 'INHABILITADO', 'motivo', 'Entrega de proyecto final plagiado')::text,
     '2026-11-12 11:30:00', '2026-11-12 11:30:00'),
    (v_teacher_id, 'CAMBIAR_ESTADO_HABILITACION', 'inscripcion', NULL, 
     json_build_object('estudiante_id', v_user_valeria_id, 'course_group_id', v_grupo2_id, 'estado_anterior', 1, 'estado_nuevo', v_estado_inhab_id, 'estado_nuevo_nombre', 'INHABILITADO', 'motivo', 'Incumplimiento del reglamento de evaluación continua')::text,
     '2026-11-11 18:30:00', '2026-11-11 18:30:00');

END $$;
