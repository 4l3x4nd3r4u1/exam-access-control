import { useEffect, useMemo, useState } from 'react';

import { BottomDrawer } from './BottomDrawer';
import { courseService } from '../services/courseService';
import { examInvitationService } from '../services/examInvitationService';
import { examService } from '../services/examService';
import { staffService } from '../services/staffService';
import type { UserSession } from '../types/auth';
import type { CourseGroup } from '../types/course';
import type { InvitationExamOption } from '../types/examInvitation';
import type { AcademicStaffMember } from '../types/staff';
import { abbreviateExamType, formatExamType } from '../utils/examFormat';
import { getExamStatus } from '../utils/examStatus';
import { normalizeText } from '../utils/searchHelper';

type InviteStep = 'EXAM' | 'TEACHER' | 'MESSAGE' | 'RESULT';

interface InviteTeacherDrawerProps {
  isOpen: boolean;
  onClose: () => void;
  session: UserSession;
}

function InviteTeacherContent({
  onClose,
  session,
}: Omit<InviteTeacherDrawerProps, 'isOpen'>) {
  const [step, setStep] = useState<InviteStep>('EXAM');
  const [examOptions, setExamOptions] = useState<InvitationExamOption[]>([]);
  const [teachers, setTeachers] = useState<AcademicStaffMember[]>([]);
  const [allCourseGroups, setAllCourseGroups] = useState<CourseGroup[]>([]);
  const [selectedExam, setSelectedExam] = useState<InvitationExamOption | null>(null);
  const [selectedTeacher, setSelectedTeacher] = useState<AcademicStaffMember | null>(null);
  const [examSearch, setExamSearch] = useState('');
  const [examTypeFilter, setExamTypeFilter] = useState('');
  const [teacherSearch, setTeacherSearch] = useState('');
  const [message, setMessage] = useState('');
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<{ message: string; mailSent: boolean } | null>(null);

  useEffect(() => {
    let active = true;

    const loadData = async () => {
      try {
        // 1. Cargar todos los grupos de la institución para identificar docentes de cada materia
        const allGroups = await courseService.getCourseGroups().catch(() => []);
        if (active) {
          setAllCourseGroups(allGroups);
        }

        // Cargar únicamente los grupos propios del docente autenticado (o todos si es ADMIN)
        let myCourses: CourseGroup[] = [];
        try {
          if (session.roles.includes('ADMIN')) {
            myCourses = allGroups.length > 0 ? allGroups : await courseService.getCourseGroups();
          } else {
            const rawTeacherCourses = await courseService.getTeacherCourses(session.user_id);
            // Filtrar estrictamente los grupos donde este usuario es el docente titular responsable
            myCourses = rawTeacherCourses.filter(
              (c) => Number(c.teacher_id) === Number(session.user_id),
            );
          }
        } catch {
          myCourses = [];
        }

        const staff = await staffService.getAcademicStaff(true).catch(() => []);

        // 2. Obtener los exámenes programados exclusivamente para los grupos propios del docente
        let options: InvitationExamOption[] = [];
        if (myCourses.length > 0) {
          const examsByCourse = await Promise.all(
            myCourses.map(async (course: CourseGroup) => {
              try {
                const exams = await examService.getScheduledExams(course.course_group_id);
                return (exams || [])
                  .filter((exam) => getExamStatus(exam) !== 'FINALIZADO')
                  .map((exam) => ({ exam, course }));
              } catch {
                return [];
              }
            }),
          );
          options = examsByCourse.flat();
        }

        if (!active) return;

        setExamOptions(options);
        setTeachers(
          staff.filter(
            (member) =>
              Number(member.user_id) !== Number(session.user_id) &&
              member.roles.includes('DOCENTE') &&
              member.is_active,
          ),
        );
      } catch (requestError: unknown) {
        if (!active) return;
        setError(
          requestError instanceof Error
            ? requestError.message
            : 'No se pudieron cargar los datos para la invitación.',
        );
      } finally {
        if (active) setLoading(false);
      }
    };

    loadData();

    return () => {
      active = false;
    };
  }, [session.roles, session.user_id]);

  const visibleExams = useMemo(() => {
    const query = normalizeText(examSearch);

    return examOptions.filter(({ exam, course }) => {
      if (examTypeFilter && exam.exam_type !== examTypeFilter) return false;
      if (!query) return true;

      return normalizeText(
        `${course.subject_name} ${course.subject_code} ${course.group_code} ${exam.exam_type}`,
      ).includes(query);
    });
  }, [examOptions, examSearch, examTypeFilter]);

  const examTypes = useMemo(
    () => [...new Set(examOptions.map(({ exam }) => exam.exam_type))].sort(),
    [examOptions],
  );

  const subjectTeachersInfo = useMemo(() => {
    if (!selectedExam) {
      return {
        eligibleTeachers: teachers,
        teacherGroupsMap: new Map<number, string[]>(),
      };
    }

    const targetCode = String(selectedExam.course.subject_code || '').trim().toUpperCase();
    const targetName = String(selectedExam.course.subject_name || '').trim().toUpperCase();
    const targetTerm = String(selectedExam.course.academic_term || '').trim();
    const hostTeacherId = Number(selectedExam.course.teacher_id || 0);

    const collectMatchingTeachers = (requireSameTerm: boolean) => {
      const groupsMap = new Map<number, string[]>();
      for (const cg of allCourseGroups) {
        const tId = Number(cg.teacher_id || 0);
        if (!tId || tId === Number(session.user_id) || tId === hostTeacherId) {
          continue;
        }

        const code = String(cg.subject_code || '').trim().toUpperCase();
        const name = String(cg.subject_name || '').trim().toUpperCase();
        const matchSubject =
          (targetCode && code && targetCode === code) ||
          (targetName && name && targetName === name);

        if (!matchSubject) continue;

        if (requireSameTerm) {
          const term = String(cg.academic_term || '').trim();
          if (targetTerm && term && term !== targetTerm) continue;
        }

        const existing = groupsMap.get(tId) || [];
        if (cg.group_code && !existing.includes(cg.group_code)) {
          existing.push(cg.group_code);
        }
        groupsMap.set(tId, existing);
      }
      return groupsMap;
    };

    let teacherGroupsMap = collectMatchingTeachers(true);
    if (teacherGroupsMap.size === 0) {
      teacherGroupsMap = collectMatchingTeachers(false);
    }

    const eligible = teachers.filter((teacher) =>
      teacherGroupsMap.has(Number(teacher.user_id)),
    );

    return {
      eligibleTeachers: eligible,
      teacherGroupsMap,
    };
  }, [selectedExam, allCourseGroups, teachers, session.user_id]);

  const visibleTeachers = useMemo(() => {
    const query = normalizeText(teacherSearch);
    const list = subjectTeachersInfo.eligibleTeachers;
    if (!query) return list;

    return list.filter((teacher) =>
      normalizeText(`${teacher.full_name} ${teacher.email}`).includes(query),
    );
  }, [teacherSearch, subjectTeachersInfo.eligibleTeachers]);

  const selectExam = (option: InvitationExamOption) => {
    setSelectedExam(option);
    setError(null);
    setStep('TEACHER');
  };

  const selectTeacher = (teacher: AcademicStaffMember) => {
    setSelectedTeacher(teacher);
    setMessage(`Te invito a colaborar en el examen de ${selectedExam?.course.subject_name ?? 'la materia'}.`);
    setError(null);
    setStep('MESSAGE');
  };

  const submitInvitation = async () => {
    if (!selectedExam || !selectedTeacher || !message.trim()) return;

    setSubmitting(true);
    setError(null);

    try {
      const response = await examInvitationService.inviteTeacher(
        selectedExam.exam.exam_id,
        selectedTeacher.user_id,
        message.trim(),
      );

      setResult({
        message: response.message,
        mailSent: response.data.mail_sent,
      });
      setStep('RESULT');
    } catch (requestError) {
      setError(
        requestError instanceof Error
          ? requestError.message
          : 'No se pudo enviar la invitación.',
      );
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="invite-teacher-flow">
      {step === 'RESULT' && (
        <header className="invite-teacher-header invite-teacher-result-header">
          <span />
          <p>Paso 3 de 3</p>
        </header>
      )}

      {step === 'EXAM' && (
        <section className="invite-teacher-step invite-teacher-list-step" aria-label="Seleccionar examen">
          <label className="invite-teacher-search invite-teacher-mock-search">
            <span className="cg-visually-hidden">Buscar examen</span>
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="11" cy="11" r="7" />
              <path d="m16 16 5 5" />
            </svg>
            <input
              type="search"
              value={examSearch}
              onChange={(event) => setExamSearch(event.target.value)}
              placeholder="Buscar Materia"
              autoComplete="off"
            />
            {examSearch && (
              <button type="button" onClick={() => setExamSearch('')}>limpiar</button>
            )}
          </label>

          <div className="invite-teacher-filter-row">
            <label>
              <span className="cg-visually-hidden">Tipo de examen</span>
              <select
                value={examTypeFilter}
                onChange={(event) => setExamTypeFilter(event.target.value)}
              >
                <option value="">Tipo</option>
                {examTypes.map((type) => (
                  <option value={type} key={type}>{formatExamType(type)}</option>
                ))}
              </select>
            </label>
          </div>

          <div className="invite-teacher-count">
            <span>Materias</span>
            <strong>{visibleExams.length}</strong>
          </div>

          <div className="invite-teacher-list" role="list" aria-label="Exámenes disponibles">
            {loading && <p className="invite-teacher-feedback">Cargando exámenes...</p>}
            {!loading && !error && visibleExams.length === 0 && (
              <p className="invite-teacher-feedback">No hay exámenes disponibles para invitar docentes.</p>
            )}
            {!loading && visibleExams.map((option) => (
              <button
                type="button"
                role="listitem"
                className="invite-teacher-row invite-teacher-exam-row"
                key={option.exam.exam_id}
                onClick={() => selectExam(option)}
              >
                <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'flex-start', flex: 1, minWidth: 0, paddingRight: '8px' }}>
                  <strong className="invite-teacher-row-title" style={{ textAlign: 'left', wordBreak: 'break-word' }}>
                    {option.course.subject_name}
                  </strong>
                  {(option.exam.date || option.exam.start_time) && (
                    <small style={{ color: '#6b7280', fontSize: '0.75rem', marginTop: '2px', textAlign: 'left' }}>
                      {option.exam.date} {option.exam.start_time ? `• ${option.exam.start_time}` : ''}
                    </small>
                  )}
                </div>
                <span className="invite-teacher-chip">G:{option.course.group_code}</span>
                <span className="invite-teacher-chip">{abbreviateExamType(option.exam.exam_type)}</span>
                <span className="invite-teacher-row-action" aria-hidden="true">›</span>
              </button>
            ))}
          </div>
        </section>
      )}

      {step === 'TEACHER' && selectedExam && (
        <section className="invite-teacher-step invite-teacher-list-step" aria-label="Seleccionar docente">
          <label className="invite-teacher-search invite-teacher-mock-search">
            <span className="cg-visually-hidden">Buscar docente</span>
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="11" cy="11" r="7" />
              <path d="m16 16 5 5" />
            </svg>
            <input
              type="search"
              value={teacherSearch}
              onChange={(event) => setTeacherSearch(event.target.value)}
              placeholder="Buscar docente"
              autoComplete="off"
            />
            {teacherSearch && (
              <button type="button" onClick={() => setTeacherSearch('')}>limpiar</button>
            )}
          </label>
          <div className="invite-teacher-count">
            <span>Personas</span>
            <strong>{visibleTeachers.length}</strong>
          </div>
          <div className="invite-teacher-list" role="list" aria-label="Docentes">
            {visibleTeachers.map((teacher) => (
              <button
                type="button"
                role="listitem"
                className="invite-teacher-row invite-teacher-person-row"
                key={teacher.user_id}
                onClick={() => selectTeacher(teacher)}
              >
                <span className="invite-teacher-role-group">
                  {teacher.roles.map((role) => (
                    <span className="invite-teacher-role" key={role}>{role}</span>
                  ))}
                  {subjectTeachersInfo.teacherGroupsMap.get(Number(teacher.user_id))?.map((g) => (
                    <span
                      key={g}
                      className="invite-teacher-role"
                      style={{
                        background: '#eff6ff',
                        color: '#1d4ed8',
                        borderColor: '#bfdbfe',
                        fontWeight: 600,
                      }}
                    >
                      G: {g}
                    </span>
                  ))}
                </span>
                <strong className="invite-teacher-person-name">{teacher.full_name}</strong>
              </button>
            ))}
            {visibleTeachers.length === 0 && (
              <p className="invite-teacher-feedback">
                {`No se encontraron otros docentes con grupos asignados de "${selectedExam.course.subject_name}".`}
              </p>
            )}
          </div>
        </section>
      )}

      {step === 'MESSAGE' && selectedExam && selectedTeacher && (
        <section className="invite-teacher-step invite-teacher-message-step" aria-labelledby="invite-message-title">
          <h2 id="invite-message-title">Invitar docente</h2>
          <dl className="invite-teacher-summary">
            <div><dt>Docente</dt><dd>{selectedTeacher.full_name}</dd></div>
            <div><dt>Materia</dt><dd>{selectedExam.course.subject_name}</dd></div>
            <div><dt>Examen</dt><dd>{formatExamType(selectedExam.exam.exam_type)}</dd></div>
          </dl>
          <label className="invite-teacher-message">
            <span>Mensaje</span>
            <textarea
              value={message}
              onChange={(event) => setMessage(event.target.value)}
              maxLength={1000}
              rows={5}
              placeholder="Escribe el mensaje que recibirá el docente"
            />
            <small>{message.length}/1000</small>
          </label>
          <div className="invite-teacher-message-actions">
            <button type="button" className="invite-teacher-cancel" onClick={onClose}>
              Cancelar
            </button>
            <button
              type="button"
              className="invite-teacher-primary"
              onClick={submitInvitation}
              disabled={submitting || !message.trim()}
            >
              {submitting ? 'Enviando...' : 'Mandar invitación'}
            </button>
          </div>
        </section>
      )}

      {step === 'RESULT' && result && (
        <section className="invite-teacher-result" aria-live="polite">
          <div className={result.mailSent ? 'is-success' : 'is-warning'} aria-hidden="true">
            {result.mailSent ? '✓' : '!'}
          </div>
          <h2>{result.mailSent ? 'Invitación enviada' : 'Invitación registrada'}</h2>
          <p>{result.message}</p>
          <button type="button" className="invite-teacher-primary" onClick={onClose}>
            Finalizar
          </button>
        </section>
      )}

      {error && <p className="invite-teacher-error" role="alert">{error}</p>}

      {(step === 'EXAM' || step === 'TEACHER') && (
        <button type="button" className="invite-teacher-cancel" onClick={onClose}>
          Cancelar
        </button>
      )}
    </div>
  );
}

export function InviteTeacherDrawer({
  isOpen,
  onClose,
  session,
}: InviteTeacherDrawerProps) {
  return (
    <BottomDrawer
      isOpen={isOpen}
      onClose={onClose}
      ariaLabel="Invitar docente a examen"
      className="invite-teacher-drawer"
    >
      <InviteTeacherContent onClose={onClose} session={session} />
    </BottomDrawer>
  );
}
