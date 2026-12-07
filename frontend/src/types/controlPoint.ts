export interface ControlPointRoom {
  room_id: string;
  room_name: string;
  assistant_id: number | null;
  can_interact: boolean;
}

export interface ControlPointExam {
  exam_id: string;
  course_group_id: string;
  subject_name: string;
  group: string;
  exam_type: string;
  date: string;
  start_time: string;
  end_time: string;
  general_rules: string[];
  rooms: ControlPointRoom[];
}
