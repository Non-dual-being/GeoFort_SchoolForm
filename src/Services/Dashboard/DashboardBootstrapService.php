<?php
declare(strict_types=1);

namespace GeoFort\Services\Dashboard;

use GeoFort\Data\Dashboard\DashboardBootstrapData;
use GeoFort\Services\Auth\CsrfTokenService;
use GeoFort\Support\FlashStore;

final class DashboardBootstrapService
{
    public function __construct(
        private readonly CsrfTokenService $csrfTokenService,
        private readonly string $appEnvironment,
        private readonly int $sessionTimeoutSeconds = 1800,
    ) {}

    public function build(): DashboardBootstrapData
    {
        return new DashboardBootstrapData(
            userId: (int) $_SESSION['user_id'],
            userName: (string) $_SESSION['user_name'],
            userEmail: (string) $_SESSION['user_email'],
            userRole: (string) $_SESSION['user_role'],
            previousLoginAt: is_string($_SESSION['previous_login_at'] ?? null)
                ? $_SESSION['previous_login_at']
                : null,
            logoutCsrfToken: $this->csrfTokenService->getOrCreate('logout'),
            bookingStatusCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-status'),
            bookingAttendanceCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-attendance'),
            bookingCateringCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-catering'),
            bookingVisitDateCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-visit-date'),
            bookingProgramCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-program'),
            bookingProgramConfigurationCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-program-configuration'),
            rosterBookingRefreshCsrfToken: $this->csrfTokenService->getOrCreate('refresh-roster-booking'),
            rosterPlanCsrfToken: $this->csrfTokenService->getOrCreate('create-roster-plan'),
            rosterSessionCsrfToken: $this->csrfTokenService->getOrCreate('manage-roster-session'),
            rosterGenerationCsrfToken: $this->csrfTokenService->getOrCreate('generate-roster-plan'),
            rosterJointWorkspaceCsrfToken: $this->csrfTokenService->getOrCreate('roster-joint-workspace'),
            rosterSingleWorkspaceCsrfToken: $this->csrfTokenService->getOrCreate('roster-single-workspace'),
            rosterJointOptimizeCsrfToken: $this->csrfTokenService->getOrCreate('roster-joint-optimize'),
            rosterJointLifecycleCsrfToken: $this->csrfTokenService->getOrCreate('roster-joint-lifecycle'),
            rosterPairLinkCsrfToken: $this->csrfTokenService->getOrCreate('roster-pair-link'),
            rosterPairArchiveCsrfToken: $this->csrfTokenService->getOrCreate('roster-pair-archive'),
            rosterDayLessonsCsrfToken: $this->csrfTokenService->getOrCreate('apply-roster-day-lessons'),
            rosterFinalizeCsrfToken: $this->csrfTokenService->getOrCreate('finalize-roster-plan'),
            rosterReopenCsrfToken: $this->csrfTokenService->getOrCreate('reopen-roster-plan'),
            rosterDocumentCsrfToken: $this->csrfTokenService->getOrCreate('prepare-roster-document'),
            rosterStaffCreateCsrfToken: $this->csrfTokenService->getOrCreate('create-roster-staff'),
            rosterStaffUpdateCsrfToken: $this->csrfTokenService->getOrCreate('update-roster-staff'),
            rosterStaffImpactCsrfToken: $this->csrfTokenService->getOrCreate('preview-roster-staff-impact'),
            rosterStaffDeactivateCsrfToken: $this->csrfTokenService->getOrCreate('deactivate-roster-staff'),
            rosterStaffSelectionCsrfToken: $this->csrfTokenService->getOrCreate('update-roster-staff-selection'),
            rosterResetSessionsCsrfToken: $this->csrfTokenService->getOrCreate('reset-roster-sessions'),
            rosterStaffTaskCsrfToken: $this->csrfTokenService->getOrCreate('change-roster-staff-task'),
            bookingSchoolContactCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-school-contact'),
            bookingCjpCsrfToken: $this->csrfTokenService->getOrCreate('update-booking-cjp'),
            calendarDateManagementCsrfToken: $this->csrfTokenService->getOrCreate('manage-calendar-date'),
            legacyPriceAcceptanceCsrfToken: $this->csrfTokenService->getOrCreate('accept-legacy-booking-price'),
            capacityTargetCsrfToken: $this->csrfTokenService->getOrCreate('update-capacity-target'),
            flashMessages: $this->normalizeFlashMessages(FlashStore::pull('dashboard')),
            publicBookingUrl: '/',
            dashboardTitle: 'GeoFort Onderwijs Dashboard',
            appEnvironment: $this->appEnvironment,
            sessionTimeoutSeconds: $this->sessionTimeoutSeconds,
        );
    }

    /**
     * @param array<array-key, mixed> $messages
     * @return list<array{message: string, type: string, autoDismiss: bool}>
     */
    private function normalizeFlashMessages(array $messages): array
    {
        $normalized = [];

        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }

            $type = in_array($message['type'] ?? null, ['success', 'error', 'info'], true)
                ? (string) $message['type']
                : 'info';
            $text = $message['message'] ?? '';

            if (!is_string($text) || $text === '') {
                continue;
            }

            $normalized[] = [
                'message' => $text,
                'type' => $type,
                'autoDismiss' => $type === 'success',
            ];
        }

        return $normalized;
    }
}
