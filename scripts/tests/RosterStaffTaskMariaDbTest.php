<?php

declare(strict_types=1);

require __DIR__ . '/Support/RosterLifecycleFixtures.php';

use GeoFort\Services\Dashboard\Roster\{RosterPlanException, RosterStaffTaskService, RosterStaffTasks, StaffDeploymentService};
use GeoFort\Services\Http\Api\Admin\DashboardRosterStaffTaskRequest;
use GeoFort\Services\Sql\StaffDeploymentSqlRepository;

$db = DisposableBookingMariaDb::create('staff_tasks');
try {
    $pdo = $db->pdo;
    RosterLifecycleFixtures::schema($pdo);
    $pdo->exec(file_get_contents(dirname(__DIR__, 2) . '/database/sql/2026-11-06_create_joint_workspace_events.sql'));
    $pdo->exec(file_get_contents(dirname(__DIR__, 2) . '/database/sql/2026-12-17_create_roster_staff_tasks.sql'));
    $s = RosterLifecycleFixtures::services($pdo);
    $service = new RosterStaffTaskService($pdo);
    $assert = RosterLifecycleFixtures::assert(...);
    $save = static fn(array $input) => $service->change(DashboardRosterStaffTaskRequest::fromArray($input), 1);
    $reject = static function (array $input, string $code) use ($save, $assert): void {
        try {
            $save($input);
            throw new RuntimeException("Expected $code");
        } catch (RosterPlanException $e) {
            $assert($e->publicCode === $code, 'Unexpected rejection: ' . $e->publicCode);
        }
    };
    $plan = RosterLifecycleFixtures::validPlan($pdo, $s);
    $id = $plan['id'];
    $availability = static fn(int $pid, int $revision) => $save(['action'=>'availability','planId'=>$pid,'expectedRevision'=>$revision]);
    $reject(['action'=>'availability','planId'=>$id,'expectedRevision'=>2], 'STALE_REVISION');
    $reject(['action'=>'availability','planId'=>$id,'expectedRevision'=>1,'taskId'=>1], 'INVALID_TASK');
    $slots = $s['validator']->occupancy($s['raw']->load($id));
    $first = $slots[0];
    $staffId = $first['staffIds'][0];
    $available = $availability($id, 1);
    $assert(in_array(['planId'=>$id,'staffId'=>$staffId,'start'=>$first['startTime'],'end'=>$first['endTime']], $available['busy'], true), 'Lesson not blocked in form');
    $base = ['planId' => $id, 'action' => 'save', 'expectedRevision' => 1, 'staffId' => $staffId,
        'startTime' => '09:00', 'endTime' => '09:30', 'label' => 'Opbouw Globe'];
    $reject(['label' => '   '] + $base, 'INVALID_TASK_LABEL');
    $reject(['label' => str_repeat('a', 101)] + $base, 'INVALID_TASK_LABEL');
    $reject(['startTime' => '25:00'] + $base, 'INVALID_TASK');
    $reject(['endTime' => '08:59'] + $base, 'INVALID_TASK_TIME');
    $reject(['staffId' => 999999] + $base, 'STAFF_INACTIVE');
    $reject(['startTime' => $first['startTime'], 'endTime' => $first['endTime']] + $base, 'STAFF_TASK_CONFLICT');
    $assert($save($base)['revision'] === 2, 'Create should advance revision');
    $reject($base, 'STALE_REVISION');
    $task = $s['service']->getPlan($id)['planning']['staffTasks'][0];
    $day = $availability($id, 2);
    $assert(in_array($task['id'], array_column($day['busy'], 'taskId'), true), 'Task missing from availability');
    $edit = ['expectedRevision' => 2, 'taskId' => $task['id']] + $base;
    $assert($save($edit)['revision'] === 2, 'No-op should preserve check');
    $reject(['expectedRevision' => 2, 'startTime' => '08:50'] + $base, 'STAFF_TASK_CONFLICT');
    $assert($save(['endTime' => $first['startTime']] + $edit)['revision'] === 3, 'Adjacent work allowed');
    $assert($s['validator']->validate($id, 3)->toArray()['valid'], 'Task should not count as a lesson');
    $assert($slots === $s['validator']->occupancy($s['raw']->load($id)), 'Lesson assignments changed');
    $delete = ['expectedRevision' => 3, 'action' => 'delete', 'taskId' => $task['id'], 'planId' => $id];
    $assert($save($delete)['revision'] === 4, 'Delete should advance revision');
    $assert($s['raw']->load($id)['staffTasks'] === [], 'Task was not removed');
    $save(['expectedRevision' => 4] + $base);
    $report = new StaffDeploymentService(new StaffDeploymentSqlRepository($pdo), $s['validator']);
    $getRow = static fn() => array_column($report->report(['year' => '2028'])['rows'], null, 'id')[$staffId];
    $row = $getRow();
    $assert($row['taskMinutes'] === 30 && $row['minutes'] === $row['guideMinutes'] + 30, 'Incorrect staff hours');
    $final = $s['lifecycle']->finalize($id, 5, 1);
    $assert($final['planning']['staffTasks'][0]['label'] === 'Opbouw Globe' && $getRow()['taskMinutes'] === 30, 'Task missing from final');
    $reject(['expectedRevision' => 6] + $base, 'PLAN_LOCKED');
    $other = RosterLifecycleFixtures::validPlan($pdo, $s);
    $otherDay = $availability($other['id'], 1);
    $assert(in_array($id, array_column($otherDay['busy'], 'planId'), true), 'Published school ignored by task availability');
    $reject(['planId' => $other['id']] + $base, 'STAFF_TASK_CONFLICT');
    $reject(['planId' => $other['id'], 'startTime' => $first['startTime'], 'endTime' => $first['endTime']] + $base, 'STAFF_TASK_CONFLICT');
    $reject(['planId' => $other['id'], 'expectedRevision' => 1] + $delete, 'TASK_NOT_FOUND');
    $save(['planId' => $other['id'], 'startTime' => '15:00', 'endTime' => '15:30'] + $base);
    $assert($getRow()['taskMinutes'] === 60, 'Task-only work at another school was not counted');
    $assert($s['service']->getPlan($id)['revision'] === 6 && $s['service']->getPlan($other['id'])['revision'] === 2, 'Incorrect revision after conflicts');
    $assert(RosterStaffTasks::unavailable($base, [['staff_id' => $staffId, 'availability_start' => '09:15:00']]), 'Start of availability ignored');
    // A qualified member on setup duty must not be suggested or applied for this lesson.
    $third = RosterLifecycleFixtures::validPlan($pdo, $s, date: '2028-10-17');
    $thirdId = $third['id'];
    $busy = $s['validator']->occupancy($s['raw']->load($thirdId))[0];
    $save(['planId' => $thirdId, 'startTime' => $busy['startTime'], 'endTime' => $busy['endTime']] + $base);
    $s['staff']->addPlanSelection($thirdId, [$staffId]);
    $workspace = new \GeoFort\Services\Dashboard\Roster\RosterJointWorkspaceService($pdo, true);
    $read = $workspace->run([$thirdId => 2], 'read', null, [], null, 1);
    $options = ['teamMode'=>'existing','shiftLessons'=>false,'moduleSwaps'=>true,'timePins'=>[],'staffPins'=>[],
        'retained'=>[],'additions'=>[],'approvedStaff'=>[],'releasedStaff'=>[],
        'target'=>['planId'=>$thirdId,'sessionId'=>$busy['sessionId'],'groupId'=>$busy['groupIds'][0],'cook'=>false]];
    $choices = $workspace->run([$thirdId => 2], 'candidates', $read['state'], $options, null, 1);
    $choice = array_column($choices['candidates'], null, 'id')[$staffId];
    $assert($choice['qualified'] && str_contains(implode(' ', $choice['reasons']), 'Opbouw Globe'), 'Reason should explain task');
    $draft = $read['state'];
    foreach ($draft[0]['sessions'][0]['groups'] as &$group) $group['staffIds'] = [$staffId];
    unset($group);
    $preview = $workspace->run([$thirdId => 2], 'preview', $draft, $options, null, 1);
    $assert(!$preview['report']['canApply'] && in_array('STAFF_TASK_CONFLICT', array_column($preview['report']['errors'], 'code'), true), 'Manual double-booking allowed');
    $optimizer = new \GeoFort\Services\Dashboard\Roster\RosterStaffOptimizer($s['staff']);
    $wizard = new \GeoFort\Services\Dashboard\Roster\RosterExistingLessonStaffing($pdo, $s['config'], $s['templates'], $s['staff'], $optimizer);
    $proposal = $wizard->preview($thirdId, [$staffId], null, [], null);
    $assert(!in_array($staffId, $proposal['sessions'][0]['assignedStaffIds'], true), 'Wizard double-booked setup staff');
    $assert($s['service']->getPlan($thirdId)['revision'] === 2, 'Preview modified plan');

    $fourth = RosterLifecycleFixtures::validPlan($pdo, $s, date: '2028-10-17');
    $fourthId = $fourth['id'];
    $pdo->beginTransaction();
    (new \GeoFort\Services\Sql\RosterPairSqlRepository($pdo))->create([$thirdId, $fourthId], '2028-10-17', 'lessons_first', 1);
    $pdo->commit();
    $pair = new \GeoFort\Services\Dashboard\Roster\RosterJointWorkspaceService($pdo);
    $revisions = [$thirdId => 2, $fourthId => 1];
    $pairState = $pair->run($revisions, 'read', null, [], null, 1)['state'];
    $options['target'] = ['planId' => $fourthId, 'sessionId' => $pairState[1]['sessions'][0]['id'],
        'groupId' => $pairState[1]['sessions'][0]['groups'][0]['id'], 'cook' => false];
    $pairedDay = $availability($fourthId, 1);
    $assert(in_array($thirdId, array_column($pairedDay['busy'], 'planId'), true) && count(array_column($pairedDay['busy'], 'taskId')) === 1,
        'Companion task ignored before editing');
    $both = $pair->run($revisions, 'candidates', $pairState, $options, null, 1);
    $choice = array_column($both['candidates'], null, 'id')[$staffId];
    $assert(str_contains(implode(' ', $choice['reasons']), 'Opbouw Globe'), 'Companion school did not block the task');
    $reject(['planId'=>$fourthId, 'startTime'=>$busy['startTime'], 'endTime'=>$busy['endTime']] + $base, 'STAFF_TASK_CONFLICT');
    $refs = (new \GeoFort\Services\Sql\RosterStaffManagementSqlRepository($pdo))->conceptReferences($staffId);
    $assert(in_array('task', array_column($refs, 'kind'), true), 'Task missing from employee change impact');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE roster_plans SET visit_date='2028-10-10' WHERE id=?")->execute([$thirdId]);
        $service->validateNewDate($thirdId);
        throw new RuntimeException('Visit date change created a conflicting task');
    } catch (RosterPlanException $e) {
        $assert($e->publicCode === 'STAFF_TASK_CONFLICT', 'Date change must recheck the new day');
    } finally {
        $pdo->rollBack();
    }

    $shared = new \GeoFort\Services\Sql\RosterJointWorkspaceSqlRepository($pdo);
    $shared->availability($thirdId, [['staff_id'=>$staffId,'availability_start'=>'09:45:00','availability_end'=>'15:00:00']]);
    $limits = $availability($fourthId, 1)['limits'];
    $assert(in_array(['staffId'=>$staffId,'start'=>'09:45','end'=>'15:00'], $limits, true), 'Pair availability was not shared');
    $reject(['planId'=>$fourthId] + $base, 'STAFF_TASK_UNAVAILABLE');
    $pairId = $s['raw']->pairForPlan($fourthId)['id'];
    $shared->record($pairId, 1, [], [], ['approvedStaff'=>[['id'=>$staffId]]]);
    $assert(in_array($staffId, $availability($fourthId, 1)['approved'], true), 'Approved member missing in task UI');
    $reject(['planId'=>$fourthId] + $base, 'STAFF_APPROVED');

    echo "PASS: task create/edit/delete, adjacent lesson, conflicts across schools, revision, hours and frozen publication\n";
} finally {
    $db->drop();
}
