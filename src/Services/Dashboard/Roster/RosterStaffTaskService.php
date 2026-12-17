<?php

declare(strict_types=1);

namespace GeoFort\Services\Dashboard\Roster;

use GeoFort\Services\Http\Api\Admin\DashboardRosterStaffTaskRequest;
use GeoFort\Services\Sql\{BookingDaySettingsSqlRepository, RosterJointWorkspaceSqlRepository, RosterPlanSqlRepository,
    RosterSingleWorkspaceSqlRepository, RosterSnapshotSqlRepository, RosterStaffTaskSqlRepository, RosterValidationSqlRepository};
use PDO;
use Throwable;

final readonly class RosterStaffTaskService
{
    public function __construct(private PDO $pdo) {}

    public function change(DashboardRosterStaffTaskRequest $request, int $actor): array
    {
        $id = $request->planId;
        $plans = new RosterPlanSqlRepository($this->pdo);
        $raw = new RosterValidationSqlRepository($this->pdo);
        if ($request->availabilityOnly) return $this->availability($request, $raw);
        $date = $plans->findById($id)['visit_date'] ?? null;
        if (!$date) throw new RosterPlanException('PLAN_NOT_FOUND', 404, 'Het rooster bestaat niet.');

        $this->pdo->beginTransaction();
        try {
            RosterStaffCatalogGuard::lock($this->pdo);
            (new BookingDaySettingsSqlRepository($this->pdo))->lockDate($date);
            $plan = $plans->lockPlan($id);
            $data = $raw->load($id);
            if (!$plan || !$data || $date !== $data['plan']['visit_date'] || (int) $plan['revision'] !== $request->expectedRevision) {
                throw new RosterPlanException('STALE_REVISION', 409, 'Het rooster is gewijzigd. Laad het opnieuw voordat je de taak opslaat.');
            }
            if ($plan['status'] !== 'concept') throw new RosterPlanException('PLAN_LOCKED', 409, 'Alleen in een concept kun je taken aanpassen.');
            $existing = $request->taskId === null ? null : (array_column($data['staffTasks'], null, 'id')[$request->taskId] ?? null);
            if ($request->taskId !== null && !$existing) throw new RosterPlanException('TASK_NOT_FOUND', 404, 'Deze taak hoort niet bij dit rooster.');
            $pair = $raw->pairForPlan($id);
            $options = $pair
                ? (new RosterJointWorkspaceSqlRepository($this->pdo))->options($pair['id'])
                : (new RosterSingleWorkspaceSqlRepository($this->pdo))->options($id);
            $affected = array_filter([$existing['staffId'] ?? null, $request->task['staffId'] ?? null]);
            if (array_intersect($affected, array_column($options['approvedStaff'] ?? [], 'id'))) {
                throw new RosterPlanException('STAFF_APPROVED', 409, 'Geef de goedgekeurde medewerker eerst vrij in het rooster.');
            }
            if ($request->task !== null) {
                $task = $request->task + ['id' => $request->taskId ?? 0, 'planId' => $id];
                $this->validate($task, $data, $raw, $pair['planIds'] ?? []);
                if ($existing && !array_diff_assoc($task, $existing)) {
                    $this->pdo->commit();
                    return ['revision' => $request->expectedRevision];
                }
            }
            (new RosterStaffTaskSqlRepository($this->pdo))->change($id, $request->taskId, $request->task, $actor);
            $revision = $plans->advanceRevision($id, $actor);
            $this->pdo->commit();
            return ['revision' => $revision];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Read only. The save path rechecks these same constraints under the day lock. */
    private function availability(DashboardRosterStaffTaskRequest $request, RosterValidationSqlRepository $raw): array
    {
        $id = $request->planId;
        $data = $raw->load($id);
        if (!$data || $data['plan']['status'] !== 'concept' || (int) $data['plan']['revision'] !== $request->expectedRevision) {
            throw new RosterPlanException('STALE_REVISION', 409, 'Het rooster is gewijzigd. Laad het opnieuw om taken te plannen.');
        }
        $pair = $raw->pairForPlan($id);
        $options = $pair
            ? (new RosterJointWorkspaceSqlRepository($this->pdo))->options($pair['id'])
            : (new RosterSingleWorkspaceSqlRepository($this->pdo))->options($id);
        $busy = $limits = [];
        foreach ($this->dayPlans($data, $raw) as [$planId, $source, $slots]) {
            if ($planId === $id || in_array($planId, $pair['planIds'] ?? [], true)) {
                foreach ($source['selectedStaff'] ?? [] as $member) {
                    if (empty($member['availability_start']) && empty($member['availability_end'])) continue;
                    $limits[] = [
                        'staffId' => (int) $member['staff_id'],
                        'start' => substr(($member['availability_start'] ?? null) ?: '00:00', 0, 5),
                        'end' => substr(($member['availability_end'] ?? null) ?: '23:59', 0, 5),
                    ];
                }
            }
            foreach ($slots as $slot) {
                foreach ($slot['staffIds'] as $staffId) {
                    $busy[] = ['planId' => $planId, 'staffId' => $staffId, 'start' => $slot['startTime'], 'end' => $slot['endTime']];
                }
            }
        }
        foreach ($raw->tasksForDate($data['plan']['visit_date']) as $task) {
            $busy[] = ['planId' => $task['planId'], 'taskId' => $task['id'], 'staffId' => $task['staffId'],
                'start' => $task['startTime'], 'end' => $task['endTime']];
        }
        return ['busy' => $busy, 'limits' => $limits, 'approved' => array_column($options['approvedStaff'] ?? [], 'id')];
    }

    private function dayPlans(array $data, RosterValidationSqlRepository $raw): iterable
    {
        $date = $data['plan']['visit_date'];
        $snapshots = new RosterSnapshotSqlRepository($this->pdo);
        $validator = new RosterValidationService($raw, $snapshots, new RosterPlanningConfig(), new RosterGenerationTemplateProvider());
        foreach ([$data['plan'], ...$raw->otherPlans($date, (int) $data['plan']['id'])] as $plan) {
            $id = (int) $plan['id'];
            if ($plan['status'] === 'published') {
                $snapshot = $snapshots->state($id)['current']['content'] ?? null;
                if (!$snapshot) throw new RosterPlanException('FINAL_SNAPSHOT_MISSING', 409, 'Een definitief rooster op deze dag kan niet worden gecontroleerd.');
                $source = $snapshot['stored'];
                $slots = $snapshot['occupancy'];
            } else {
                $source = $id === (int) $data['plan']['id'] ? $data : $raw->load($id);
                $slots = $validator->occupancy($source);
            }
            yield [$id, $source, $slots];
        }
    }

    /** Called under the plan and staff locks when a booking moves to another day. */
    public function validateNewDate(int $planId): void
    {
        $tasks = (new RosterStaffTaskSqlRepository($this->pdo))->forPlan($planId);
        if (!$tasks) return;
        $raw = new RosterValidationSqlRepository($this->pdo);
        $data = $raw->load($planId);
        $pairIds = $raw->pairForPlan($planId)['planIds'] ?? [];
        foreach ($tasks as $task) $this->validate($task, $data, $raw, $pairIds);
    }

    private function validate(array $task, array $data, RosterValidationSqlRepository $raw, array $pairIds): void
    {
        $staff = array_column($data['staff'], null, 'id')[$task['staffId']] ?? null;
        if (!$staff || !$staff['is_active']) throw new RosterPlanException('STAFF_INACTIVE', 422, 'Kies een actieve medewerker.');
        $date = $data['plan']['visit_date'];
        foreach ($raw->tasksForDate($date) as $other) {
            if ($other['id'] !== $task['id'] && $other['staffId'] === $task['staffId'] && RosterStaffTasks::overlap($task, $other)) {
                throw new RosterPlanException('STAFF_TASK_CONFLICT', 422, "Deze medewerker heeft al een taak van {$other['startTime']} tot {$other['endTime']}.");
            }
        }
        foreach ($this->dayPlans($data, $raw) as [$id, $source, $slots]) {
            if (($id === $task['planId'] || in_array($id, $pairIds, true)) && RosterStaffTasks::unavailable($task, $source['selectedStaff'] ?? [])) {
                throw new RosterPlanException('STAFF_TASK_UNAVAILABLE', 422, 'De taak valt buiten de beschikbaarheid van de medewerker.');
            }
            foreach (RosterStaffTasks::conflicts([$task], $slots) as $issue) {
                throw new RosterPlanException('STAFF_TASK_CONFLICT', 422, "Deze medewerker is al ingeroosterd van {$issue['startTime']} tot {$issue['endTime']}.");
            }
        }
    }
}
