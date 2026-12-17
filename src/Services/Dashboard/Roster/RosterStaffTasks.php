<?php

declare(strict_types=1);

namespace GeoFort\Services\Dashboard\Roster;

use GeoFort\Services\Sql\RosterSnapshotSqlRepository;
use GeoFort\Services\Sql\RosterValidationSqlRepository;
use PDO;

/** Standalone work blocks staff time, never a room, a group or a teaching qualification. */
final class RosterStaffTasks
{
    public static function fixed(array $tasks): array
    {
        return array_map(static fn(array $t): array => [
            ...$t, 'isStaffTask' => true, 'staffIds' => [$t['staffId']], 'sessionId' => -$t['id'],
            'moduleKey' => '__task', 'groupCount' => 0, 'groupIds' => [], 'cookStaffId' => null,
        ], $tasks);
    }

    public static function conflicts(array $tasks, array $lessons): array
    {
        $errors = [];
        foreach ($tasks as $task) foreach ($lessons as $slot) {
            if (!in_array($task['staffId'], $slot['staffIds'], true) || !self::overlap($task, $slot)) continue;
            $errors[] = ['code' => 'STAFF_TASK_CONFLICT', 'planId' => $slot['planId'], 'sessionId' => $slot['sessionId'],
                'staffId' => $task['staffId'], 'taskId' => $task['id'], 'taskPlanId' => $task['planId'], 'startTime' => $slot['startTime'],
                'endTime' => $slot['endTime'], 'moduleKey' => $slot['moduleKey'],
                'message' => "Deze medewerker is al bezig met ‘{$task['label']}’ ({$task['startTime']}–{$task['endTime']})."];
        }
        return $errors;
    }

    public static function overlap(array $a, array $b): bool
    {
        return $a['startTime'] < $b['endTime'] && $b['startTime'] < $a['endTime'];
    }

    public static function unavailable(array $task, array $selection): bool
    {
        foreach ($selection as $row) {
            if ((int) $row['staff_id'] !== $task['staffId']) continue;
            if ((!empty($row['availability_start']) && $task['startTime'] < substr($row['availability_start'], 0, 5))
                || (!empty($row['availability_end']) && $task['endTime'] > substr($row['availability_end'], 0, 5))) return true;
        }
        return false;
    }

    /** Recheck after legacy editors write lessons, before their transaction commits. */
    public static function assertForPlan(PDO $pdo, int $planId): void
    {
        $raw = new RosterValidationSqlRepository($pdo);
        $date = (new \GeoFort\Services\Sql\RosterPlanSqlRepository($pdo))->findById($planId)['visit_date'] ?? null;
        if (!$date || !($tasks = $raw->tasksForDate($date))) return;
        $data = $raw->load($planId);
        $validator = new RosterValidationService($raw, new RosterSnapshotSqlRepository($pdo),
            new RosterPlanningConfig(), new RosterGenerationTemplateProvider());
        $errors = self::conflicts($tasks, $validator->occupancy($data));
        if ($errors) throw new RosterPlanException('STAFF_TASK_CONFLICT', 422, $errors[0]['message']);
        foreach ($data['staffTasks'] as $task) {
            if (self::unavailable($task, $data['selectedStaff'])) {
                throw new RosterPlanException('STAFF_TASK_UNAVAILABLE', 422, 'Er valt een taak buiten de beschikbaarheid van de medewerker.');
            }
        }
    }
}
