<?php

namespace App\DTOs;

class AllExamSummary
{
    /**
     * @param list<AllExamRoomSummary> $rooms
     * @param list<string> $generalRules
     * @param list<int> $studentGroupIds
     */
    public function __construct(
        public readonly string $examId,
        public readonly string $courseGroupId,
        public readonly string $subjectName,
        public readonly string $group,
        public readonly string $examType,
        public readonly string $date,
        public readonly string $startTime,
        public readonly string $endTime,
        public readonly array $rooms,
        public readonly array $generalRules = [],
        /** Whether the authenticated user can operate a control point in this exam. */
        public readonly bool $canInteract = false,
        public readonly ?string $startsAt = null,
        public readonly ?string $endsAt = null,
        public readonly array $studentGroupIds = [],
    ) {}

    public function toArray(): array
    {
        return [
            'exam_id' => $this->examId,
            'course_group_id' => $this->courseGroupId,
            'subject_name' => $this->subjectName,
            'group' => $this->group,
            'exam_type' => $this->examType,
            'date' => $this->date,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'starts_at' => $this->startsAt,
            'ends_at' => $this->endsAt,
            'student_group_ids' => $this->studentGroupIds,
            'can_interact' => $this->canInteract,
            'rooms' => array_map(
                fn(AllExamRoomSummary $room) => $room->toArray(),
                $this->rooms
            ),
            'general_rules' => $this->generalRules,
        ];
    }
}
