<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use GeoFort\Services\Dashboard\Roster\RosterXlsxWriter;

$fixtures = require __DIR__ . '/fixtures/RosterXlsxPlans.php';
$makePlan = static function (int $id, string $school, int $offset) use ($fixtures): array {
    $plan = $fixtures['modules-2'];
    $plan['id'] = $plan['bookingId'] = $id;
    $plan['visitDate'] = '2027-01-12';
    $plan['school']['name'] = $school;
    $plan['jointPlanning'] = ['id' => 8, 'planIds' => [41, 42]];
    foreach ($plan['planning']['staffCatalog'] as &$person) {
        $person['id'] += $offset;
        $person['name'] .= ' · ' . $school;
    }
    unset($person);
    $plan['planning']['selectedStaffIds'] = array_column($plan['planning']['staffCatalog'], 'id');
    $plan['planning']['staffCatalog'][] = ['id'=>700, 'name'=>'Sam Ondersteuning'];
    foreach ($plan['planning']['sessions'] as &$session) {
        foreach ($session['staffAssignments'] as &$assignment) {
            $assignment['id'] += $offset;
            $assignment['name'] .= ' · ' . $school;
        }
        unset($assignment);
    }
    unset($session);
    return $plan;
};
$a = $makePlan(41, 'Kompas', 0);
$b = $makePlan(42, 'Horizon', 100);
$b['status'] = 'published';
$task = static fn(int $id, int $planId, int $staffId, string $startTime, string $endTime, string $label): array =>
    compact('id', 'planId', 'staffId', 'startTime', 'endTime', 'label');
