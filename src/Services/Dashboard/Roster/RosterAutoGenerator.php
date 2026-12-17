<?php

declare(strict_types=1);

namespace GeoFort\Services\Dashboard\Roster;

use GeoFort\Booking\BookingProgramConfig;
use GeoFort\Services\Sql\RosterPlanSqlRepository;
use GeoFort\Services\Sql\RosterSessionSqlRepository;
use GeoFort\Services\Sql\RosterStaffSqlRepository;
use GeoFort\Services\Sql\RosterLessonPreferencesSqlRepository;
use GeoFort\Services\Sql\RosterValidationSqlRepository;
use GeoFort\Services\Sql\RosterSnapshotSqlRepository;
use GeoFort\Services\Sql\StoredBookingSqlRepository;
use PDO;
use RuntimeException;
use Throwable;

final readonly class RosterAutoGenerator
{
    private RosterModuleCapacityService $capacity;

    public function __construct(
        private PDO $pdo,
        private StoredBookingSqlRepository $bookings,
        private RosterPlanSqlRepository $plans,
        private RosterSessionSqlRepository $sessions,
        private RosterPlanningConfig $config,
        private RosterGenerationTemplateProvider $templates,
        private ?RosterStaffSqlRepository $staff = null,
        private ?RosterStaffOptimizer $staffOptimizer = null,
        ?RosterModuleCapacityService $capacity = null,
    ) {
        $this->capacity = $capacity ?? new RosterModuleCapacityService(new RosterValidationSqlRepository($pdo), new RosterSnapshotSqlRepository($pdo), $config);
    }

    /**
     * @param list<array{label?:mixed,startTime?:mixed,endTime?:mixed}> $rounds
     * @param list<int> $staffIds
     * @param list<array{staffId:int,moduleKeys:list<string>}> $plannerModulePreferences
     * @param bool $preferGeoFortKe Deprecated compatibility metadata; ignored by generation policy.
     * @return array<string,mixed>
     */
    public function preview(
        int $planId,
        array $rounds,
        array $staffIds = [],
        string $staffingMode = 'with_staff',
        bool $preferGeoFortKe = true,
        ?int $cookStaffId = null,
        array $plannerModulePreferences = [],
        ?array $lessonPreferences = null,
        bool $useExistingLessons = false,
        bool $optimizeExistingLessons = false,
    ): array {
        $this->pdo->beginTransaction();
        try {
            $revision = $this->staff !== null || (new RosterValidationSqlRepository($this->pdo))->pairForPlan($planId) !== null
                ? RosterStaffCatalogGuard::lock($this->pdo) : 0;
            $proposal = $this->calculatePreview($planId, $rounds, $staffIds, $staffingMode, $preferGeoFortKe, $cookStaffId, $plannerModulePreferences, $lessonPreferences, $useExistingLessons, $optimizeExistingLessons);
            $this->pdo->rollBack();
            return [...$proposal, 'catalogRevision' => $revision];
        } catch (Throwable $exception) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $exception; }
    }

    /**
     * Read-only lesson search used inside the day wizard's consistent transaction.
     * All proposals are revalidated by the day service; no personnel or saved sessions are changed.
     * @return list<list<array<string,mixed>>>
     */
    public function lessonCandidates(int $planId): array
    {
        $context = $this->context($planId);
        $moduleCount = count($context['modules']);
        if (!RosterManualProgramPolicy::supportsModuleCount($moduleCount)) {
            throw new RosterPlanException('MANUAL_PROGRAM_REQUIRED', 422, 'Sla eerst een geldig programma op.');
        }
        if ($context['planningMode'] === 'custom') {
            $manual = $this->plans->manualContextForPlan($planId);
            $blocks = json_decode((string) ($manual['rounds_json'] ?? '[]'), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($blocks) || !RosterManualProgramPolicy::matchesTimelineStructure($blocks, $moduleCount, $context['program'], $context['programVersion'] ?? null)) {
                throw new RosterPlanException('MANUAL_TIMELINE_REQUIRED', 422, 'Sla eerst de volledige dagindeling van beide scholen op.');
            }
            $rounds = array_values(array_filter($blocks, static fn (array $b): bool => $b['type'] === 'round'));
        } else {
            $rounds = $this->templates->defaultRounds($context['program'], $moduleCount);
        }
        $rounds = $this->validateRounds($context['program'], $rounds, $moduleCount);
        $modules = array_map(static fn (array $m): array => [...$m, 'programModuleCount' => $moduleCount], $this->generationModuleOrder($context['modules']));
        $companion = $this->companion($planId);
        return array_slice($this->standardLessonCandidates(
            array_values($context['groups']), $rounds, $modules,
            $this->fixedLessonOccupancy($planId, $context['visitDate'], $companion),
            true,
            RosterLessonPreferences::forModules((new RosterLessonPreferencesSqlRepository($this->pdo))->forPlan($planId), $modules),
        ), 0, 120);
    }

    /** The saved companion is fixed, regardless of which school was selected first. */
    private function companion(int $planId): ?array
    {
        $raw = new RosterValidationSqlRepository($this->pdo);
        $pair = $raw->pairForPlan($planId);
        if ($pair === null) return null;
        $id = array_values(array_filter($pair['planIds'], static fn(int $id): bool => $id !== $planId))[0];
        $data = $raw->load($id);
        if ($data === null) throw new RosterPlanException('PLAN_NOT_FOUND', 409, 'De gekoppelde school ontbreekt. Laad de planning opnieuw.');
        $snapshots = new RosterSnapshotSqlRepository($this->pdo);
        if ($data['plan']['status'] === 'published') {
            $snapshot = $snapshots->state($id)['current'];
            if ($snapshot === null) throw new RosterPlanException('FINAL_SNAPSHOT_MISSING', 409, 'De definitieve lesindeling van de gekoppelde school ontbreekt.');
            $occupancy = $snapshot['content']['occupancy'];
            $cook = $snapshot['content']['stored']['settings']['cook_staff_id'] ?? null;
        } else {
            $validator = new RosterValidationService($raw, $snapshots, $this->config, $this->templates);
            $occupancy = $validator->occupancy($data);
            $cook = $data['settings']['cook_staff_id'] ?? null;
        }
        $occupancy = array_map(static fn(array $row): array => [...$row, 'pairId'=>$pair['id'], 'cookStaffId' => $row['cookStaffId'] ?? ($row['moduleKey'] === 'Voedsel-Innovatie' && $cook !== null ? (int)$cook : null)], $occupancy);
        return ['cookStaffId' => $cook === null ? null : (int)$cook, 'pairId' => $pair['id'], 'pairRevision' => $pair['revision'], 'planId' => $id,
            'revision' => (int) $data['plan']['revision'], 'status' => $data['plan']['status'], 'occupancy' => $occupancy];
    }

    private function proposalOccupancy(int $planId, array $proposal): array
    {
        return array_map(static fn(array $session): array => [
            'planId' => $planId, 'moduleKey' => $session['moduleKey'],
            'startTime' => $session['startTime'], 'endTime' => $session['endTime'],
            'groupCount' => count($session['groupIds']),
        ], $proposal);
    }

    /** Published plans and the saved companion stay fixed during generation. */
    private function fixedLessonOccupancy(int $planId, string $date, ?array $companion): array
    {
        $fixed = $companion['occupancy'] ?? [];
        $raw = new RosterValidationSqlRepository($this->pdo);
        $snapshots = new RosterSnapshotSqlRepository($this->pdo);
        foreach ($raw->otherPlans($date, $planId) as $other) {
            if ($other['status'] !== 'published' || (int) $other['id'] === ($companion['planId'] ?? null)) continue;
            $snapshot = $snapshots->state((int) $other['id'])['current'];
            if ($snapshot === null) throw new RosterPlanException('FINAL_SNAPSHOT_MISSING', 409, 'Een definitief rooster heeft geen geldige snapshot.');
            $fixed = [...$fixed, ...$snapshot['content']['occupancy']];
        }
        return $fixed;
    }

    /** Use physical capacity; exceptional one-guide/two-group sessions remain excluded. */
    private function standardLessonCandidates(array $groups, array $rounds, array $modules, array $fixed, bool $allOffsets = false, ?array $preferences = null): array
    {
        $preferences ??= RosterLessonPreferences::defaults($modules);
        $search = new RosterPairedLessonSearch($this->config, true);
        $matrix = $search->solve(count($groups), $rounds, array_column($modules, 'key'), $fixed, $preferences['moduleOrder']);
        $candidates = [];
        if ($matrix !== []) {
            $proposal = [];
            foreach ($rounds as $r => $round) foreach ($modules as $module) {
                $assigned = [];
                foreach ($groups as $g => $group) if ($matrix[$g][$r] === $module['key']) $assigned[] = $group;
                foreach (array_chunk($assigned, $this->config->effectiveMaxGroupsForCompressionLevel($module['key'], 1)) as $chunk) {
                    $proposal[] = $this->proposalSession($module, $round, array_column($chunk, 'id'), array_column($chunk, 'label'));
                }
            }
            $candidates[] = $proposal;
        }
        $offsets = $fixed === [] && !$allOffsets && !($preferences['allowLateVi'] ?? false) && ($preferences['moduleOrder'][0] ?? null) === 'Voedsel-Innovatie' ? [0] : array_keys($rounds);
        $limit = max(1, intdiv(600, count($offsets)));
        foreach ($offsets as $offset) {
            $candidates = [...$candidates, ...$this->buildLessonProposalCandidates($groups, $rounds, $modules, $limit, 1, $offset, true)];
        }
        if (!in_array('Voedsel-Innovatie', array_column($modules, 'key'), true)) {
            foreach ($this->modulePermutations($modules) as $order) {
                $candidates = [...$candidates, ...$this->buildLessonProposalCandidates($groups, $rounds, $order, 1, 1, 0, true)];
            }
        }
        $candidates = array_values(array_filter($candidates, static fn(array $p): bool => $search->conflicts($p, $fixed) === []));
        $candidates = array_map(fn(array $p): array => RosterLessonPreferences::apply($p, $preferences, $this->config), $candidates);
        $ranked = array_map(fn(array $p): array => [
            'sessions' => $p,
            'score' => [$search->preferenceScore($p, $fixed), ...$this->lessonResourceScore($p, $rounds, $preferences['moduleOrder'])],
        ], $candidates);
        usort($ranked, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);
        return array_column($ranked, 'sessions');
    }

    /** Within normal capacity, honor each module rank, then minimize people and minutes. */
    private function lessonResourceScore(array $proposal, array $rounds, array $moduleOrder): array
    {
        $peak = 0;
        $minutes = 0;
        $moduleScores = array_fill_keys($moduleOrder, 0);
        foreach ($rounds as $index => $round) {
            $people = 0;
            foreach ($proposal as $session) {
                if ($session['startTime'] !== $round['startTime']) continue;
                $guides = (int) $session['minimumGeoFortStaff'];
                if ($session['moduleKey'] === 'Voedsel-Innovatie') $guides++;
                if (isset($moduleScores[$session['moduleKey']])) $moduleScores[$session['moduleKey']] += $index * count($session['groupIds']);
                $people += $guides;
                $minutes += $guides * ($this->minutes($session['endTime']) - $this->minutes($session['startTime']));
            }
            $peak = max($peak, $people);
        }
        return [...array_values($moduleScores), $peak, $minutes, count($proposal)];
    }

    /** Bounded search with the wizard's own times; earlier VI stays the first preference. */
    private function pairedCandidates(array $groups, array $rounds, array $modules, int $compression, array $fixed, array $moduleOrder = []): array
    {
        $search = new RosterPairedLessonSearch($this->config);
        $matrix = $search->solve(count($groups), $rounds, array_column($modules, 'key'), $fixed, $moduleOrder ?: 'Voedsel-Innovatie');
        $candidates = [];
        if ($matrix !== []) {
            $proposal = [];
            foreach ($rounds as $r => $round) foreach ($modules as $module) {
                $assigned = [];
                foreach ($groups as $g => $group) if ($matrix[$g][$r] === $module['key']) $assigned[] = $group;
                foreach (array_chunk($assigned, $this->config->effectiveMaxGroupsForCompressionLevel($module['key'], $compression)) as $chunk) {
                    $proposal[] = $this->proposalSession($module, $round, array_column($chunk, 'id'), array_column($chunk, 'label'));
                }
            }
            $candidates[] = $proposal;
        }
        if (in_array('Voedsel-Innovatie', array_column($modules, 'key'), true)) {
            $limit = max(1, intdiv(120, count($rounds)));
            for ($offset = 0; $offset < count($rounds); $offset++) {
                foreach ($this->buildLessonProposalCandidates($groups, $rounds, $modules, $limit, $compression, $offset) as $candidate) $candidates[] = $candidate;
            }
        } else {
            foreach ($this->modulePermutations($modules) as $order) {
                foreach ($this->buildLessonProposalCandidates($groups, $rounds, $order, 1, $compression) as $candidate) $candidates[] = $candidate;
                if (count($candidates) >= 120) break;
            }
        }
        // Personnel preferences must not select a worse lesson-capacity result.
        $scores = array_map(fn(array $p): int => $search->score($p, $fixed), $candidates);
        $minimum = $scores === [] ? 0 : min($scores);
        return array_values(array_filter($candidates, static fn(array $p, int $i): bool => $scores[$i] === $minimum, ARRAY_FILTER_USE_BOTH));
    }

    private function applyBatsSupervision(array $sessions, array $preferences): array
    {
        return array_map(static function(array $session) use ($preferences): array {
            if ($session['moduleKey'] !== 'Klimparcours') return $session;
            $session['schoolFallback'] = ($preferences['supervision']['Klimparcours'] ?? 'school') === 'school';
            // GeoFort is an explicit preference; mandatory lessons always receive staff first.
            $session['minimumGeoFortStaff'] = 0;
            return $session;
        }, $sessions);
    }

    private function calculatePreview(
        int $planId,
        array $rounds,
        array $staffIds = [],
        string $staffingMode = 'with_staff',
        bool $preferGeoFortKe = true,
        ?int $cookStaffId = null,
        array $plannerModulePreferences = [],
        ?array $lessonPreferences = null,
        bool $useExistingLessons = false,
        bool $optimizeExistingLessons = false,
    ): array {
        if ($optimizeExistingLessons && !$useExistingLessons) {
            throw new RosterPlanException('INVALID_EXISTING_LESSON_MODE', 422, 'Optimaliseer vanuit een opgeslagen lesrooster.');
        }
        $context = $this->context($planId);
        $companion = $this->companion($planId);
        if ($useExistingLessons) {
            if ($staffingMode !== 'with_staff' || $this->staff === null || $this->staffOptimizer === null) {
                throw new RosterPlanException('INVALID_EXISTING_LESSON_MODE', 422, 'Gebruik Lesrooster + personeel om docenten aan de opgeslagen lessen toe te voegen.');
            }
            $this->validateStaffSelection($staffIds, $cookStaffId, $staffingMode, $context['modules']);
            $preferences = $this->normalizePlannerModulePreferences($plannerModulePreferences, $staffIds, $context['modules'], $staffingMode);
            $lessonChoices = !$optimizeExistingLessons ? null : ($lessonPreferences === null
                ? RosterLessonPreferences::forModules((new RosterLessonPreferencesSqlRepository($this->pdo))->forPlan($planId), $context['modules'])
                : RosterLessonPreferences::validate($lessonPreferences, $context['modules']));
            $result = (new RosterExistingLessonStaffing($this->pdo, $this->config, $this->templates, $this->staff, $this->staffOptimizer))
                ->preview($planId, $staffIds, $cookStaffId, $preferences, $companion, $optimizeExistingLessons,
                    $lessonChoices['moduleOrder'] ?? [], $lessonChoices['allowLateVi'] ?? false);
            $result['lessonPreferences'] = $lessonChoices;
            return $result;
        }
        $groups = $context['groups'];
        $modules = $context['modules'];
        $lessonPreferences = ($lessonPreferences === null
                ? RosterLessonPreferences::forModules((new RosterLessonPreferencesSqlRepository($this->pdo))->forPlan($planId), $modules)
                : RosterLessonPreferences::validate($lessonPreferences, $modules));

        $rounds = $this->validateRounds(
            $context['program'],
            $rounds,
            count($modules),
        );

        if ($modules === [] || count($rounds) !== count($modules)) {
            throw new RosterPlanException(
                'GENERATION_MODULE_ROUND_MISMATCH',
                422,
                'Automatische generatie vereist voor iedere programmamodule precies een ronde.',
            );
        }

        $staffingMode = $this->normalizeStaffingMode($staffingMode);
        if ($staffingMode === 'lesson_only') {
            $staffIds = [];
            $cookStaffId = null;
        }

        $hasViInputModule = in_array(
            'Voedsel-Innovatie',
            array_column($modules, 'key'),
            true,
        );
        if (!$hasViInputModule) {
            $cookStaffId = null;
        }

        $hasKeInputModule = in_array(
            'Klimaat-Experience',
            array_column($modules, 'key'),
            true,
        );
        if (!$hasKeInputModule) {
            $preferGeoFortKe = false;
        }

        $this->validateStaffSelection($staffIds, $cookStaffId, $staffingMode, $context['modules']);
        $plannerModulePreferences = $this->normalizePlannerModulePreferences(
            $plannerModulePreferences,
            $staffIds,
            $modules,
            $staffingMode,
        );

        $orderedModules = $this->generationModuleOrder($modules);
        $orderRanks = array_flip($lessonPreferences['moduleOrder'] ?? []);
        usort($orderedModules, static fn(array $a, array $b): int => ($orderRanks[$a['key']] ?? PHP_INT_MAX) <=> ($orderRanks[$b['key']] ?? PHP_INT_MAX));
        $programModuleCount = count($orderedModules);
        $orderedModules = array_map(
            static fn (array $module): array => [
                ...$module,
                'programModuleCount' => $programModuleCount,
            ],
            $orderedModules,
        );

        $hasViModule = in_array(
            'Voedsel-Innovatie',
            array_column($orderedModules, 'key'),
            true,
        );
        $cookMissing = $staffingMode === 'with_staff'
            && $hasViModule
            && $cookStaffId === null;

        $optimized = [
            'assignments' => [],
            'unfilledRequiredAssignments' => 0,
            'unfilledRequiredSessionIndexes' => [],
            'schoolFallbackSessionIndexes' => [],
            'selectedStaffCount' => 0,
            'targetWorkMinutes' => 0,
            'staff' => [],
            'cook' => null,
        ];

        $proposal = [];
        $selectedCompressionLevel = 1;
        $candidateCount = 0;
        $lessonStructureIssue = null;

        $bestValidProposal = null;
        $bestValidOptimized = null;
        $bestValidScore = [PHP_INT_MAX, PHP_INT_MAX];
        $bestValidCompressionLevel = 1;

        $bestInvalidProposal = null;
        $bestInvalidOptimized = null;
        $bestInvalidHardCount = PHP_INT_MAX;
        $bestInvalidScore = [PHP_INT_MAX, PHP_INT_MAX];
        $bestInvalidCompressionLevel = 1;

        $compressionLevels = $staffingMode === 'with_staff'
            ? [1, 2, 3, 4]
            : [1];

        $staffTasks = (new \GeoFort\Services\Sql\RosterStaffTaskSqlRepository($this->pdo))->forDate($context['visitDate']);
        $staffFixed = [...($companion['occupancy'] ?? []), ...RosterStaffTasks::fixed($staffTasks)];
        $searchCatalog = $this->staff === null ? null : array_column($this->staff->membersByIds(array_values(array_unique([...$staffIds, ...($cookStaffId === null ? [] : [$cookStaffId])]))), null, 'id');
        $fixedLessons = $this->fixedLessonOccupancy($planId, $context['visitDate'], $companion);
        foreach ($compressionLevels as $compressionLevel) {
            $levelHasValid = false;

            $candidates = $staffingMode === 'lesson_only'
                ? $this->standardLessonCandidates(array_values($groups), array_values($rounds), $orderedModules,
                    $fixedLessons, false, $lessonPreferences)
                : ($fixedLessons !== []
                    ? $this->pairedCandidates(array_values($groups), array_values($rounds), $orderedModules, $compressionLevel, $fixedLessons, $lessonPreferences['moduleOrder'])
                    : $this->staffedLessonCandidates(array_values($groups), array_values($rounds), $orderedModules, $compressionLevel, $lessonPreferences));
            if (!empty($companion['occupancy'])) {
                $fitting = [];
                foreach ($candidates as $candidate) {
                    $result = new RosterValidationResult($planId, $context['revision']);
                    $this->capacity->validateOccupancy([...$this->proposalOccupancy($planId, $candidate), ...$companion['occupancy']], $result, $planId);
                    if ($result->errors === []) $fitting[] = $candidate;
                }
                // If search fails, keep a concrete draft and report its conflicts below.
                if ($fitting !== []) $candidates = $fitting;
            }
            if ($staffingMode === 'with_staff') {
                $candidates = array_map(fn(array $candidate): array => $this->applyBatsSupervision($candidate, $lessonPreferences), $candidates);
            }
            $candidateCount += count($candidates);

            if ($candidates === []) {
                continue;
            }

            if ($staffingMode === 'lesson_only') {
                $proposal = $candidates[0];
                $selectedCompressionLevel = $compressionLevel;
                break;
            }

            if ($this->staffOptimizer === null) {
                continue;
            }

            foreach ($candidates as $candidate) {
                $candidateOptimized = $this->staffOptimizer->optimize(
                    $candidate,
                    $staffIds,
                    $preferGeoFortKe,
                    $cookStaffId,
                    $plannerModulePreferences,
                    $staffFixed,
                    $planId, $companion['pairId'] ?? null, $searchCatalog,
                );

                $hardCount = (int) $candidateOptimized['unfilledRequiredAssignments']
                    + ($cookMissing ? 1 : 0);
                if (!empty($companion['occupancy'])) {
                    $joint = new RosterValidationResult($planId, $context['revision']);
                    $this->capacity->validateOccupancy([...$this->proposalOccupancy($planId, $candidate), ...$companion['occupancy']], $joint, $planId);
                    $hardCount += count($joint->errors);
                    if ($cookStaffId !== null) foreach ($candidate as $session) {
                        if ($session['moduleKey'] !== 'Voedsel-Innovatie') continue;
                        foreach ($companion['occupancy'] as $fixed) {
                            $ownFood=[...$this->proposalOccupancy($planId,[$session])[0], 'pairId'=>$companion['pairId'], 'cookStaffId'=>$cookStaffId, 'staffIds'=>[$cookStaffId]];
                            if (RosterSharedFoodStaffing::compatible($ownFood,$fixed) && $fixed['cookStaffId'] !== null && $fixed['cookStaffId'] !== $cookStaffId) { $hardCount++; break; }
                            if (in_array($cookStaffId, $fixed['staffIds'], true) && $fixed['startTime'] < $session['endTime'] && $fixed['endTime'] > $session['startTime']
                                && !RosterSharedFoodStaffing::allows($ownFood,$fixed,$cookStaffId)) { $hardCount++; break; }
                        }
                    }
                }

                $score = $this->staffedCandidateScore(
                    $candidateOptimized,
                    $candidate,
                    $rounds,
                    $lessonPreferences['moduleOrder'] ?? [],
                );
                if ($companion !== null) {
                    // A joint VI team is one real shift, not two school assignments.
                    // Prefer this saving after coverage/headcount, before soft balancing.
                    $sharedFoodMinutes = 0;
                    foreach ($candidate as $i => $session) {
                        $own = [...$this->proposalOccupancy($planId, [$session])[0], 'pairId'=>$companion['pairId'],
                            'cookStaffId'=>$cookStaffId, 'staffIds'=>[...($candidateOptimized['assignments'][$i]??[]), ...($cookStaffId===null?[]:[$cookStaffId])]];
                        foreach ($companion['occupancy'] as $fixed) {
                            if (!RosterSharedFoodStaffing::compatible($own, $fixed)) continue;
                            $duration = (int)substr($session['endTime'],0,2)*60+(int)substr($session['endTime'],3,2)
                                - (int)substr($session['startTime'],0,2)*60-(int)substr($session['startTime'],3,2);
                            foreach (array_intersect($own['staffIds'], $fixed['staffIds']) as $id) {
                                if (RosterSharedFoodStaffing::allows($own,$fixed,$id)) $sharedFoodMinutes += $duration;
                            }
                        }
                    }
                    array_splice($score, count($score)-1, 0, [-$sharedFoodMinutes]);
                }

                if ($hardCount === 0) {
                    $levelHasValid = true;

                    if ($bestValidProposal === null || $score < $bestValidScore) {
                        $bestValidProposal = $candidate;
                        $bestValidOptimized = $candidateOptimized;
                        $bestValidScore = $score;
                        $bestValidCompressionLevel = $compressionLevel;
                    }
                    continue;
                }

                if (
                    $bestInvalidProposal === null
                    || $hardCount < $bestInvalidHardCount
                    || (
                        $hardCount === $bestInvalidHardCount
                        && $score < $bestInvalidScore
                    )
                ) {
                    $bestInvalidProposal = $candidate;
                    $bestInvalidOptimized = $candidateOptimized;
                    $bestInvalidHardCount = $hardCount;
                    $bestInvalidScore = $score;
                    $bestInvalidCompressionLevel = $compressionLevel;
                }
            }

            if ($levelHasValid) {
                break;
            }
        }

        if ($staffingMode === 'with_staff') {
            if ($bestValidProposal !== null && $bestValidOptimized !== null) {
                $proposal = $bestValidProposal;
                $optimized = $bestValidOptimized;
                $selectedCompressionLevel = $bestValidCompressionLevel;
            } elseif ($bestInvalidProposal !== null && $bestInvalidOptimized !== null) {
                // Preview blijft altijd beschikbaar: laat de beste onvolledige
                // kandidaat zien en verklaar daarna exact wat nog fout is.
                $proposal = $bestInvalidProposal;
                $optimized = $bestInvalidOptimized;
                $selectedCompressionLevel = $bestInvalidCompressionLevel;
            }
        }

        if ($proposal === []) {
            if ($staffingMode === 'lesson_only') {
                throw new RosterPlanException(
                    'GENERATION_NO_STANDARD_LESSON_SCHEDULE',
                    422,
                    'Geen lesindeling gevonden binnen de beschikbare modulecapaciteit voor deze groepen en tijden. Controleer de groepsindeling, lesrondes en andere scholen op deze dag. Ontbrekende docentnamen zijn bij Alleen lesrooster geen belemmering.',
                );
            }
            $proposal = $this->buildEmergencyLessonProposal(
                array_values($groups),
                array_values($rounds),
                $orderedModules,
            );
            $lessonStructureIssue = [
                'code' => 'GENERATION_NO_VALID_LESSON_SCHEDULE',
                'message' => 'Binnen de normale parallel- en sessieregels is nog geen volledig lesrooster gevonden. Dit is het dichtstbijzijnde voorbeeld.',
                'moduleKey' => null,
                'moduleLabel' => null,
                'startTime' => null,
                'endTime' => null,
                'groupLabels' => [],
                'requiredStaff' => null,
                'assignedStaff' => null,
                'eligibleStaffNames' => [],
            ];

            $proposal = $this->applyBatsSupervision($proposal, $lessonPreferences);

            // Ook het noodvoorbeeld krijgt een personeelsanalyse.
            if ($staffingMode === 'with_staff' && $this->staffOptimizer !== null) {
                $optimized = $this->staffOptimizer->optimize(
                    $proposal,
                    $staffIds,
                    $preferGeoFortKe,
                    $cookStaffId,
                    $plannerModulePreferences,
                    $staffFixed,
                    $planId, $companion['pairId'] ?? null, $searchCatalog,
                );
            }
        }
        $parallel = $this->parallelCounts($proposal);
        $warnings = [];
        if ($optimized['searchLimited'] ?? false) $warnings[] = ['code' => 'STAFF_SEARCH_LIMIT', 'message' => 'De personeelszoeker heeft niet alle mogelijkheden onderzocht. Controleer het voorstel; alle harde regels blijven gelden.'];
        foreach ($parallel as $key => $count) {
            [$startTime, $moduleKey] = explode('|', $key, 2);
            if ($count > $this->config->normalMaxParallel($moduleKey)) {
                $module = $this->config->moduleOption($moduleKey, $context['programVersion'] ?? null);
                $warnings[] = [
                    'code' => 'PARALLEL_LOCATION_REVIEW',
                    'message' => "{$module['label']} staat {$count} keer parallel om {$startTime}; controleer ruimte/capaciteit.",
                ];
            }
        }


        $fallbackSet = array_fill_keys(
            array_map('intval', $optimized['schoolFallbackSessionIndexes'] ?? []),
            true,
        );

        foreach ($proposal as $index => &$session) {
            $session['assignedStaffIds'] = array_values(array_unique(array_map(
                'intval',
                $optimized['assignments'][$index] ?? [],
            )));
            $session['schoolFallback'] = isset($fallbackSet[$index]);
            if ($session['schoolSupervisionAllowed']) {
                $session['schoolFallback'] = $staffingMode === 'lesson_only'
                    ? ($lessonPreferences['supervision'][$session['moduleKey']] ?? 'geofort') === 'school'
                    : ($session['assignedStaffIds'] === [] && $this->staffOptimizer !== null);
            }
        }
        unset($session);

        $hardIssues = $this->buildGenerationHardIssues(
            $proposal,
            $optimized,
            $staffIds,
            $cookMissing,
            $lessonStructureIssue,
        );
        $occupancy = array_map(static fn (array $session): array => [
            'planId' => $planId,
            'moduleKey' => $session['moduleKey'],
            'startTime' => $session['startTime'],
            'endTime' => $session['endTime'],
            'groupCount' => count($session['groupIds']),
        ], $proposal);
        $capacityResult = new RosterValidationResult($planId, $context['revision']);
        // Published companions are already included by validateForDate; concept companions are binding too.
        if (($companion['status'] ?? null) === 'concept') $occupancy = [...$occupancy, ...$companion['occupancy']];
        $this->capacity->validateForDate($planId, $context['visitDate'], $occupancy, $capacityResult);
        if (($lessonPreferences['moduleOrder'][0] ?? null) === 'Voedsel-Innovatie' && !empty($companion['occupancy'])) {
            $viTimes = array_column(array_filter($proposal, static fn(array $s): bool => $s['moduleKey'] === 'Voedsel-Innovatie'), 'startTime');
            if ($viTimes !== [] && min($viTimes) > $rounds[0]['startTime']) $warnings[] = ['code' => 'VI_LATER_FOR_PAIRED_SCHOOL', 'message' => 'Voedsel Innovatie begint later om aan te sluiten op de gekoppelde school. Dit wijkt af van de voorkeur voor een vroege start.'];
        }
        $jointDetails = $companion === null ? [] : (new RosterPairedLessonSearch($this->config))->conflicts($proposal, $companion['occupancy']);
        foreach ($capacityResult->errors as $error) {
            $details = array_values(array_filter($jointDetails, static fn(array $issue): bool => $issue['moduleKey'] === ($error['moduleKey'] ?? null)));
            if (in_array($error['code'], ['MODULE_CAPACITY', 'FOOD_SCHOOL_OVERLAP'], true) && $details !== []) {
                $hardIssues = [...$hardIssues, ...$details];
                continue;
            }
            $hardIssues[] = [...$error,
                'moduleKey' => $error['moduleKey'] ?? null,
                'moduleLabel' => BookingProgramConfig::MODULE_LABELS[$error['moduleKey'] ?? ''] ?? null,
                'startTime' => null, 'endTime' => null, 'groupLabels' => [],
                'requiredStaff' => null, 'assignedStaff' => null, 'eligibleStaffNames' => [],
            ];
        }
        $staffConflicts = [];
        if (($companion !== null || $staffTasks) && $staffingMode === 'with_staff') {
            $ownStaff = [];
            foreach ($proposal as $i => $session) {
                $ids = $session['assignedStaffIds'];
                if ($session['moduleKey'] === 'Voedsel-Innovatie' && $cookStaffId !== null) $ids[] = $cookStaffId;
                $ownStaff[] = [...$this->proposalOccupancy($planId, [$session])[0], 'sessionId'=>$i+1, 'groupIds'=>$session['groupIds'], 'staffIds'=>array_values(array_unique($ids))];
            }
            $staffConflicts = RosterStaffTasks::conflicts($staffTasks, $ownStaff);
            $day = $companion === null ? ['errors' => []] : (new RosterDayRules($this->config))->validate([
                ['planId'=>$planId,'pairId'=>$companion['pairId'],'revision'=>$context['revision'],'visitDate'=>$context['visitDate'],'schoolName'=>'Deze school','cookStaffId'=>$cookStaffId,'occupancy'=>$ownStaff],
                ['planId'=>$companion['planId'],'pairId'=>$companion['pairId'],'revision'=>$companion['revision'],'visitDate'=>$context['visitDate'],'schoolName'=>'Gekoppelde school','cookStaffId'=>$companion['cookStaffId'],'occupancy'=>$companion['occupancy']],
            ]);
            foreach ($day['errors'] as $issue) if (str_starts_with($issue['code'], 'STAFF_')) {
                $name = isset($issue['staffId']) ? ($this->staff?->memberById($issue['staffId'])['name'] ?? 'Medewerker') : 'Voedsel Innovatie';
                $staffConflicts[] = [...$issue, 'message'=>$name.': '.$issue['message'], 'moduleKey'=>null,'moduleLabel'=>'Gezamenlijke personeelscontrole',
                    'startTime'=>$issue['startTime']??null,'endTime'=>$issue['endTime']??null,'groupLabels'=>[],'requiredStaff'=>null,'assignedStaff'=>null,'eligibleStaffNames'=>[]];
            }
            $hardIssues = [...$hardIssues, ...$staffConflicts];
        }
        $lessonConflicts = $companion === null ? [] : array_values(array_filter($hardIssues, static fn(array $issue): bool => in_array($issue['code'], ['MODULE_CAPACITY','FOOD_SCHOOL_OVERLAP','GENERATION_NO_VALID_LESSON_SCHEDULE'], true)));
        $lessonConflictSignature = $lessonConflicts === [] ? null : hash('sha256', json_encode([
            'planId'=>$planId, 'revision'=>$context['revision'], 'companion'=>$companion,
            'sessions'=>$proposal, 'conflicts'=>$lessonConflicts,
        ], JSON_THROW_ON_ERROR));
        foreach ($proposal as $session) if (($session['schoolFallback'] ?? false) && $this->config->requiresGeoFortForFinal($session['moduleKey'], $context['programVersion'] ?? null)) {
            $issue = ['code' => 'FOUR_MODULE_KE_SUPERVISION_REQUIRED', 'message' => RosterPlanningConfig::FOUR_MODULE_KE_MESSAGE,
                'moduleKey' => $session['moduleKey'], 'moduleLabel' => $session['moduleLabel'], 'startTime' => $session['startTime'], 'endTime' => $session['endTime'],
                'groupLabels' => $session['groupLabels'], 'requiredStaff' => 1, 'assignedStaff' => 0, 'eligibleStaffNames' => []];
            if ($staffingMode === 'lesson_only') $warnings[] = $issue; else $hardIssues[] = $issue;
        }
        $canFinalize = $hardIssues === [] && $staffingMode !== 'lesson_only';
        if ($lessonPreferences !== null) {
            $earlyKey = $lessonPreferences['moduleOrder'][0] ?? null;
            if ($earlyKey !== null) {
                $actual = $this->lessonResourceScore($proposal, $rounds, [$earlyKey])[0];
                $capacity = $this->config->normalMaxParallel($earlyKey);
                $earliest = array_sum(array_map(static fn(int $i): int => intdiv($i, $capacity), range(0, count($groups) - 1)));
                if ($actual > $earliest && !in_array('VI_LATER_FOR_PAIRED_SCHOOL', array_column($warnings, 'code'), true)) $warnings[] = [
                    'code' => 'EARLY_MODULE_PREFERENCE_LIMITED',
                    'message' => $this->config->moduleOption($earlyKey)['label'] . ' kan in dit voorstel niet voor alle groepen zo vroeg mogelijk starten. De overige lessen en de gedeelde capaciteit blijven leidend.',
                ];
            }

        }
        $canApply = $staffConflicts === [];

        $hasVi = count(array_filter(
            $proposal,
            static fn (array $session): bool => $session['moduleKey'] === 'Voedsel-Innovatie',
        )) > 0;

        $cookOpen = $cookMissing;

        $staffing = array_merge(
            $this->staffingSummary($proposal, $rounds),
            [
                'mode' => $staffingMode,
                'preferGeoFortKe' => $preferGeoFortKe,
                'plannerModulePreferences' => $plannerModulePreferences,
                'selectedStaffCount' => (int) $optimized['selectedStaffCount'],
                'selectedPeopleCount' => count(array_unique(array_filter([
                    ...$staffIds,
                    $cookStaffId,
                ], static fn (mixed $value): bool => is_int($value) && $value > 0))),
                'unfilledRequiredAssignments' => (int) $optimized['unfilledRequiredAssignments'],
                'cookRequired' => $hasVi,
                'cookSelected' => $cookStaffId !== null,
                'cook' => $optimized['cook'],
                'targetWorkMinutes' => (int) $optimized['targetWorkMinutes'],
                'staff' => $optimized['staff'],
                'assignmentStatus' => $staffingMode === 'lesson_only'
                    ? 'lesson_only'
                    : ($canFinalize ? 'complete' : 'incomplete'),
                'message' => $staffingMode === 'lesson_only'
                    ? 'Alleen het lesrooster wordt gegenereerd. Voeg daarna docenten toe via Docenten toevoegen aan dit lesrooster.'
                    : ($canFinalize
                        ? 'Het personeelsvoorstel is berekend. Controleer na opslaan het actuele rooster op het tabblad Controle.'
                        : 'Dit concept kan worden opgeslagen. Los de aandachtspunten op voordat het rooster definitief wordt gemaakt.'),
            ],
        );

        return [
            'planId' => $planId,
            'revision' => $context['revision'],
            'companion' => $companion,
            'lessonPreferences' => $lessonPreferences,
            'existingSessionCount' => count($this->sessions->findByPlanId($planId)),
            'rounds' => $rounds,
            'sessions' => $proposal,
            'warnings' => $warnings,
            'hardIssues' => $hardIssues,
            'lessonConflictSignature' => $lessonConflictSignature,
            'canApply' => $canApply,
            'canFinalize' => $canFinalize,
            'diagnostics' => [
                'compressionLevel' => $selectedCompressionLevel,
                'candidateCount' => $candidateCount,
            ],
            'staffing' => $staffing,
            'templateNote' => $this->templates->note($context['program'], count($context['modules'])),
        ];
    }

    /**
     * Backwards-compatible argument order: actingAdminId blijft argument 5.
     * @param list<array{label?:mixed,startTime?:mixed,endTime?:mixed}> $rounds
     * @param list<int> $staffIds
     * @param list<array{staffId:int,moduleKeys:list<string>}> $plannerModulePreferences
     * @return array{revision:int,sessionCount:int,unfilledRequiredAssignments:int}
     */
    public function apply(
        int $planId,
        int $expectedRevision,
        array $rounds,
        bool $replaceExisting,
        int $actingAdminId,
        array $staffIds = [],
        string $staffingMode = 'with_staff',
        bool $preferGeoFortKe = true,
        ?int $cookStaffId = null,
        array $plannerModulePreferences = [],
        ?int $expectedCatalogRevision = null,
        ?string $acceptedLessonConflictSignature = null,
        ?array $lessonPreferences = null,
        bool $useExistingLessons = false,
        ?string $expectedStaffingSignature = null,
        bool $optimizeExistingLessons = false,
    ): array {
        $proposal = $this->preview(
            $planId,
            $rounds,
            $staffIds,
            $staffingMode,
            $preferGeoFortKe,
            $cookStaffId,
            $plannerModulePreferences,
            $lessonPreferences,
            $useExistingLessons,
            $optimizeExistingLessons,
        );

        if ($optimizeExistingLessons && $expectedStaffingSignature === null) {
            throw new RosterPlanException('STAFFING_PREVIEW_REQUIRED', 422, 'Bekijk en bevestig eerst de verschuivingen in het voorstel.');
        }
        if ($useExistingLessons && $expectedStaffingSignature !== null && !hash_equals($proposal['staffingSignature'], $expectedStaffingSignature)) {
            throw new RosterPlanException('STAFFING_PREVIEW_CHANGED', 409, 'De bezetting of lesindeling is gewijzigd. Bekijk eerst een nieuw docentenvoorstel.');
        }
        if ($proposal['lessonConflictSignature'] !== null && ($acceptedLessonConflictSignature === null || !hash_equals($proposal['lessonConflictSignature'], $acceptedLessonConflictSignature))) {
            throw new RosterPlanException('LESSON_CONFLICT_ACCEPTANCE_REQUIRED', 422, 'Bekijk het actuele voorstel en bevestig expliciet dat je de lesconflicten voorlopig als concept accepteert.');
        }
        if (!$proposal['canApply']) throw new RosterPlanException('PAIRED_STAFF_CONFLICT', 422, 'Het voorstel bevat een personeelsconflict met de gekoppelde school. Kies een beschikbare medewerker en bereken opnieuw.');
        if (($proposal['staffing']['cookRequired'] ?? false) !== true) {
            $cookStaffId = null;
        }
        $preferGeoFortKe = (bool) ($proposal['staffing']['preferGeoFortKe'] ?? false);
        // Ook een onvolledig rooster mag als concept worden opgeslagen.
        // Finaliseren gebruikt uitsluitend RosterValidationService op opnieuw gelezen opgeslagen data.

        try {
            if (!$this->pdo->beginTransaction()) {
                throw new RuntimeException('Generatietransactie kon niet worden gestart.');
            }

            $catalogRevision = $this->staff !== null || (new RosterValidationSqlRepository($this->pdo))->pairForPlan($planId) !== null
                ? RosterStaffCatalogGuard::lock($this->pdo) : 0;
            if ($this->staff !== null) {
                RosterStaffCatalogGuard::expect($catalogRevision, $expectedCatalogRevision ?? $proposal['catalogRevision']);
                RosterStaffCatalogGuard::expect($catalogRevision, $proposal['catalogRevision']);
            }

            if ($this->companion($planId) !== $proposal['companion']) {
                throw new RosterPlanException('PAIRED_ROSTER_CHANGED', 409, 'De gekoppelde school is gewijzigd. Maak een nieuw voorstel voordat je opslaat.');
            }
            $plan = $this->plans->lockPlan($planId);
            if ($plan === null) {
                throw new RosterPlanException('PLAN_NOT_FOUND', 404, 'Het roosterplan bestaat niet.');
            }
            if ($plan['status'] !== 'concept') {
                throw new RosterPlanException('PLAN_NOT_EDITABLE', 409, 'Alleen een conceptrooster kan automatisch worden ingevuld.');
            }
            if ($plan['revision'] !== $expectedRevision) {
                throw new RosterPlanException(
                    'ROSTER_REVISION_CONFLICT',
                    409,
                    'Het rooster is ondertussen gewijzigd. Maak eerst een nieuw voorstel.',
                );
            }

            if ($useExistingLessons) {
                // Recheck fixed occupancy while holding the same lock as all staff mutations.
                $lockedProposal = $this->calculatePreview($planId, $rounds, $staffIds, $staffingMode, $preferGeoFortKe, $cookStaffId, $plannerModulePreferences, $lessonPreferences, true, $optimizeExistingLessons);
                if (!hash_equals($proposal['staffingSignature'], $lockedProposal['staffingSignature'])) {
                    throw new RosterPlanException('STAFFING_PREVIEW_CHANGED', 409, 'De bezetting is ondertussen gewijzigd. Bekijk eerst een nieuw docentenvoorstel.');
                }
            }
            $existingCount = count($this->sessions->findByPlanId($planId));
            if ($existingCount > 0 && !$replaceExisting) {
                throw new RosterPlanException(
                    'EXISTING_SESSIONS_REQUIRE_REPLACE',
                    409,
                    'Dit rooster bevat al sessies. Bevestig expliciet dat het voorstel deze sessies mag vervangen.',
                );
            }

            $mode = (string) $proposal['staffing']['mode'];
            $selection = $mode === 'with_staff' ? $staffIds : [];
            if ($mode === 'with_staff' && $cookStaffId !== null) {
                $selection[] = $cookStaffId;
            }

            $this->staff?->replacePlanSelection($planId, $selection);
            $this->staff?->savePlanSettings(
                $planId,
                $mode,
                $preferGeoFortKe,
                $mode === 'with_staff' ? $cookStaffId : null,
            );
            $this->staff?->replacePlanModulePreferences(
                $planId,
                $mode === 'with_staff'
                    ? ($proposal['staffing']['plannerModulePreferences'] ?? [])
                    : [],
            );

            $preferencesRepository = new RosterLessonPreferencesSqlRepository($this->pdo);
            if ($proposal['lessonPreferences'] !== null) {
                $preferencesRepository->save($planId, $proposal['lessonPreferences']);
            }

            if ($useExistingLessons) {
                (new \GeoFort\Services\Sql\RosterSessionCookSqlRepository($this->pdo))->clearForPlan($planId);
            } else {
                $this->sessions->deleteByPlanId($planId);
            }

            foreach ($proposal['sessions'] as $session) {
                if ($useExistingLessons) {
                    if ($optimizeExistingLessons && in_array($session['existingSessionId'], array_column($proposal['optimization']['changes'], 'sessionId'), true)) {
                        $this->sessions->updateActivity(
                            $session['existingSessionId'], $planId, $session['moduleKey'],
                            $session['startTime'], $session['endTime'], $session['location'], $actingAdminId,
                        );
                    }
                    RosterExistingLessonStaffing::saveAssignments($session, $this->sessions, $this->staff);
                    continue;
                }
                $sessionId = $this->sessions->insertActivity(
                    $planId,
                    (string) $session['moduleKey'],
                    (string) $session['startTime'],
                    (string) $session['endTime'],
                    is_string($session['location'] ?? null) ? $session['location'] : null,
                    $actingAdminId,
                );
                $this->sessions->replaceGroups($sessionId, array_map('intval', $session['groupIds']));
                $this->staff?->replaceSessionAssignments(
                    $sessionId,
                    $mode === 'with_staff'
                        ? array_map('intval', $session['assignedStaffIds'] ?? [])
                        : [],
                    'auto',
                );
                if (($session['programVersion'] ?? null) === \GeoFort\Booking\FourModuleProgram::VERSION) {
                    $byGroup = [];
                    foreach (array_values($session['groupIds']) as $position => $groupId) {
                        $guide = $mode === 'with_staff' ? ($session['assignedStaffIds'][$position] ?? ($session['minimumGeoFortStaff'] <= 1 ? ($session['assignedStaffIds'][0] ?? null) : null)) : null;
                        $this->sessions->setGroupSupervision($sessionId, (int) $groupId, $guide === null ? (($session['schoolFallback'] ?? false) ? 'school' : 'open') : 'staff');
                        $byGroup[$groupId] = $guide === null ? [] : [(int) $guide];
                    }
                    $this->staff?->replaceSessionGroupAssignments($sessionId, $byGroup, 'auto');
                } elseif ($session['schoolSupervisionAllowed']) {
                    $staffIdsForSession = $mode === 'with_staff' ? array_map('intval', $session['assignedStaffIds'] ?? []) : [];
                    $kind = $staffIdsForSession !== [] ? 'staff' : (($session['schoolFallback'] ?? false) ? 'school' : 'open');
                    $byGroup = [];
                    foreach (array_map('intval', $session['groupIds']) as $groupId) {
                        $this->sessions->setGroupSupervision($sessionId, $groupId, $kind);
                        $byGroup[$groupId] = $staffIdsForSession;
                    }
                    $this->staff?->replaceSessionGroupAssignments($sessionId, $byGroup, 'auto');
                }
            }

            RosterStaffTasks::assertForPlan($this->pdo, $planId);
            $revision = $this->plans->advanceRevision($planId, $actingAdminId);

            RosterPairGuard::staff($this->pdo, $planId);
            if (!$this->pdo->commit()) {
                throw new RuntimeException('Generatietransactie kon niet worden vastgelegd.');
            }

            return [
                'revision' => $revision,
                'sessionCount' => count($proposal['sessions']),
                'unfilledRequiredAssignments' => (int) $proposal['staffing']['unfilledRequiredAssignments'],
            ];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                try {
                    $this->pdo->rollBack();
                } catch (Throwable) {
                }
            }

            if ($exception instanceof RosterPlanException) {
                throw $exception;
            }

            throw new RuntimeException('Automatisch rooster kon niet worden toegepast.', 0, $exception);
        }
    }

    /** @return array{booking:\GeoFort\Booking\Stored\StoredBooking,groups:list<array<string,mixed>>,revision:int} */
    private function context(int $planId): array
    {
        $plan = $this->plans->findById($planId);
        if ($plan === null) {
            throw new RosterPlanException('PLAN_NOT_FOUND', 404, 'Het roosterplan bestaat niet.');
        }

        $bookingId = is_numeric($plan['booking_id'] ?? null)
            ? (int) $plan['booking_id']
            : null;
        $planningMode = is_string($plan['planning_mode'] ?? null)
            ? (string) $plan['planning_mode']
            : ($bookingId === null ? 'custom' : 'booking_locked');

        if ($planningMode === 'custom') {
            $manualContext = $this->plans->manualContextForPlan($planId);
            if ($manualContext === null) {
                throw new RosterPlanException(
                    'MANUAL_CONTEXT_NOT_FOUND',
                    409,
                    'De maatwerkbasis van dit rooster ontbreekt.',
                );
            }

            $program = $this->contextString($manualContext['program_key'] ?? null);
            if ($program === null) {
                throw new RosterPlanException(
                    'MANUAL_CONTEXT_INVALID',
                    409,
                    'Het programma ontbreekt in de maatwerkbasis.',
                );
            }

            $moduleKeys = $this->decodeContextModuleKeys(
                $manualContext['module_keys_json'] ?? null,
            );
            if ($moduleKeys === []) {
                throw new RosterPlanException(
                    'MANUAL_PROGRAM_REQUIRED',
                    409,
                    'Sla eerst het maatwerkprogramma op voordat je een voorstel genereert.',
                );
            }

            return [
                'planningMode' => 'custom',
                'programVersion' => $manualContext['program_version'] ?? null,
                'visitDate' => (string) $plan['visit_date'],
                'program' => $program,
                'modules' => array_map(
                    fn (string $moduleKey): array => $this->config->moduleOption($moduleKey, $manualContext['program_version'] ?? null),
                    $moduleKeys,
                ),
                'groups' => is_array($plan['groups'] ?? null)
                    ? array_values($plan['groups'])
                    : [],
                'revision' => (int) $plan['revision'],
            ];
        }

        if ($planningMode !== 'booking_locked' || $bookingId === null) {
            throw new RosterPlanException(
                'INVALID_PLANNING_MODE',
                409,
                'Het rooster heeft geen geldige planningsautoriteit.',
            );
        }

        $booking = $this->bookings->findById($bookingId);
        if ($booking === null) {
            throw new RosterPlanException('BOOKING_NOT_FOUND', 404, 'De gekoppelde aanvraag bestaat niet.');
        }

        return [
            'planningMode' => 'booking_locked',
            'programVersion' => $booking->programVersion,
            'visitDate' => (string) $plan['visit_date'],
            'program' => $booking->program,
            'modules' => $this->config->moduleOptions(
                $booking->schoolSector,
                $booking->program,
                $booking->choiceModuleKey,
                $booking->programVersion,
            ),
            'groups' => is_array($plan['groups'] ?? null)
                ? array_values($plan['groups'])
                : [],
            'revision' => (int) $plan['revision'],
        ];
    }

    /** @return list<string> */
    private function decodeContextModuleKeys(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $keys = [];
        foreach ($value as $moduleKey) {
            if (!is_string($moduleKey) || trim($moduleKey) === '') {
                continue;
            }

            $moduleKey = trim($moduleKey);
            if (!in_array($moduleKey, $keys, true)) {
                $keys[] = $moduleKey;
            }
        }

        return $keys;
    }

    private function contextString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private function normalizeStaffingMode(string $mode): string
    {
        if (!in_array($mode, ['lesson_only', 'with_staff'], true)) {
            throw new RosterPlanException('INVALID_STAFFING_MODE', 422, 'Onbekende roosterpersoneelsmodus.');
        }

        return $mode;
    }

    /** @param list<int> $staffIds */
    private function validateStaffSelection(array $staffIds, ?int $cookStaffId, string $mode, array $modules): void
    {
        if ($mode === 'lesson_only' || $this->staff === null) {
            return;
        }

        foreach (array_values(array_unique(array_map('intval', $staffIds))) as $staffId) {
            $member = $this->staff->memberById($staffId);
            if ($member === null || !$member['isActive'] || !$member['canGuide']
                || array_intersect(array_column($modules, 'key'), RosterPlanningConfig::qualifiedModuleKeys(array_column($member['preferences'], 'moduleKey'))) === []) {
                throw new RosterPlanException(
                    'INVALID_GUIDE_SELECTION',
                    422,
                    'Een geselecteerde medewerker is niet actief of heeft geen vaardigheid voor de gekozen modules.',
                );
            }
        }

        if ($cookStaffId !== null) {
            $cook = $this->staff->memberById($cookStaffId);
            if ($cook === null || !$cook['isActive'] || !$cook['canCook']) {
                throw new RosterPlanException(
                    'INVALID_COOK_SELECTION',
                    422,
                    'De geselecteerde kok is niet beschikbaar voor de kokrol.',
                );
            }
        }
    }

    /**
     * @param list<array{staffId:mixed,moduleKeys:mixed}> $preferences
     * @param list<int> $staffIds
     * @param list<array<string,mixed>> $modules
     * @return list<array{staffId:int,moduleKeys:list<string>}>
     */
    private function normalizePlannerModulePreferences(
        array $preferences,
        array $staffIds,
        array $modules,
        string $staffingMode,
    ): array {
        if ($staffingMode === 'lesson_only' || $preferences === []) {
            return [];
        }

        if ($this->staff === null) {
            throw new RosterPlanException(
                'PLANNER_PREFERENCES_UNAVAILABLE',
                422,
                'Dagvoorkeuren voor begeleiders zijn momenteel niet beschikbaar.',
            );
        }

        $selected = array_fill_keys(array_map('intval', $staffIds), true);
        $programModules = array_fill_keys(
            array_map('strval', array_column($modules, 'key')),
            true,
        );
        $members = [];
        foreach ($this->staff->membersByIds($staffIds) as $member) {
            $members[(int) $member['id']] = $member;
        }

        $normalized = [];
        $seenStaff = [];

        foreach ($preferences as $entry) {
            if (!is_array($entry)) {
                throw new RosterPlanException(
                    'INVALID_PLANNER_MODULE_PREFERENCE',
                    422,
                    'Ongeldige dagvoorkeur voor een begeleider.',
                );
            }

            $staffId = $entry['staffId'] ?? null;
            $moduleKeys = $entry['moduleKeys'] ?? null;

            if (
                !is_int($staffId)
                || $staffId <= 0
                || !isset($selected[$staffId])
                || isset($seenStaff[$staffId])
                || !is_array($moduleKeys)
                || count($moduleKeys) > RosterPlanningConfig::MAX_MODULES_PER_STAFF
            ) {
                throw new RosterPlanException(
                    'INVALID_PLANNER_MODULE_PREFERENCE',
                    422,
                    'Dagvoorkeuren moeten bij een geselecteerde begeleider horen en maximaal drie modules bevatten.',
                );
            }

            $member = $members[$staffId] ?? null;
            if (!is_array($member)) {
                throw new RosterPlanException(
                    'INVALID_PLANNER_MODULE_PREFERENCE',
                    422,
                    'De gekozen begeleider bestaat niet in het personeelsbestand.',
                );
            }

            $eligible = array_fill_keys(
                array_map('strval', RosterPlanningConfig::qualifiedModuleKeys(array_column($member['preferences'], 'moduleKey'))),
                true,
            );
            $keys = [];

            foreach ($moduleKeys as $moduleKey) {
                if (
                    !is_string($moduleKey)
                    || trim($moduleKey) === ''
                    || !isset($programModules[$moduleKey])
                    || !isset($eligible[$moduleKey])
                ) {
                    throw new RosterPlanException(
                        'INVALID_PLANNER_MODULE_PREFERENCE',
                        422,
                        'Een dagvoorkeur bevat een module die deze begeleider vandaag niet kan geven.',
                    );
                }

                if (!in_array($moduleKey, $keys, true)) {
                    $keys[] = $moduleKey;
                }
            }

            if (count($keys) > 3) {
                throw new RosterPlanException(
                    'INVALID_PLANNER_MODULE_PREFERENCE',
                    422,
                    'Per begeleider zijn maximaal drie dagvoorkeuren toegestaan.',
                );
            }

            $seenStaff[$staffId] = true;
            if ($keys !== []) {
                $normalized[] = [
                    'staffId' => $staffId,
                    'moduleKeys' => $keys,
                ];
            }
        }

        return $normalized;
    }

    /**
     * @param list<array{label?:mixed,startTime?:mixed,endTime?:mixed}> $rounds
     * @return list<array{label:string,startTime:string,endTime:string}>
     */
    private function validateRounds(string $program, array $rounds, int $moduleCount): array
    {
        if (count($rounds) !== $moduleCount || $moduleCount < 1) {
            throw new RosterPlanException(
                'INVALID_ROUND_COUNT',
                422,
                "Verwacht {$moduleCount} rondes voor dit programma.",
            );
        }

        $programConfig = BookingProgramConfig::PROGRAMS[$program] ?? null;
        if (!is_array($programConfig)) {
            throw new RosterPlanException('PROGRAM_NOT_SUPPORTED', 422, 'Onbekend programma.');
        }

        $programStart = (string) $programConfig['beginTijd'];
        $programEnd = (string) $programConfig['eindTijd'];
        $normalized = [];
        $previousEnd = null;

        foreach (array_values($rounds) as $index => $round) {
            if (!is_array($round)) {
                throw new RosterPlanException('INVALID_ROUND', 422, 'Ongeldige ronde-invoer.');
            }

            $start = $this->time($round['startTime'] ?? null);
            $end = $this->time($round['endTime'] ?? null);
            $label = is_string($round['label'] ?? null) && trim($round['label']) !== ''
                ? trim($round['label'])
                : 'Ronde ' . ($index + 1);

            if ($this->minutes($end) <= $this->minutes($start)) {
                throw new RosterPlanException('INVALID_ROUND_TIME', 422, "{$label}: eindtijd moet na starttijd liggen.");
            }
            if (
                $this->minutes($start) < $this->minutes($programStart)
                || $this->minutes($end) > $this->minutes($programEnd)
            ) {
                throw new RosterPlanException(
                    'ROUND_OUTSIDE_PROGRAM',
                    422,
                    "{$label} moet tussen {$programStart} en {$programEnd} vallen.",
                );
            }
            if ($previousEnd !== null && $this->minutes($start) < $this->minutes($previousEnd)) {
                throw new RosterPlanException('ROUND_OVERLAP', 422, 'Rondes mogen elkaar niet overlappen.');
            }

            $normalized[] = [
                'label' => $label,
                'startTime' => $start,
                'endTime' => $end,
            ];
            $previousEnd = $end;
        }

        return $normalized;
    }

    /**
     * Bouw meerdere geldige lesrooster-kandidaten.
     *
     * Huidige 5-modulepolicy:
     * - Voedsel Innovatie gaat zo vroeg mogelijk;
     * - per VI-sessie maximaal twee opeenvolgende groepen;
     * - groep 1+2, 3+4, 5+6, ... delen dezelfde VI-sessie;
     * - overige modules blijven afzonderlijke sessies;
     * - parallelgrenzen tellen groepen per module/tijdvak, niet sessierecords.
     *
     * @param list<array<string,mixed>> $groups
     * @param list<array{label:string,startTime:string,endTime:string}> $rounds
     * @param list<array<string,mixed>> $modules
     * @return list<list<array<string,mixed>>>
     */
    private function staffedLessonCandidates(array $groups, array $rounds, array $modules, int $compressionLevel, array $preferences): array
    {
        $releaseVi = ($preferences['allowLateVi'] ?? false) && in_array('Voedsel-Innovatie', array_column($modules, 'key'), true);
        $offsets = $releaseVi ? array_keys($rounds) : [0];
        $result = [];
        // Divide the existing search budget across VI starting rounds; the exception does not multiply runtime.
        $limit = max(1, intdiv(600, count($offsets)));
        foreach ($offsets as $offset) {
            $result = [...$result, ...$this->buildLessonProposalCandidates($groups, $rounds, $modules, $limit, $compressionLevel, $offset)];
        }
        return $result;
    }

    private function buildLessonProposalCandidates(
        array $groups,
        array $rounds,
        array $modules,
        int $limit,
        int $compressionLevel = 1,
        int $viOffset = 0,
        bool $standardOnly = false,
    ): array {
        if ($groups === [] || $rounds === [] || $modules === []) {
            return [];
        }

        $moduleByKey = [];
        foreach ($modules as $module) {
            $moduleByKey[(string) $module['key']] = $module;
            if ($standardOnly && count($groups) > count($rounds) * $this->config->normalMaxParallel((string) $module['key'])) {
                return [];
            }
        }

        $viKey = 'Voedsel-Innovatie';
        if (!isset($moduleByKey[$viKey])) {
            // Programmas zonder VI gebruiken dezelfde compressieregels als de
            // volledige generator. De lesvolgorde blijft cyclisch; alleen
            // groepen op dezelfde module en hetzelfde tijdvak worden waar
            // toegestaan samengevoegd.
            $proposal = [];

            foreach ($rounds as $roundIndex => $round) {
                $moduleGroups = [];

                foreach ($groups as $groupIndex => $group) {
                    $module = $modules[($groupIndex + $roundIndex) % count($modules)];
                    $moduleKey = (string) $module['key'];

                    $moduleGroups[$moduleKey] ??= [
                        'module' => $module,
                        'groups' => [],
                    ];
                    $moduleGroups[$moduleKey]['groups'][] = [
                        'id' => (int) $group['id'],
                        'label' => (string) $group['label'],
                    ];
                }

                foreach ($moduleGroups as $moduleKey => $bucket) {
                    $maximumGroups = $this->config->effectiveMaxGroupsForCompressionLevel(
                        (string) $moduleKey,
                        $compressionLevel,
                    );

                    foreach (array_chunk($bucket['groups'], $maximumGroups) as $chunk) {
                        $proposal[] = $this->proposalSession(
                            $bucket['module'],
                            $round,
                            array_map(
                                static fn (array $group): int => (int) $group['id'],
                                $chunk,
                            ),
                            array_map(
                                static fn (array $group): string => (string) $group['label'],
                                $chunk,
                            ),
                        );
                    }
                }
            }

            return [$proposal];
        }

        // In de huidige vijfmodulevariant zetten we maximaal Ã©Ã©n VI-paar per
        // tijdvak. Met vijf rondes ondersteunt dit maximaal tien groepen.
        if (count($groups) > count($rounds) * 2) {
            throw new RosterPlanException(
                'GENERATION_VI_CAPACITY',
                422,
                'Voor dit aantal groepen zijn te weinig tijdvakken beschikbaar om Voedsel Innovatie in tweetallen te plannen.',
            );
        }

        $otherModules = array_values(array_filter(
            $modules,
            static fn (array $module): bool => (string) $module['key'] !== $viKey,
        ));
        $permutations = $this->modulePermutations($otherModules);

        $assignment = array_fill(
            0,
            count($groups),
            array_fill(0, count($rounds), null),
        );

        // VI: 1+2 in ronde 1, 3+4 in ronde 2, enzovoort.
        foreach ($groups as $groupIndex => $_group) {
            $viRound = (intdiv($groupIndex, 2) + $viOffset) % count($rounds);
            $assignment[$groupIndex][$viRound] = $viKey;
        }

        $parallelCounts = [];
        $matrices = [];
        $this->collectLessonAssignmentMatrices(
            groupIndex: 0,
            groups: $groups,
            rounds: $rounds,
            otherModules: $otherModules,
            permutations: $permutations,
            assignment: $assignment,
            parallelCounts: $parallelCounts,
            matrices: $matrices,
            limit: max(1, $limit),
            compressionLevel: $compressionLevel,
            viOffset: $viOffset,
            standardOnly: $standardOnly,
        );

        $proposals = [];
        foreach ($matrices as $matrix) {
            $proposal = [];

            foreach ($rounds as $roundIndex => $round) {
                $viGroupIds = [];
                $viGroupLabels = [];

                foreach ($groups as $groupIndex => $group) {
                    if (($matrix[$groupIndex][$roundIndex] ?? null) === $viKey) {
                        $viGroupIds[] = (int) $group['id'];
                        $viGroupLabels[] = (string) $group['label'];
                    }
                }

                if ($viGroupIds !== []) {
                    $proposal[] = $this->proposalSession(
                        $moduleByKey[$viKey],
                        $round,
                        $viGroupIds,
                        $viGroupLabels,
                    );
                }

                $moduleGroups = [];

                foreach ($groups as $groupIndex => $group) {
                    $moduleKey = $matrix[$groupIndex][$roundIndex] ?? null;
                    if (!is_string($moduleKey) || $moduleKey === $viKey) {
                        continue;
                    }

                    $moduleGroups[$moduleKey] ??= [];
                    $moduleGroups[$moduleKey][] = [
                        'id' => (int) $group['id'],
                        'label' => (string) $group['label'],
                    ];
                }

                foreach ($moduleGroups as $moduleKey => $assignedGroups) {
                    $maximumGroups = $this->config->effectiveMaxGroupsForCompressionLevel(
                        (string) $moduleKey,
                        $compressionLevel,
                    );

                    foreach (array_chunk($assignedGroups, $maximumGroups) as $chunk) {
                        $proposal[] = $this->proposalSession(
                            $moduleByKey[(string) $moduleKey],
                            $round,
                            array_map(
                                static fn (array $group): int => (int) $group['id'],
                                $chunk,
                            ),
                            array_map(
                                static fn (array $group): string => (string) $group['label'],
                                $chunk,
                            ),
                        );
                    }
                }
            }

            $proposals[] = $proposal;
        }

        return $proposals;
    }

    /**
     * @param list<array<string,mixed>> $groups
     * @param list<array<string,string>> $rounds
     * @param list<array<string,mixed>> $otherModules
     * @param list<list<array<string,mixed>>> $permutations
     * @param array<int,array<int,string|null>> $assignment
     * @param array<int,array<string,int>> $parallelCounts
     * @param list<array<int,array<int,string|null>>> $matrices
     */
    private function collectLessonAssignmentMatrices(
        int $groupIndex,
        array $groups,
        array $rounds,
        array $otherModules,
        array $permutations,
        array &$assignment,
        array &$parallelCounts,
        array &$matrices,
        int $limit,
        int $compressionLevel,
        int $viOffset = 0,
        bool $standardOnly = false,
    ): void {
        if (count($matrices) >= $limit) {
            return;
        }

        if ($groupIndex >= count($groups)) {
            $matrices[] = $assignment;
            return;
        }

        $viRound = (intdiv($groupIndex, 2) + $viOffset) % count($rounds);
        $remainingRounds = array_values(array_filter(
            array_keys($rounds),
            static fn (int $roundIndex): bool => $roundIndex !== $viRound,
        ));

        foreach ($permutations as $permutation) {
            $valid = true;

            foreach ($remainingRounds as $position => $roundIndex) {
                $module = $permutation[$position] ?? null;
                if (!is_array($module)) {
                    $valid = false;
                    break;
                }

                $moduleKey = (string) $module['key'];
                $current = (int) ($parallelCounts[$roundIndex][$moduleKey] ?? 0);

                // HARD: maxParallel is modulecapaciteit in AANTAL GROEPEN,
                // niet in sessierecords.
                $groupCapacity = $standardOnly
                    ? $this->config->normalMaxParallel($moduleKey)
                    : $this->config->maxParallel($moduleKey);

                if ($current >= $groupCapacity) {
                    $valid = false;
                    break;
                }
            }

            if (!$valid) {
                continue;
            }

            foreach ($remainingRounds as $position => $roundIndex) {
                $moduleKey = (string) $permutation[$position]['key'];
                $assignment[$groupIndex][$roundIndex] = $moduleKey;
                $parallelCounts[$roundIndex][$moduleKey]
                    = (int) ($parallelCounts[$roundIndex][$moduleKey] ?? 0) + 1;
            }

            $this->collectLessonAssignmentMatrices(
                $groupIndex + 1,
                $groups,
                $rounds,
                $otherModules,
                $permutations,
                $assignment,
                $parallelCounts,
                $matrices,
                $limit,
                $compressionLevel,
                $viOffset,
                $standardOnly,
            );

            foreach ($remainingRounds as $position => $roundIndex) {
                $moduleKey = (string) $permutation[$position]['key'];
                $parallelCounts[$roundIndex][$moduleKey]--;
                $assignment[$groupIndex][$roundIndex] = null;
            }

            if (count($matrices) >= $limit) {
                return;
            }
        }
    }

    /**
     * Altijd een zichtbaar voorbeeld leveren wanneer de normale zoekruimte
     * geen structureel geldige kandidaat oplevert.
     *
     * @param list<array<string,mixed>> $groups
     * @param list<array<string,string>> $rounds
     * @param list<array<string,mixed>> $modules
     * @return list<array<string,mixed>>
     */
    private function buildEmergencyLessonProposal(
        array $groups,
        array $rounds,
        array $modules,
    ): array {
        $proposal = [];

        foreach ($groups as $groupIndex => $group) {
            foreach ($rounds as $roundIndex => $round) {
                $module = $modules[($groupIndex + $roundIndex) % count($modules)];

                $proposal[] = $this->proposalSession(
                    $module,
                    $round,
                    [(int) $group['id']],
                    [(string) $group['label']],
                );
            }
        }

        return $proposal;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<list<array<string,mixed>>>
     */
    private function modulePermutations(array $items): array
    {
        if (count($items) <= 1) {
            return [$items];
        }

        $result = [];

        foreach ($items as $index => $item) {
            $remaining = $items;
            array_splice($remaining, $index, 1);

            foreach ($this->modulePermutations(array_values($remaining)) as $tail) {
                $result[] = [$item, ...$tail];
            }
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $module
     * @param array{label:string,startTime:string,endTime:string} $round
     * @param list<int> $groupIds
     * @param list<string> $groupLabels
     * @return array<string,mixed>
     */
    private function proposalSession(
        array $module,
        array $round,
        array $groupIds,
        array $groupLabels,
    ): array {
        $moduleKey = (string) $module['key'];
        $programModuleCount = max(1, (int) ($module['programModuleCount'] ?? 5));
        $schoolSupervisionAllowed = $this->config->schoolSupervisionAllowedForModuleCount(
            $moduleKey,
            $programModuleCount,
            $module['programVersion'] ?? null,
        );

        return [
            'moduleKey' => $moduleKey,
            'moduleLabel' => (string) $module['label'],
            'programVersion' => $module['programVersion'] ?? null,
            'color' => (string) $module['color'],
            'startTime' => $round['startTime'],
            'endTime' => $round['endTime'],
            'roundLabel' => $round['label'],
            'location' => $module['defaultLocation'],
            'groupIds' => $groupIds,
            'groupLabels' => $groupLabels,
            'minimumGeoFortStaff' => $this->config->requiredGeoFortGuidesForSession(
                $moduleKey,
                count($groupIds),
                $schoolSupervisionAllowed,
                $module['programVersion'] ?? null,
            ),
            'schoolSupervisionAllowed' => $schoolSupervisionAllowed,
        ];
    }

    /** @param list<array<string,mixed>> $proposal @return array<string,int> */
    private function parallelCounts(array $proposal): array
    {
        $parallel = [];

        foreach ($proposal as $session) {
            $key = (string) $session['startTime'] . '|' . (string) $session['moduleKey'];
            $groupCount = max(1, count($session['groupIds'] ?? []));
            $parallel[$key] = ($parallel[$key] ?? 0) + $groupCount;
        }

        return $parallel;
    }

    /**
     * HARD preflight: iedere module die GeoFort-begeleiding vereist moet
     * door minstens Ã©Ã©n geselecteerde begeleider gegeven kunnen worden.
     *
     * @param list<array<string,mixed>> $modules
     * @param list<int> $staffIds
     */
    private function assertRequiredModuleSkillCoverage(array $modules, array $staffIds): void
    {
        if ($this->staff === null) {
            return;
        }

        $members = array_values(array_filter(
            $this->staff->membersByIds($staffIds),
            static fn (array $member): bool => $member['isActive'] && $member['canGuide'],
        ));

        foreach ($modules as $module) {
            $moduleKey = (string) $module['key'];
            if (($module['minimumGeoFortStaff'] ?? $this->config->minimumGeoFortStaff($moduleKey)) === 0) {
                continue;
            }

            $covered = count(array_filter(
                $members,
                static fn (array $member): bool => in_array(
                    $moduleKey,
                    RosterPlanningConfig::qualifiedModuleKeys(array_column($member['preferences'], 'moduleKey')),
                    true,
                ),
            )) > 0;

            if (!$covered) {
                $label = (string) ($module['label'] ?? $moduleKey);
                throw new RosterPlanException(
                    'STAFF_MODULE_COVERAGE_MISSING',
                    422,
                    "De geselecteerde medewerkers kunnen {$label} niet bemannen.",
                );
            }
        }
    }

    /**
     * Na harde bezetting: eerst KE/VS zoveel mogelijk door GeoFort,
     * daarna de bestaande soft kosten voor tussenuren, dagvoorkeuren,
     * werkverdeling en modulecontinuïteit.
     *
     * @param array<string,mixed> $optimized
     */
    private function staffedCandidateScore(
        array $optimized,
        array $proposal,
        array $rounds = [],
        array $moduleOrder = [],
    ): array {
        $staff = is_array($optimized['staff'] ?? null) ? $optimized['staff'] : [];

        $gapPenalty = 0;
        foreach ($staff as $member) {
            $gaps = (int) ($member['gaps'] ?? 0);
            if ($gaps <= 0) {
                continue;
            }

            // Tussenuren blijven ongewenst. Bij vrijwilligers zijn ze echter
            // nadrukkelijk toegestaan wanneer dit nodig is om het rooster rond
            // te krijgen; daarom is hun penalty duidelijk lager.
            $weight = ($member['employmentType'] ?? 'paid') === 'volunteer'
                ? 100_000
                : 1_000_000;
            $gapPenalty += $gaps * $weight;
        }

        $schoolFallbacks = count($optimized['schoolFallbackSessionIndexes'] ?? []);

        $minutes = array_map(
            static fn (array $member): int => (int) ($member['workMinutes'] ?? 0),
            $staff,
        );
        $spread = $minutes === [] ? 0 : max($minutes) - min($minutes);

        $preferencePenalty = 0;
        foreach ($staff as $member) {
            $average = $member['averagePreferenceRank'] ?? null;
            if (is_numeric($average)) {
                $preferencePenalty += (int) round(((float) $average) * 10);
            }
        }

        $plannerPreferencePenalty =
            (int) ($optimized['plannerPreferencePenalty'] ?? 0) * 15;

        $compressionPenalty = 0;

        foreach ($proposal as $session) {
            if (count($session['groupIds'] ?? []) < 2) {
                continue;
            }

            $priority = $this->config->sharedGuidePriority(
                (string) ($session['moduleKey'] ?? ''),
            );

            $compressionPenalty += match ($priority) {
                2 => 20_000,
                3 => 60_000,
                4 => 90_000,
                default => 0,
            };
        }

        $orderScore = array_slice($this->lessonResourceScore($proposal, $rounds, $moduleOrder), 0, count($moduleOrder));
        $score = [$schoolFallbacks, ...$orderScore, $gapPenalty
            + $plannerPreferencePenalty
            + $compressionPenalty
            + ($spread * 1_000)
            + $preferencePenalty];
        if (($optimized['newStaffUsedCount'] ?? null) !== null) array_unshift($score, (int)$optimized['newStaffUsedCount']);
        return $score;
    }

    /**
     * @param list<array<string,mixed>> $proposal
     * @param array<string,mixed> $optimized
     * @param list<int> $staffIds
     * @param array<string,mixed>|null $lessonStructureIssue
     * @return list<array<string,mixed>>
     */
    private function buildGenerationHardIssues(
        array $proposal,
        array $optimized,
        array $staffIds,
        bool $cookMissing,
        ?array $lessonStructureIssue,
    ): array {
        $issues = [];

        if ($lessonStructureIssue !== null) {
            $issues[] = $lessonStructureIssue;
        }

        if ($cookMissing) {
            $issues[] = [
                'code' => 'COOK_REQUIRED',
                'message' => 'Voedsel Innovatie vereist een kok. Kies een actieve medewerker met de bevoegdheid koken.',
                'moduleKey' => 'Voedsel-Innovatie',
                'moduleLabel' => 'Voedsel Innovatie',
                'startTime' => null,
                'endTime' => null,
                'groupLabels' => [],
                'requiredStaff' => 1,
                'assignedStaff' => 0,
                'eligibleStaffNames' => [],
            ];
        }

        $unfilledIndexes = array_values(array_unique(array_map(
            'intval',
            $optimized['unfilledRequiredSessionIndexes'] ?? [],
        )));

        foreach ($unfilledIndexes as $sessionIndex) {
            $session = $proposal[$sessionIndex] ?? null;
            if (!is_array($session)) {
                continue;
            }

            $moduleKey = (string) $session['moduleKey'];
            $eligibleNames = $this->eligibleStaffNamesForModule(
                $moduleKey,
                $staffIds,
            );
            $required = (int) ($session['minimumGeoFortStaff'] ?? 0);
            $assigned = count($optimized['assignments'][$sessionIndex] ?? []);
            $groupLabels = array_values(array_map(
                'strval',
                $session['groupLabels'] ?? [],
            ));

            $reason = $eligibleNames === []
                ? 'Geen geselecteerde medewerker kan deze module geven.'
                : 'De geschikte geselecteerde medewerkers zijn in dit tijdvak al nodig voor andere harde roosterrollen.';

            $issues[] = [
                'code' => 'REQUIRED_STAFF_UNFILLED',
                'message' => sprintf(
                    '%s %s-%s %s: nodig %d, ingevuld %d. %s',
                    (string) $session['moduleLabel'],
                    (string) $session['startTime'],
                    (string) $session['endTime'],
                    $groupLabels === [] ? '' : implode(' ', array_map(
                        static fn (string $label): string => '(' . $label . ')',
                        $groupLabels,
                    )),
                    $required,
                    $assigned,
                    $reason,
                ),
                'moduleKey' => $moduleKey,
                'moduleLabel' => (string) $session['moduleLabel'],
                'startTime' => (string) $session['startTime'],
                'endTime' => (string) $session['endTime'],
                'groupLabels' => $groupLabels,
                'requiredStaff' => $required,
                'assignedStaff' => $assigned,
                'eligibleStaffNames' => $eligibleNames,
            ];
        }

        return $issues;
    }

    /** @param list<int> $staffIds @return list<string> */
    private function eligibleStaffNamesForModule(
        string $moduleKey,
        array $staffIds,
    ): array {
        if ($this->staff === null || $staffIds === []) {
            return [];
        }

        $names = [];

        foreach ($this->staff->membersByIds($staffIds) as $member) {
            if (!$member['isActive'] || !$member['canGuide']) {
                continue;
            }

            if (!in_array(
                $moduleKey,
                RosterPlanningConfig::qualifiedModuleKeys(array_column($member['preferences'], 'moduleKey')),
                true,
            )) {
                continue;
            }

            $names[] = (string) $member['name'];
        }

        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /** @param list<array<string,mixed>> $modules @return list<array<string,mixed>> */
    private function generationModuleOrder(array $modules): array
    {
        usort($modules, static function (array $left, array $right): int {
            if (($left['key'] ?? null) === 'Voedsel-Innovatie') return -1;
            if (($right['key'] ?? null) === 'Voedsel-Innovatie') return 1;
            return 0;
        });

        return array_values($modules);
    }

    /** @param list<array<string,mixed>> $proposal @param list<array<string,string>> $rounds */
    private function staffingSummary(array $proposal, array $rounds): array
    {
        $minimumSimultaneous = 0;
        $preferredSimultaneous = 0;

        foreach ($rounds as $round) {
            $required = 0;
            $preferred = 0;

            foreach ($proposal as $session) {
                if ($session['startTime'] !== $round['startTime']) {
                    continue;
                }

                $minimum = (int) $session['minimumGeoFortStaff'];
                $required += $minimum;
                $preferred += $minimum;

                if (
                    $minimum === 0
                    && $this->config->schoolSupervisionAllowed((string) $session['moduleKey'])
                    && $session['schoolSupervisionAllowed']
                ) {
                    $preferred++;
                }
            }

            $minimumSimultaneous = max($minimumSimultaneous, $required);
            $preferredSimultaneous = max($preferredSimultaneous, $preferred);
        }

        return [
            'minimumSimultaneousGeoFortStaff' => $minimumSimultaneous,
            'preferredSimultaneousGeoFortStaff' => $preferredSimultaneous,
            'schoolSupervisionEligibleSessions' => count(array_filter(
                $proposal,
                static fn (array $session): bool => (bool) $session['schoolSupervisionAllowed'],
            )),
        ];
    }

    private function time(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', trim($value)) !== 1) {
            throw new RosterPlanException('INVALID_TIME', 422, 'Gebruik tijden in HH:MM.');
        }
        return trim($value);
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        return ($hour * 60) + $minute;
    }
}
