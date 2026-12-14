// ── Puntos de control (GET /exams) ──────────────────────────────────────
export interface ControlExamRoom {
  room_id: string;
  room_name: string;
  assistant_id: number | null;
  /** El usuario autenticado puede usar esta aula como punto de control. */
  can_interact: boolean;
  occupied?: boolean;
  occupied_by?: {
    user_id: number;
    full_name: string | null;
    since: string | null;
  } | null;
  occupied_operators?: {
    user_id: number;
    full_name: string | null;
    since: string | null;
  }[];
  occupied_by_me?: boolean;
}

export interface ControlExam {
  exam_id: string;
  course_group_id: string;
  subject_name: string;
  group: string;
  exam_type: string;
  date: string;
  start_time: string;
  end_time: string;
  starts_at?: string | null;
  ends_at?: string | null;
  student_group_ids?: number[];
  general_rules: string[];
  rooms: ControlExamRoom[];
  /** The authenticated user can operate any control point in this exam. */
  can_interact?: boolean;
}

export interface ControlExamsResponse {
  success: boolean;
  data: ControlExam[];
  server_now: string;
  message: string;
}

export interface ControlPointSessionResponse {
  success: boolean;
  data: {
    session: {
      id: number;
      exam_id: number;
      room_id: number;
      room_name: string | null;
      operator_id: number;
      operator_name: string | null;
      started_at: string;
      ended_at: string | null;
      last_activity_at: string;
      active: boolean;
    } | null;
  };
  message: string;
}

export interface ExamTimerData {
  exam_id: number;
  student_group_ids: number[];
  server_now: string;
  end_at: string;
  seconds_remaining: number;
  warning_threshold_seconds: number;
  extension_used: boolean;
  can_extend: boolean;
  extension: {
    id: number;
    minutes: number;
    end_at: string;
  } | null;
}

export interface ExamTimerResponse {
  success: boolean;
  data: ExamTimerData;
  message: string;
}

export interface ExamExtensionResponse {
  success: boolean;
  data: {
    exam_id: number;
    minutes: number;
    end_at: string;
    extension_id: number;
  };
  message: string;
}

export type ControlExamStatus = 'EN_CURSO' | 'PROXIMAMENTE' | 'FINALIZADO';

// ── Control de acceso ───────────────────────────────────────────────────
export interface AccessStudent {
  user_id: number;
  codigo_sis: string;
  ci: string;
  full_name: string;
}

export interface ExpulsionHistoryItem {
  exam_id: string;
  subject_name: string;
  group: string;
  academic_term: string;
  exam_type: string;
  date: string | null;
  room_name: string | null;
  reason: string | null;
}

export type EntryResult =
  | 'HABILITADO'
  | 'YA REGISTRÓ INGRESO'
  | 'INHABILITADO'
  | 'AULA INCORRECTA'
  | 'NO FIGURA EN EL EXAMEN'
  | 'ESTUDIANTE NO ENCONTRADO';

export interface EntryAccess {
  result: EntryResult;
  ineligibility_reason?: string | null;
  assigned_room_id: number | null;
  assigned_room_name: string | null;
  check_in_time: string | null;
  norma_particular: string | null;
}

/** POST /exam-access/check */
export interface EntryCheckResponse {
  success: boolean;
  message: string;
  data: {
    student: AccessStudent | null;
    access: EntryAccess;
    expulsion_history: ExpulsionHistoryItem[];
  };
}

export type DuringExamResult =
  | 'PRESENTE'
  | 'INGRESO EXCEPCIONAL'
  | 'EXPULSADO'
  | 'AUSENTE'
  | 'NO FIGURA EN EL EXAMEN';

export interface DuringExamStudentState {
  result: DuringExamResult;
  status_id: number | null;
  assigned_room_id: number | null;
  assigned_room_name: string | null;
  check_in_time: string | null;
  norma_particular: string | null;
  observations: string | null;
  expulsion_reason: string | null;
}

/** POST /exam-access/during-exam/check */
export interface DuringExamResponse {
  success: boolean;
  message: string;
  data: {
    student: AccessStudent;
    exam_student: DuringExamStudentState;
    expulsion_history: ExpulsionHistoryItem[];
  };
}