$a['planning']['staffTasks'] = [
    $task(1, 41, 101, '09:30', '10:15', 'Opbouw & voorbereiding'),
    $task(2, 41, 700, '10:30', '11:15', 'Materialen klaarzetten'),
    $task(3, 41, 700, '11:15', '11:30', 'Materialen klaarzetten'),
];
$b['planning']['staffTasks'] = [
    $task(4, 42, 700, '11:45', '12:30', 'Opruimen'),
];
$solo = $a;
unset($solo['jointPlanning']);
$solo['visitDate'] = '2027-01-11';
$solo['id'] = $solo['bookingId'] = 40;
foreach ($solo['planning']['staffTasks'] as &$t) {
    $t['planId'] = 40;
    $t['id'] += 10;
}
unset($t);
$before = serialize([$solo, $a, $b]);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$read = static function (string $file, int $sheet) use ($assert): array {
    $zip = new ZipArchive();
    $assert($zip->open($file, ZipArchive::CHECKCONS) === true, 'Invalid Excel archive');
    $doc = new DOMDocument();
    $assert($doc->loadXML($zip->getFromName('xl/worksheets/sheet' . $sheet . '.xml'), LIBXML_NONET), 'Invalid worksheet XML');
    $zip->close();
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('s', $doc->documentElement->namespaceURI);
    $assert($xp->query('//s:f')->length === 0, 'Unsafe formula');
    $rows = [];
    foreach ($xp->query('//s:row') as $row) {
        $cells = [];
        foreach ($xp->query('s:c', $row) as $cell) $cells[] = $cell->textContent;
        $rows[(int)$row->getAttribute('r')] = $cells;
    }
    $merges = [];
    foreach ($xp->query('//s:mergeCell') as $merge) $merges[] = $merge->getAttribute('ref');
    return [$doc->textContent, $rows, $merges];
};
$verify = static function (array $sheet, bool $joint = false) use ($assert): array {
    [$text, $rows, $merges] = $sheet;
    $start = array_search('Docentenrooster', array_map(static fn(array $r) => $r[0] ?? '', $rows), true);
    $assert($start !== false && substr_count($text, 'Docentenrooster') === 1, 'Expected one staff schedule');
    $headers = $rows[$start+1];
    $column = array_search('Sam Ondersteuning', $headers, true);
    $guide = array_search('Testdocent A · Kompas', $headers, true);
    $assert($column !== false && $guide !== false && count(array_keys($headers, 'Sam Ondersteuning')) === 1, 'Missing or duplicate task-only staff');
    $byTime = [];
    foreach ($rows as $n => $row) if ($n > $start+1 && !empty($row[0])) $byTime[$row[0]] = $n;
    $suffix = $joint ? "\n[School 1]" : '';
    $assert($rows[$byTime['09:30']][$guide] === 'Taak · Opbouw & voorbereiding' . $suffix, 'Setup missing');
    $assert(str_contains($rows[$byTime['10:00']][array_search('Testdocent B · Kompas', $headers, true)], 'Aankomst & welkom'), 'Welcome lost for another employee');
    $assert($rows[$byTime['10:30']][$column] === 'Taak · Materialen klaarzetten' . $suffix, 'Task in wrong column');
    $assert($rows[$byTime['11:15']][$column] === 'Taak · Materialen klaarzetten' . $suffix, 'Separate adjacent task lost');
    $letter = chr(65+$column);
    $assert(in_array($letter.$byTime['10:30'].':'.$letter.$byTime['11:00'], $merges, true), 'Task must span the lesson boundary once');
    $guideLetter = chr(65+$guide);
    $assert(in_array($guideLetter.$byTime['10:15'].':'.$guideLetter.$byTime['10:30'], $merges, true), 'Lesson split by unrelated task');
    if ($joint) {
        $assert($rows[$byTime['11:45']][$column] === "Taak · Opruimen\n[School 2]", 'Missing partner identity');
        $assert($rows[$byTime['12:00']][1] === '12:30', 'Cleanup after school truncated');
    } else $assert(!str_contains($text, 'Opruimen'), 'Partner task leaked');
    return array_values(array_filter($rows, static fn($r, $n) => $n >= $start && $r, ARRAY_FILTER_USE_BOTH));
};
$writer = new RosterXlsxWriter();
$paths = [];
foreach (['enkel', 'dubbel', 'week', 'extra'] as $name) $paths[$name] = tempnam(sys_get_temp_dir(), 'xlsx-task-');
try {
    $writer->write($paths['enkel'], $solo);
    $single = $verify($read($paths['enkel'], 3));
    $assert($single === $verify($read($paths['enkel'], 1)), 'Print and staff tabs disagree');
    $withoutTasks = $solo;
    unset($withoutTasks['planning']['staffTasks']);
    $writer->write($paths['extra'], $withoutTasks);
    $assert($read($paths['enkel'], 2) === $read($paths['extra'], 2), 'School timetable changed');
    $writer->writeJoint($paths['dubbel'], [$a, $b]);
    $joint = $verify($read($paths['dubbel'], 1), true);
    $verify($read($paths['dubbel'], 2));
    $assert(str_contains($read($paths['dubbel'], 3)[0], 'Taak · Opruimen') && !str_contains($read($paths['dubbel'], 3)[0], 'Opbouw &'), 'Wrong school sheet');
    $writer->writeWeek($paths['week'], ['week'=>'2027-W02','plans'=>[$solo, $a, $b]]);
    $assert(str_contains($read($paths['week'], 1)[0], 'Sam Ondersteuning'), 'Week overview omits task-only employee');
    $assert($single === $verify($read($paths['week'], 2)), 'Single week differs');
    $assert($joint === $verify($read($paths['week'], 3), true), 'Combined week differs');
    $writer->writeWeek($paths['extra'], ['week'=>'2027-W02','plans'=>[$a]]);
    $verify($read($paths['extra'], 3));
    $only = $a;
    $only['planning']['sessions'] = [];
    $only['planning']['staffTasks'] = [$task(9, 41, 700, '08:00', '09:00', '=1+2 <vrij> & veilig')];
    $writer->write($paths['extra'], $only);
    $assert(str_contains($read($paths['extra'], 3)[0], 'Taak · =1+2 <vrij> & veilig'), 'Task without lessons must remain literal');
    $assert(serialize([$solo, $a, $b]) === $before, 'Source changed');
    if (!empty($argv[1]) && is_dir($argv[1])) {
        foreach (['enkel','dubbel','week'] as $name) copy($paths[$name], $argv[1] . '/voorbeeld-' . $name . '.xlsx');
    }
    echo "PASS: task-only staff, setup, cleanup, exact cells and merges, school separation, combined and weekly parity, no writes to roster data\n";
} finally {
    foreach ($paths as $file) unlink($file);
}
