<?php

declare(strict_types=1);

namespace GeoFort\Services\Http\Api\Admin;

use GeoFort\Services\Dashboard\Roster\RosterPlanException;

final readonly class DashboardRosterStaffTaskRequest
{
    private function __construct(
        public int $planId,
        public int $expectedRevision,
        public ?int $taskId,
        public ?array $task,
        public bool $availabilityOnly = false,
    ) {}

    public static function fromArray(mixed $payload): self
    {
        $invalid = new RosterPlanException('INVALID_TASK', 422, 'Controleer de medewerker en de gegevens van de taak.');
        if (is_array($payload) && ($payload['action'] ?? null) === 'availability') {
            if (array_diff(array_keys($payload), ['action', 'planId', 'expectedRevision'])) throw $invalid;
            foreach (['planId', 'expectedRevision'] as $key) {
                if (!is_int($payload[$key] ?? null) || $payload[$key] <= 0) throw $invalid;
            }
            return new self($payload['planId'], $payload['expectedRevision'], null, null, true);
        }
        if (!is_array($payload) || !in_array($payload['action'] ?? null, ['save', 'delete'], true)) throw $invalid;
        $delete = $payload['action'] === 'delete';
        $fields = ['action', 'planId', 'expectedRevision', 'taskId'];
        if (!$delete) array_push($fields, 'staffId', 'label', 'startTime', 'endTime');
        if (array_diff(array_keys($payload), $fields)) throw $invalid;
        foreach (['planId', 'expectedRevision', 'taskId', 'staffId'] as $key) {
            if ($key === 'taskId' && !$delete && !isset($payload[$key])) continue;
            if ($key === 'staffId' && $delete) continue;
            if (!is_int($payload[$key] ?? null) || $payload[$key] <= 0) throw $invalid;
        }
        $task = null;
        if (!$delete) {
            if (!is_string($payload['label'] ?? null) || !preg_match('/\S/u', $payload['label'])
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $payload['label']) || mb_strlen(trim($payload['label'])) > 100) {
                throw new RosterPlanException('INVALID_TASK_LABEL', 422, 'Vul een korte taakomschrijving in van maximaal 100 tekens.');
            }
            foreach (['startTime', 'endTime'] as $key) {
                if (!is_string($payload[$key] ?? null) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $payload[$key])) throw $invalid;
            }
            if ($payload['startTime'] >= $payload['endTime']) {
                throw new RosterPlanException('INVALID_TASK_TIME', 422, 'De eindtijd moet na de begintijd liggen op dezelfde dag.');
            }
            $task = ['staffId' => $payload['staffId'], 'label' => trim($payload['label']),
                'startTime' => $payload['startTime'], 'endTime' => $payload['endTime']];
        }
        return new self($payload['planId'], $payload['expectedRevision'], $payload['taskId'] ?? null, $task);
    }
}
