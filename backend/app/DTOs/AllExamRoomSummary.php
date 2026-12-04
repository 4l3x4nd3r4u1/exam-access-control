<?php

namespace App\DTOs;

class AllExamRoomSummary
{
    public function __construct(
        public readonly string $roomId,
        public readonly string $roomName,
        public readonly ?int $assistantId,
        public readonly bool $canInteract,
        public readonly ?int $currentOperatorId = null,
        public readonly ?string $currentOperatorName = null,
        public readonly ?string $occupiedSince = null,
        public readonly bool $occupiedByMe = false,
        public readonly array $occupiedOperators = [],
    ) {}

    public function toArray(): array
    {
        return [
            'room_id' => $this->roomId,
            'room_name' => $this->roomName,
            'assistant_id' => $this->assistantId,
            'can_interact' => $this->canInteract,
            'occupied' => count($this->occupiedOperators) > 0
                || $this->currentOperatorId !== null,
            'occupied_by' => $this->currentOperatorId === null
                ? null
                : [
                    'user_id' => $this->currentOperatorId,
                    'full_name' => $this->currentOperatorName,
                    'since' => $this->occupiedSince,
                ],
            'occupied_operators' => $this->occupiedOperators,
            'occupied_by_me' => $this->occupiedByMe,
        ];
    }
}