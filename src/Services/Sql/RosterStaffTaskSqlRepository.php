<?php

declare(strict_types=1);

namespace GeoFort\Services\Sql;

use PDO;
use PDOException;

final readonly class RosterStaffTaskSqlRepository
{
    public function __construct(private PDO $pdo) {}

    public function forPlan(int $planId): array
    {
        return $this->read('p.id = ?', $planId);
    }

    public function forDate(string $date): array
    {
        return $this->read("p.visit_date = ? AND p.status IN ('concept', 'published')", $date);
    }

    private function read(string $where, int|string $value): array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT t.* FROM roster_staff_tasks t
                JOIN roster_plans p ON p.id = t.roster_plan_id WHERE $where ORDER BY t.start_time, t.end_time, t.id");
            $stmt->execute([$value]);
            return array_map(static fn(array $r): array => [
                'id' => (int) $r['id'], 'planId' => (int) $r['roster_plan_id'], 'staffId' => (int) $r['staff_id'],
                'label' => $r['label'], 'startTime' => substr($r['start_time'], 0, 5), 'endTime' => substr($r['end_time'], 0, 5),
            ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') return []; // Read older schemas during rollout.
            throw $e;
        }
    }

    public function change(int $planId, ?int $taskId, ?array $task, int $actor): void
    {
        if ($task === null) {
            $stmt = $this->pdo->prepare('DELETE FROM roster_staff_tasks WHERE roster_plan_id = ? AND id = ?');
            $stmt->execute([$planId, $taskId]);
            return;
        }
        $values = [$task['staffId'], $task['label'], $task['startTime'], $task['endTime'], $actor, $planId];
        if ($taskId === null) {
            $stmt = $this->pdo->prepare('INSERT INTO roster_staff_tasks
                (staff_id, label, start_time, end_time, updated_by_admin_id, roster_plan_id) VALUES (?, ?, ?, ?, ?, ?)');
        } else {
            $stmt = $this->pdo->prepare('UPDATE roster_staff_tasks SET staff_id = ?, label = ?, start_time = ?,
                end_time = ?, updated_by_admin_id = ? WHERE roster_plan_id = ? AND id = ?');
            $values[] = $taskId;
        }
        $stmt->execute($values);
    }
}
