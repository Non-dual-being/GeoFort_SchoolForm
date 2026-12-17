<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;
use GeoFort\Database\Connector;
use GeoFort\Services\Http\Url\EnvironmentBaseUrlProvider;
use GeoFort\Services\Http\Redirect\HeaderRedirector;
use GeoFort\Security\AuthMiddleware;
use GeoFort\Security\SessionGuard;
use GeoFort\Services\Auth\CsrfTokenService;
use GeoFort\Services\Auth\LoginService;
use GeoFort\Services\Auth\LoginSecurityService;
use GeoFort\Services\Http\PrivatePageBootstrapper;
use GeoFort\Services\Sql\AdminUsersSqlService;
use GeoFort\Services\Sql\LoginAttemptsSqlService;
use GeoFort\Services\ViteService;
use GeoFort\Controllers\Dashboard\DashboardAppController;
use GeoFort\Services\Dashboard\DashboardBootstrapService;
use GeoFort\Services\Dashboard\Overview\DashboardOverviewService;
use GeoFort\Services\Dashboard\Roster\RosterPlanService;
use GeoFort\Services\Dashboard\Roster\RosterXlsxWriter;
use GeoFort\Services\Dashboard\Roster\RosterStaffConfigService;
use GeoFort\Services\Dashboard\Roster\RosterPlanningConfig;
use GeoFort\Services\Dashboard\Roster\RosterSessionService;
use GeoFort\Services\Dashboard\Roster\RosterAutoGenerator;
use GeoFort\Services\Dashboard\Roster\RosterGenerationTemplateProvider;
use GeoFort\Services\Dashboard\Roster\RosterStaffOptimizer;
use GeoFort\Services\Http\Api\Admin\DashboardRosterCreateAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterConvertToCustomAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterGenerationPreviewAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterGenerationApplyAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterSessionSaveAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterSessionDeleteAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterListAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterDetailAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterExcelExportAction;
use GeoFort\Services\Http\Api\Admin\DashboardRosterStaffListAction;
use GeoFort\Services\Http\Api\Admin\DashboardOverviewAction;
use GeoFort\Services\Sql\DashboardOverviewSqlRepository;
use GeoFort\Services\Dashboard\Booking\DashboardBookingFilterParser;
use GeoFort\Services\Dashboard\Booking\DashboardBookingDetailService;
use GeoFort\Services\Dashboard\Booking\DashboardBookingListService;
use GeoFort\Services\Http\Api\Admin\DashboardBookingDetailAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingListAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingCsvExportAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingExportMetadataAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingExportSummaryAction;
use GeoFort\Services\Http\Response\JsonResponse;
use GeoFort\Services\Sql\DashboardBookingSqlService;
use GeoFort\Services\Sql\DashboardBookingDetailSqlService;
use GeoFort\Services\Booking\Status\BookingStatusChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\DashboardBookingStatusUpdateAction;
use GeoFort\Services\Http\Api\Admin\BookingStatusUpdateResponseMapper;
use GeoFort\Services\Booking\Attendance\BookingAttendanceChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingAttendanceUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingAttendanceUpdateAction;
use GeoFort\Services\Booking\Catering\BookingCateringChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingCateringUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingCateringUpdateAction;
use GeoFort\Services\Booking\SchoolContact\BookingSchoolContactChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingSchoolContactUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingSchoolContactUpdateAction;
use GeoFort\Services\Booking\Cjp\BookingCjpChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingCjpUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingCjpUpdateAction;
use GeoFort\Services\Booking\VisitDate\BookingVisitDateChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingVisitDateUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingVisitDateUpdateAction;
use GeoFort\Services\Booking\Program\BookingProgramChangeServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingProgramUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingProgramUpdateAction;
use GeoFort\Services\Booking\ProgramConfiguration\BookingProgramConfigurationServiceFactory;
use GeoFort\Services\Http\Api\Admin\BookingProgramConfigurationUpdateResponseMapper;
use GeoFort\Services\Http\Api\Admin\DashboardBookingProgramConfigurationUpdateAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingVisitDateCalendarAction;
use GeoFort\Services\Dashboard\Booking\DashboardBookingVisitDateCalendarService;
use GeoFort\Services\Http\Api\Admin\DashboardCalendarAction;
use GeoFort\Services\Http\Api\Admin\DashboardCalendarOverviewAction;
use GeoFort\Services\Dashboard\Calendar\DashboardCalendarService;
use GeoFort\Services\Dashboard\Calendar\DashboardCalendarOverviewService;
use GeoFort\Services\Dashboard\Calendar\CalendarDateManagementService;
use GeoFort\Services\Dashboard\Calendar\CalendarDateManagementPreviewService;
use GeoFort\Services\Http\Api\Admin\DashboardCalendarDateManagementAction;
use GeoFort\Services\Http\Api\Admin\DashboardCalendarDateManagementPreviewAction;
use GeoFort\Services\Sql\BookingCalendarSqlService;
use GeoFort\Services\Sql\BookingDaySettingsSqlRepository;
use GeoFort\Services\Sql\DashboardCalendarSqlService;
use GeoFort\Services\Sql\DashboardCalendarOverviewSqlRepository;
use GeoFort\Services\Sql\DisabledDatesSqlService;
use GeoFort\Services\Sql\CalendarDateManagementSqlRepository;
use GeoFort\Booking\Validation\StoredBookingVisitDateValidator;
use GeoFort\Booking\Validation\BookingValidationCoordinator;
use GeoFort\Booking\Capacity\PolicyCapacityLimitProvider;
use GeoFort\Booking\Capacity\BookingCapacityValidator;
use GeoFort\Booking\Capacity\EffectiveDayCapacityResolver;
use GeoFort\Services\Booking\Data\StoredBookingMailDataFactory;
use GeoFort\Services\Booking\Presentation\EducationSelectionSummaryFactory;
use GeoFort\Services\Booking\Roster\BookingRosterResolver;
use GeoFort\Services\Booking\Roster\RosterAttachmentResolver;
use GeoFort\Services\Booking\Roster\RosterGroupCountResolver;
use GeoFort\Services\Mail\Attachments\PublicDocumentAttachmentResolver;
use GeoFort\Services\Mail\BookingStatusMailSender;
use GeoFort\Services\Mail\MailConfig;
use GeoFort\Services\Mail\PhpMailerMailer;
use GeoFort\Services\Mail\Templates\BookingRejectionMailTemplate;
use GeoFort\Services\Mail\Templates\BookingRequestMailTemplate;
use GeoFort\Services\Mail\Templates\MailContentBlocks;
use GeoFort\Services\Mail\Templates\MailLayout;
use GeoFort\Services\Mail\Templates\MailLinks;
use GeoFort\Services\Sql\RosterSqlService;
use GeoFort\Services\Sql\RosterPlanSqlRepository;
use GeoFort\Services\Sql\RosterStaffSqlRepository;
use GeoFort\Services\Sql\RosterSessionSqlRepository;
use GeoFort\Validation\Validator;
use GeoFort\Booking\Stored\StoredBookingAssembler;
use GeoFort\Services\Sql\StoredBookingSqlRepository;
use GeoFort\Services\Booking\Pricing\StoredBookingPricingInputFactory;
use GeoFort\Services\Booking\Pricing\BookingPriceCalculator;
use GeoFort\Services\Booking\Pricing\BookingPriceSnapshotServiceFactory;
use GeoFort\Services\Booking\Pricing\LegacyBookingPriceAcceptanceService;
use GeoFort\Services\Http\Api\Admin\DashboardLegacyBookingPriceAcceptanceAction;
use GeoFort\Services\Dashboard\Booking\Export\BookingCsvWriter;
use GeoFort\Services\Dashboard\Booking\Export\BookingExportCriteriaFactory;
use GeoFort\Services\Dashboard\Booking\Export\BookingExportRowFactory;
use GeoFort\Services\Dashboard\Booking\Export\BookingExportService;
use GeoFort\Services\Dashboard\Booking\Export\BookingExportSummaryService;
use GeoFort\Services\Dashboard\Booking\Export\SpreadsheetFormulaEscaper;
use GeoFort\Services\Sql\BookingExportSqlRepository;
use GeoFort\Services\Sql\BookingAnalyticsRepository;
use GeoFort\Services\Sql\CapacityTargetSqlRepository;
use GeoFort\Services\Dashboard\Booking\Analytics\BookingAnalyticsCriteriaFactory;
use GeoFort\Services\Dashboard\Booking\Analytics\BookingAnalyticsService;
use GeoFort\Services\Http\Api\Admin\DashboardBookingAnalyticsAction;
use GeoFort\Services\Http\Api\Admin\DashboardCapacityTargetUpdateAction;
use GeoFort\Services\Dashboard\Booking\Analytics\CapacityTargetManagementService;
use GeoFort\Services\Http\Api\Admin\DashboardBookingRevenueReportAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingRevenueListAction;
use GeoFort\Services\Http\Api\Admin\DashboardBookingRevenueCsvExportAction;
use GeoFort\Services\Dashboard\Booking\Revenue\BookingRevenueCsvWriter;
use GeoFort\Services\Dashboard\Booking\Revenue\BookingRevenueCriteriaFactory;
use GeoFort\Services\Dashboard\Booking\Revenue\BookingRevenueReportMapper;
use GeoFort\Services\Dashboard\Booking\Revenue\BookingRevenueReportService;
use GeoFort\Services\Sql\BookingRevenueReportSqlRepository;


error_reporting(E_ALL);
ini_set('log_errors', '1');
date_default_timezone_set('Europe/Amsterdam');

$defaultError = 'Kritische fout, neem voor support contact op met onderwijs@geofort.nl';
$container = [];

if (!defined('TEMPLATE_PATH')) {
    define('TEMPLATE_PATH', __DIR__ . '/templates');
}

if (!defined('PUBLIC_PATH')) {
    define('PUBLIC_PATH', __DIR__ . '/public');
}

try {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();

    $getEnvValue = static fn(string $key, ?string $default = null): string =>
        $_ENV[$key]
        ?? $_SERVER[$key]
        ?? (
            (false !== ($v = getenv($key)))
                ? (string) $v
                : (string) $default
        );

    $getEnvValueOrFail = static function (string $key) use ($getEnvValue): string {
        $value = $getEnvValue($key, null);

        if ($value === '') {
            throw new RuntimeException("$key missing in env");
        }

        return $value;
    };

    $parseEmailList = static function (string $value): array {
        $emails = [];

        foreach (explode(',', $value) as $email) {
            $email = trim($email);

            if ($email !== '') {
                $emails[] = $email;
            }
        }

        return $emails;
    };
    $getPositiveInt = static function (string $key, string $default) use ($getEnvValue): int {
        $value = $getEnvValue($key, $default);
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new RuntimeException("$key must be a positive integer");
        }
        return (int) $value;
    };
    /**
     * runtime zit in globale namespace and bootstrap has no namespace
     */

    $app_env = $getEnvValue('APP_ENV', 'production');
    $app_debug = filter_var(
        $getEnvValue('APP_DEBUG', 'false'),
        FILTER_VALIDATE_BOOLEAN
    );
    $app_cooldown = (int) $getEnvValue('APP_COOLDOWN', '60');

    $base_url = $getEnvValueOrFail('BASE_URL');
    $vite_dev_server_url = rtrim(
        $getEnvValue('VITE_DEV_SERVER_URL', 'https://onderwijsformulier.test:5241'),
        '/'
    );
    $vite_build_path = $getEnvValue('VITE_BUILD_PATH', 'public/build');

    if (!str_starts_with($vite_build_path, DIRECTORY_SEPARATOR) && !preg_match('/^[A-Za-z]:[\/\\\\]/', $vite_build_path)) {
        $vite_build_path = __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $vite_build_path);
    }

    $db_host = $getEnvValueOrFail('DB_HOST');
    $db_name = $getEnvValueOrFail('DB_NAME');
    $db_user = $getEnvValueOrFail('DB_USER');
    $db_pass = $getEnvValue('DB_PASS', '');
    $db_port = $getEnvValue('DB_PORT', '3306'); //no int, needs to be string

    $mail_host = $getEnvValueOrFail('MAIL_HOST');
    $mail_port = (int) $getEnvValue('MAIL_PORT', '587');
    $mail_encryption = $getEnvValue('MAIL_ENCRYPTION', 'tls');
    $mail_smtp_debug = (int) $getEnvValue('MAIL_SMTP_DEBUG', '0');
    $mail_planner_email_pwd = $getEnvValue('MAIL_PLANNER_EMAIL_PWD', '');
    $mail_planner_email_user = $getEnvValueOrFail('MAIL_PLANNER_EMAIL_USER');
    $mail_from_email = $getEnvValue('MAIL_FROM_EMAIL', $mail_planner_email_user);
    $mail_from_name = $getEnvValue('MAIL_FROM_NAME', 'GeoFort Onderwijs');
    $mail_receiver_development_email = $getEnvValue('MAIL_RECEIVER_DEVELOPMENT_EMAIL', '');
    $mail_cc_emails = $parseEmailList($getEnvValue('MAIL_CC_EMAILS', ''));
    $mail_booking_request_bcc_emails = $parseEmailList($getEnvValue('MAIL_BOOKING_REQUEST_BCC_EMAILS', ''));

    $auth_session_timeout_production = $getPositiveInt('AUTH_SESSION_TIMEOUT_PRODUCTION', '1800');
    $auth_session_timeout_development = $getPositiveInt('AUTH_SESSION_TIMEOUT_DEVELOPMENT', '3600');
    $auth_revalidation_seconds = $getPositiveInt('AUTH_REVALIDATION_SECONDS', '900');
    $auth_max_admins = $getPositiveInt('AUTH_MAX_ADMINS', '5');
    $auth_session_cookie_name = trim($getEnvValue('AUTH_SESSION_COOKIE_NAME', 'geofort_admin_session'));
    $auth_session_cookie_samesite = trim($getEnvValue('AUTH_SESSION_COOKIE_SAMESITE', 'Lax'));
    $login_lockout_attempts = $getPositiveInt('LOGIN_LOCKOUT_ATTEMPTS', '5');
    $login_attempt_window_seconds = $getPositiveInt('LOGIN_ATTEMPT_WINDOW_SECONDS', '900');
    $login_lockout_base_seconds = $getPositiveInt('LOGIN_LOCKOUT_BASE_SECONDS', '120');
    $login_lockout_max_seconds = $getPositiveInt('LOGIN_LOCKOUT_MAX_SECONDS', '3200');

    if ($auth_session_cookie_name === '' || preg_match('/^[A-Za-z0-9_-]+$/', $auth_session_cookie_name) !== 1) {
        throw new RuntimeException('AUTH_SESSION_COOKIE_NAME is invalid');
    }
    if ($auth_session_cookie_samesite !== 'Lax') {
        throw new RuntimeException('AUTH_SESSION_COOKIE_SAMESITE must be Lax');
    }
    if ($login_lockout_max_seconds < $login_lockout_base_seconds) {
        throw new RuntimeException('LOGIN_LOCKOUT_MAX_SECONDS must not be lower than LOGIN_LOCKOUT_BASE_SECONDS');
    }

    if (!in_array($app_env, ['development', 'production'], true)) {
        throw new RuntimeException('Invalid APP_ENV');
    }

    if ($app_env === 'development' && !filter_var(trim($mail_receiver_development_email), FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('MAIL_RECEIVER_DEVELOPMENT_EMAIL must be valid in development');
    }

    if ($app_debug) {
        ini_set('display_errors', '1');
        ini_set('display_startup_errors', '1');
    } else {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
    }
} catch (Dotenv\Exception\InvalidPathException $e) {
    error_log('Could not find env file: ' . $e->getMessage());
    die($defaultError);
} catch (RuntimeException $e) {
    error_log('Missing or invalid env value: ' . $e->getMessage());
    die($defaultError);
}

try {
    $environmentBaseUrlProvider = new EnvironmentBaseUrlProvider(
        environment: $app_env,
        baseUrl: $base_url,
    );
    $headerRedirector = new HeaderRedirector($environmentBaseUrlProvider);

    $pdo = Connector::getConnection(
        host: $db_host,
        dbname: $db_name,
        user: $db_user,
        pass: $db_pass,
        port: $db_port
    );
    $adminUsersSqlService = new AdminUsersSqlService($pdo, $auth_max_admins);
    $loginAttemptsSqlService = new LoginAttemptsSqlService($pdo);
    $loginSecurityService = new LoginSecurityService(
        $loginAttemptsSqlService,
        $login_lockout_attempts,
        $login_attempt_window_seconds,
        $login_lockout_base_seconds,
        $login_lockout_max_seconds,
    );
    $loginService = new LoginService($adminUsersSqlService, $loginSecurityService);
    $csrfTokenService = new CsrfTokenService();
    $authMiddleware = new AuthMiddleware(
        $auth_session_cookie_name,
        $auth_session_cookie_samesite,
        str_starts_with(
            $environmentBaseUrlProvider->getBaseUrl(),
            'https://',
        ),
    );
    $sessionGuard = new SessionGuard(
        $adminUsersSqlService,
        $app_env === 'production' ? $auth_session_timeout_production : $auth_session_timeout_development,
        $auth_revalidation_seconds,
    );
    $privatePageBootstrapper = new PrivatePageBootstrapper($pdo, $authMiddleware, $sessionGuard, $headerRedirector);
    $viteService = new ViteService($app_env, $vite_build_path, $vite_dev_server_url);
    $dashboardBootstrapService = new DashboardBootstrapService($csrfTokenService, $app_env, $app_env === 'production' ? $auth_session_timeout_production : $auth_session_timeout_development);
    $dashboardOverviewRepository = new DashboardOverviewSqlRepository($pdo);
    $dashboardOverviewService = new DashboardOverviewService($dashboardOverviewRepository);
    $dashboardOverviewAction = new DashboardOverviewAction(
        $privatePageBootstrapper,
        $dashboardOverviewService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingSqlService = new DashboardBookingSqlService($pdo);
    $dashboardBookingDetailSqlService = new DashboardBookingDetailSqlService($pdo);
    $dashboardBookingFilterParser = new DashboardBookingFilterParser();
    $dashboardBookingListService = new DashboardBookingListService($dashboardBookingSqlService);
    $bookingPriceSnapshotService = (new BookingPriceSnapshotServiceFactory($pdo))->create();
    $dashboardBookingDetailService = new DashboardBookingDetailService(
        $dashboardBookingDetailSqlService,
        new StoredBookingSqlRepository($pdo, new StoredBookingAssembler()),
        new StoredBookingPricingInputFactory(),
        new BookingPriceCalculator(),
        $bookingPriceSnapshotService,
        new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo),
    );
    $rosterPlanSqlRepository = new RosterPlanSqlRepository($pdo);
    $rosterStaffSqlRepository = new RosterStaffSqlRepository($pdo);
    $rosterStaffConfigService = new RosterStaffConfigService($rosterStaffSqlRepository);
    $rosterStaffManagement = new \GeoFort\Services\Dashboard\Roster\RosterStaffManagementService(
        $pdo, $rosterStaffSqlRepository, new \GeoFort\Services\Sql\RosterStaffManagementSqlRepository($pdo),
    );
    $dashboardRosterStaffListAction = new DashboardRosterStaffListAction(
        $authMiddleware,
        $sessionGuard,
        $rosterStaffManagement,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $rosterSessionSqlRepository = new RosterSessionSqlRepository($pdo);
    $rosterPlanningConfig = new RosterPlanningConfig();
    $rosterGenerationTemplates = new RosterGenerationTemplateProvider();
    $rosterStoredBookingRepository = new StoredBookingSqlRepository($pdo, new StoredBookingAssembler());
    $rosterSnapshots = new \GeoFort\Services\Sql\RosterSnapshotSqlRepository($pdo);
    $rosterRaw = new \GeoFort\Services\Sql\RosterValidationSqlRepository($pdo);
    $rosterPlanService = new RosterPlanService(
        $pdo,
        $rosterStoredBookingRepository,
        $rosterPlanSqlRepository,
        new RosterGroupCountResolver(),
        $rosterSessionSqlRepository,
        $rosterPlanningConfig,
        $rosterGenerationTemplates,
        $rosterStaffSqlRepository,
        new \GeoFort\Services\Booking\Availability\BookingAvailabilityService(
            new BookingCalendarSqlService($pdo),
            new DisabledDatesSqlService($pdo),
        ),
        $rosterSnapshots,
        new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo),
    );
    $rosterCapacity = new \GeoFort\Services\Dashboard\Roster\RosterModuleCapacityService($rosterRaw, $rosterSnapshots, $rosterPlanningConfig);
    $rosterValidator = new \GeoFort\Services\Dashboard\Roster\RosterValidationService($rosterRaw, $rosterSnapshots, $rosterPlanningConfig, $rosterGenerationTemplates, $rosterCapacity);
    $rosterLifecycle = new \GeoFort\Services\Dashboard\Roster\RosterLifecycleService($pdo, $rosterPlanSqlRepository,
        new \GeoFort\Services\Sql\BookingDaySettingsSqlRepository($pdo), $rosterRaw, $rosterSnapshots, $rosterValidator, $rosterPlanService, $rosterPlanningConfig);
    $rosterSessionService = new RosterSessionService(
        $pdo,
        $rosterStoredBookingRepository,
        $rosterPlanSqlRepository,
        $rosterSessionSqlRepository,
        $rosterPlanningConfig,
        $rosterStaffSqlRepository,
    );
    $dashboardRosterListAction = new DashboardRosterListAction(
        $privatePageBootstrapper,
        $rosterPlanService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterDetailAction = new DashboardRosterDetailAction(
        $privatePageBootstrapper,
        $rosterPlanService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterWeekExportAction = new \GeoFort\Services\Http\Api\Admin\DashboardRosterWeekExportAction(
        $privatePageBootstrapper,
        new \GeoFort\Services\Dashboard\Roster\RosterWeekExportService($pdo, $rosterPlanService),
        new RosterXlsxWriter(), new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterExcelExportAction = new DashboardRosterExcelExportAction(
        $privatePageBootstrapper,
        $rosterPlanService,
        new RosterXlsxWriter(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterCreateAction = new DashboardRosterCreateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterPlanService,
        new JsonResponse($environmentBaseUrlProvider),
    );
$dashboardRosterConvertToCustomAction = new DashboardRosterConvertToCustomAction(
    $authMiddleware,
    $sessionGuard,
    $csrfTokenService,
    $rosterPlanService,
    new JsonResponse($environmentBaseUrlProvider),
);
    $dashboardRosterBookingRefreshAction = new \GeoFort\Services\Http\Api\Admin\DashboardRosterBookingRefreshAction(
        $authMiddleware, $sessionGuard, $csrfTokenService,
        new \GeoFort\Services\Dashboard\Roster\RosterBookingRefreshService($pdo, $rosterPlanService, $rosterPlanSqlRepository, $rosterStoredBookingRepository, $rosterPlanningConfig),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterDeleteAction = new \GeoFort\Services\Http\Api\Admin\DashboardRosterDeleteAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterPlanService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterManualProgramSaveAction = new \GeoFort\Services\Http\Api\Admin\DashboardRosterManualProgramSaveAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterPlanService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterSessionSaveAction = new DashboardRosterSessionSaveAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterSessionService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterSessionDeleteAction = new DashboardRosterSessionDeleteAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterSessionService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $rosterStaffOptimizer = new RosterStaffOptimizer($rosterStaffSqlRepository);
    $rosterAutoGenerator = new RosterAutoGenerator(
        $pdo,
        $rosterStoredBookingRepository,
        $rosterPlanSqlRepository,
        $rosterSessionSqlRepository,
        $rosterPlanningConfig,
        $rosterGenerationTemplates,
        $rosterStaffSqlRepository,
        $rosterStaffOptimizer,
        $rosterCapacity,
    );
    $dashboardRosterGenerationPreviewAction = new DashboardRosterGenerationPreviewAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterAutoGenerator,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardRosterGenerationApplyAction = new DashboardRosterGenerationApplyAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $rosterAutoGenerator,
        new JsonResponse($environmentBaseUrlProvider),
    );

    $legacyBookingPriceAcceptanceService = new LegacyBookingPriceAcceptanceService(
        $pdo,
        new StoredBookingSqlRepository($pdo, new StoredBookingAssembler()),
        $bookingPriceSnapshotService,
    );
    $dashboardBookingListAction = new DashboardBookingListAction(
        $privatePageBootstrapper,
        $dashboardBookingFilterParser,
        $dashboardBookingListService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $bookingExportRepository = new BookingExportSqlRepository($pdo);
    $bookingExportCriteriaFactory = new BookingExportCriteriaFactory();
    $dashboardBookingExportSummaryService = new BookingExportSummaryService($bookingExportRepository);
    $dashboardBookingExportService = new BookingExportService(
        $bookingExportRepository,
        new BookingExportRowFactory(new SpreadsheetFormulaEscaper()),
    );
    $dashboardBookingCsvExportAction = new DashboardBookingCsvExportAction(
        $privatePageBootstrapper,
        $bookingExportCriteriaFactory,
        $dashboardBookingExportSummaryService,
        $dashboardBookingExportService,
        new BookingCsvWriter(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingExportMetadataAction = new DashboardBookingExportMetadataAction(
        $privatePageBootstrapper,
        $dashboardBookingExportSummaryService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingExportSummaryAction = new DashboardBookingExportSummaryAction(
        $privatePageBootstrapper,
        $bookingExportCriteriaFactory,
        $dashboardBookingExportSummaryService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $capacityTargetRepository = new CapacityTargetSqlRepository($pdo);
    $dashboardBookingAnalyticsService = new BookingAnalyticsService(
        new BookingAnalyticsRepository($pdo),
        $bookingExportRepository,
        new \GeoFort\Services\Dashboard\Booking\Analytics\BookingAnalyticsDeepAnalyzer(),
        new \GeoFort\Services\Dashboard\Booking\Analytics\BookingAdvancedAnalyticsCalculator(
            new DisabledDatesSqlService($pdo),
            new BookingDaySettingsSqlRepository($pdo),
            programAccess: new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo),
        ),
        new \GeoFort\Services\Dashboard\Booking\Analytics\CapacityTargetAnalyticsCalculator($capacityTargetRepository),
    );
    $dashboardBookingAnalyticsAction = new DashboardBookingAnalyticsAction(
        $privatePageBootstrapper,
        new BookingAnalyticsCriteriaFactory(),
        $dashboardBookingAnalyticsService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardCapacityTargetUpdateAction = new DashboardCapacityTargetUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        new CapacityTargetManagementService($pdo, $capacityTargetRepository),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingRevenueReportService = new BookingRevenueReportService(
        new BookingRevenueReportSqlRepository($pdo),
    );
    $dashboardBookingRevenueReportAction = new DashboardBookingRevenueReportAction(
        $privatePageBootstrapper,
        new BookingRevenueCriteriaFactory(),
        $dashboardBookingRevenueReportService,
        new BookingRevenueReportMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingRevenueListAction = new DashboardBookingRevenueListAction($privatePageBootstrapper, new BookingRevenueCriteriaFactory(), $dashboardBookingRevenueReportService, new JsonResponse($environmentBaseUrlProvider));
    $dashboardBookingRevenueCsvExportAction = new DashboardBookingRevenueCsvExportAction($privatePageBootstrapper, new BookingRevenueCriteriaFactory(), $dashboardBookingRevenueReportService, new BookingRevenueCsvWriter(new SpreadsheetFormulaEscaper()), new JsonResponse($environmentBaseUrlProvider));
    $dashboardBookingDetailAction = new DashboardBookingDetailAction(
        $privatePageBootstrapper,
        $dashboardBookingDetailService,
        new JsonResponse($environmentBaseUrlProvider),
    );

    $statusMailConfig = new MailConfig(
        $mail_host,
        $mail_port,
        $mail_planner_email_user,
        $mail_planner_email_pwd,
        $mail_encryption,
        $mail_from_email,
        $mail_from_name,
        $mail_planner_email_user,
        $mail_receiver_development_email,
        $mail_cc_emails,
        $app_env,
        $mail_smtp_debug,
    );

    $mailLinks = new MailLinks(
        baseUrl: $environmentBaseUrlProvider->getBaseUrl(),
        voorwaardenUrl: $environmentBaseUrlProvider->getBaseUrl() . '/booking/voorwaarden.php',
        onderwijsEmail: $mail_planner_email_user,
    );

    $mailLayout = new MailLayout($mailLinks);
    $mailContentBlocks = new MailContentBlocks($mailLinks);

    $bookingRequestMailTemplate = new BookingRequestMailTemplate(
        $mailLayout,
        $mailLinks,
        new Validator(),
        new EducationSelectionSummaryFactory(),
    );

    $bookingRejectionMailTemplate = new BookingRejectionMailTemplate(
        layout: $mailLayout,
        links: $mailLinks,
        contentBlocks: $mailContentBlocks,
    );
    $statusMailSender = new BookingStatusMailSender(
        new PhpMailerMailer($statusMailConfig),
        $statusMailConfig,
        $bookingRequestMailTemplate,
        $bookingRejectionMailTemplate,
        new StoredBookingMailDataFactory(),
        new BookingRosterResolver(
            new RosterSqlService($pdo),
            new RosterGroupCountResolver(),
        ),
        new RosterAttachmentResolver(PUBLIC_PATH),
        new PublicDocumentAttachmentResolver(PUBLIC_PATH),
    );

    $rosterSchoolDocuments = new \GeoFort\Services\Dashboard\Roster\RosterSchoolDocumentService(
        new \GeoFort\Services\Sql\RosterSchoolDocumentSqlRepository($pdo),
        $rosterSnapshots,
        $rosterStoredBookingRepository,
        new \GeoFort\Services\Dashboard\Roster\RosterSchoolProjection(),
        new \GeoFort\Services\Dashboard\Roster\RosterSchoolPdfWriter(),
    );
    $bookingStatusChangeService = (new BookingStatusChangeServiceFactory($pdo, $statusMailSender, $rosterSchoolDocuments))->create();
    $dashboardBookingStatusUpdateAction = new DashboardBookingStatusUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $bookingStatusChangeService,
        new BookingStatusUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardLegacyBookingPriceAcceptanceAction = new DashboardLegacyBookingPriceAcceptanceAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $legacyBookingPriceAcceptanceService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingAttendanceUpdateAction = new DashboardBookingAttendanceUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingAttendanceChangeServiceFactory($pdo))->create(),
        new BookingAttendanceUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingCateringUpdateAction = new DashboardBookingCateringUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingCateringChangeServiceFactory($pdo))->create(),
        new BookingCateringUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingSchoolContactUpdateAction = new DashboardBookingSchoolContactUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingSchoolContactChangeServiceFactory($pdo))->create(),
        new BookingSchoolContactUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingCjpUpdateAction = new DashboardBookingCjpUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingCjpChangeServiceFactory($pdo))->create(),
        new BookingCjpUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingVisitDateUpdateAction = new DashboardBookingVisitDateUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingVisitDateChangeServiceFactory($pdo))->create(),
        new BookingVisitDateUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingProgramUpdateAction = new DashboardBookingProgramUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingProgramChangeServiceFactory($pdo))->create(),
        new BookingProgramUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardBookingProgramConfigurationUpdateAction = new DashboardBookingProgramConfigurationUpdateAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        (new BookingProgramConfigurationServiceFactory($pdo))->create(),
        new BookingProgramConfigurationUpdateResponseMapper(),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $disabledDatesSqlService = new DisabledDatesSqlService($pdo);
    $dashboardBookingVisitDateCalendarAction = new DashboardBookingVisitDateCalendarAction(
        $privatePageBootstrapper,
        new DashboardBookingVisitDateCalendarService(
            new StoredBookingSqlRepository($pdo, new StoredBookingAssembler()),
            new BookingCalendarSqlService($pdo),
            new BookingDaySettingsSqlRepository($pdo),
            $disabledDatesSqlService,
            new StoredBookingVisitDateValidator($disabledDatesSqlService, new \GeoFort\Validation\ProgramSelectionValidator(new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo))),
            new BookingValidationCoordinator(),
            new PolicyCapacityLimitProvider(),
            new BookingCapacityValidator(),
            new EffectiveDayCapacityResolver(),
        ),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardCalendarAction = new DashboardCalendarAction(
        $privatePageBootstrapper,
        new DashboardCalendarService(
            new DashboardCalendarSqlService($pdo),
            new BookingCalendarSqlService($pdo),
            new BookingDaySettingsSqlRepository($pdo),
            $disabledDatesSqlService,
            new PolicyCapacityLimitProvider(),
            new EffectiveDayCapacityResolver(),
            new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo),
        ),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardCalendarOverviewAction = new DashboardCalendarOverviewAction(
        $privatePageBootstrapper,
        new DashboardCalendarOverviewService(
            new DashboardCalendarOverviewSqlRepository($pdo),
            $disabledDatesSqlService,
            new BookingDaySettingsSqlRepository($pdo),
            programAccess: new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo),
        ),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $calendarDateManagementRepository = new CalendarDateManagementSqlRepository($pdo);
    $calendarDateManagementPreviewService = new CalendarDateManagementPreviewService($calendarDateManagementRepository);
    $dashboardCalendarDateManagementAction = new DashboardCalendarDateManagementAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        new CalendarDateManagementService(
            $pdo,
            new BookingDaySettingsSqlRepository($pdo),
            $calendarDateManagementRepository,
            $calendarDateManagementPreviewService,
        ),
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardCalendarDateManagementPreviewAction = new DashboardCalendarDateManagementPreviewAction(
        $authMiddleware,
        $sessionGuard,
        $csrfTokenService,
        $calendarDateManagementPreviewService,
        new JsonResponse($environmentBaseUrlProvider),
    );
    $dashboardAppController = new DashboardAppController(
        $privatePageBootstrapper,
        $dashboardBootstrapService,
        $viteService,
    );

    $container['db'] = [
        Connector::class => $pdo,
    ];

    $container['config'] = [
        'app_env' => $app_env,
        'app_debug' => $app_debug,
        'app_cooldown' => $app_cooldown,
        'base_url' => $environmentBaseUrlProvider->getBaseUrl(),
        'vite_dev_server_url' => $vite_dev_server_url,
        'vite_build_path' => $vite_build_path,
        'database' => [
            'host' => $db_host,
            'name' => $db_name,
            'user' => $db_user,
            'pass' => $db_pass,
            'port' => $db_port,
        ],
        'auth' => [
            'session_timeout_production' => $auth_session_timeout_production,
            'session_timeout_development' => $auth_session_timeout_development,
            'revalidation_seconds' => $auth_revalidation_seconds,
            'max_admins' => $auth_max_admins,
            'session_cookie_name' => $auth_session_cookie_name,
            'session_cookie_samesite' => $auth_session_cookie_samesite,
            'lockout_attempts' => $login_lockout_attempts,
            'attempt_window_seconds' => $login_attempt_window_seconds,
            'lockout_base_seconds' => $login_lockout_base_seconds,
            'lockout_max_seconds' => $login_lockout_max_seconds,
        ],
    ];

    $container['http'] = [
        EnvironmentBaseUrlProvider::class => $environmentBaseUrlProvider,
        HeaderRedirector::class => $headerRedirector,
        PrivatePageBootstrapper::class => $privatePageBootstrapper,
        ViteService::class => $viteService,
    ];

    $container['sql'] = [
        AdminUsersSqlService::class => $adminUsersSqlService,
        LoginAttemptsSqlService::class => $loginAttemptsSqlService,
        DashboardBookingSqlService::class => $dashboardBookingSqlService,
        DashboardBookingDetailSqlService::class => $dashboardBookingDetailSqlService,
        RosterPlanSqlRepository::class => $rosterPlanSqlRepository,
        RosterStaffSqlRepository::class => $rosterStaffSqlRepository,
        RosterSessionSqlRepository::class => $rosterSessionSqlRepository,
        DashboardOverviewSqlRepository::class => $dashboardOverviewRepository,
    ];

    $container['auth'] = [
        AuthMiddleware::class => $authMiddleware,
        SessionGuard::class => $sessionGuard,
        CsrfTokenService::class => $csrfTokenService,
        LoginSecurityService::class => $loginSecurityService,
        LoginService::class => $loginService,
    ];

    $container['dashboard'] = [
        DashboardBootstrapService::class => $dashboardBootstrapService,
        DashboardOverviewService::class => $dashboardOverviewService,
        DashboardBookingFilterParser::class => $dashboardBookingFilterParser,
        DashboardBookingListService::class => $dashboardBookingListService,
        DashboardBookingDetailService::class => $dashboardBookingDetailService,
        RosterPlanService::class => $rosterPlanService,
        RosterStaffConfigService::class => $rosterStaffConfigService,
        RosterSessionService::class => $rosterSessionService,
        RosterAutoGenerator::class => $rosterAutoGenerator,
        RosterStaffOptimizer::class => $rosterStaffOptimizer,
        BookingExportService::class => $dashboardBookingExportService,
        BookingExportSummaryService::class => $dashboardBookingExportSummaryService,
        BookingAnalyticsService::class => $dashboardBookingAnalyticsService,
        BookingRevenueReportService::class => $dashboardBookingRevenueReportService,
    ];

    $visitSurveyService = new \GeoFort\Services\Survey\VisitSurveyService(new \GeoFort\Services\Sql\VisitSurveySqlRepository($pdo));
    $container['survey'] = [
        \GeoFort\Services\Survey\VisitSurveyService::class => $visitSurveyService,
        'mailer' => new PhpMailerMailer($statusMailConfig),
        'layout' => $mailLayout,
        'baseUrl' => $environmentBaseUrlProvider->getBaseUrl(),
    ];
    $container['controllers'] = [
        \GeoFort\Services\Http\Api\Admin\DashboardSessionAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardSessionAction(
            $authMiddleware, $sessionGuard, $csrfTokenService, new JsonResponse($environmentBaseUrlProvider),
        ),
        \GeoFort\Services\Http\Api\Admin\DashboardVisitSurveyAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardVisitSurveyAction(
            $authMiddleware, $sessionGuard, $csrfTokenService, $visitSurveyService, new JsonResponse($environmentBaseUrlProvider), $app_env,
        ),
        \GeoFort\Services\Http\Api\PublicVisitSurveyAction::class => new \GeoFort\Services\Http\Api\PublicVisitSurveyAction(
            $authMiddleware, $csrfTokenService, $visitSurveyService, new JsonResponse($environmentBaseUrlProvider),
        ),
        \GeoFort\Services\Http\Api\Admin\DashboardProgramAccessAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardProgramAccessAction(
            $authMiddleware, $sessionGuard, $csrfTokenService,
            new \GeoFort\Services\Booking\Program\BookingProgramAccessService(new \GeoFort\Services\Sql\BookingProgramAccessSqlRepository($pdo)),
            new JsonResponse($environmentBaseUrlProvider),
        ),
        DashboardAppController::class => $dashboardAppController,
        DashboardOverviewAction::class => $dashboardOverviewAction,
        DashboardBookingListAction::class => $dashboardBookingListAction,
        DashboardBookingCsvExportAction::class => $dashboardBookingCsvExportAction,
        DashboardBookingExportMetadataAction::class => $dashboardBookingExportMetadataAction,
        DashboardBookingExportSummaryAction::class => $dashboardBookingExportSummaryAction,
        DashboardBookingAnalyticsAction::class => $dashboardBookingAnalyticsAction,
        DashboardCapacityTargetUpdateAction::class => $dashboardCapacityTargetUpdateAction,
        DashboardBookingRevenueReportAction::class => $dashboardBookingRevenueReportAction,
        DashboardBookingRevenueListAction::class => $dashboardBookingRevenueListAction,
        DashboardBookingRevenueCsvExportAction::class => $dashboardBookingRevenueCsvExportAction,
        DashboardBookingDetailAction::class => $dashboardBookingDetailAction,
        \GeoFort\Services\Http\Api\Admin\DashboardStaffDeploymentAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardStaffDeploymentAction($authMiddleware, $sessionGuard, new \GeoFort\Services\Dashboard\Roster\StaffDeploymentService(new \GeoFort\Services\Sql\StaffDeploymentSqlRepository($pdo), $rosterValidator), new JsonResponse($environmentBaseUrlProvider)),
        DashboardRosterListAction::class => $dashboardRosterListAction,
        DashboardRosterDetailAction::class => $dashboardRosterDetailAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterDayLessonsApplyAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterDayLessonsApplyAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterDayPlanningService($pdo, $rosterRaw, $rosterSnapshots, $rosterValidator, $rosterAutoGenerator, $rosterPlanningConfig), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterJointOptimizeAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterJointOptimizeAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterJointOptimizationService($pdo), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterJointWorkspaceAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterJointWorkspaceAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterJointWorkspaceService($pdo), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterSingleWorkspaceAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterSingleWorkspaceAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterJointWorkspaceService($pdo, true), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterJointLifecycleAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterJointLifecycleAction($authMiddleware, $sessionGuard, $csrfTokenService, $rosterLifecycle, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterPairLinkAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterPairLinkAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterPairService($pdo, $rosterPlanService), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterPairArchiveAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterPairArchiveAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterPairService($pdo, $rosterPlanService), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterDayPreviewAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterDayPreviewAction($authMiddleware, $sessionGuard, new \GeoFort\Services\Dashboard\Roster\RosterDayPlanningService($pdo, $rosterRaw, $rosterSnapshots, $rosterValidator, $rosterAutoGenerator, $rosterPlanningConfig), new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterValidateAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterValidateAction($authMiddleware, $sessionGuard, $rosterLifecycle, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterFinalizeAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterFinalizeAction($authMiddleware, $sessionGuard, $csrfTokenService, $rosterLifecycle, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterReopenAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterReopenAction($authMiddleware, $sessionGuard, $csrfTokenService, $rosterLifecycle, new JsonResponse($environmentBaseUrlProvider)),
        DashboardRosterExcelExportAction::class => $dashboardRosterExcelExportAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterWeekExportAction::class => $dashboardRosterWeekExportAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterSchoolDocumentAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterSchoolDocumentAction(
            $authMiddleware, $sessionGuard, $rosterSchoolDocuments, new JsonResponse($environmentBaseUrlProvider),
        ),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterPrepareDocumentAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterPrepareDocumentAction(
            $authMiddleware, $sessionGuard, $csrfTokenService, $rosterSchoolDocuments, new JsonResponse($environmentBaseUrlProvider),
        ),
        DashboardRosterStaffListAction::class => $dashboardRosterStaffListAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffDeactivateAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffDeactivateAction($authMiddleware, $sessionGuard, $csrfTokenService, $rosterStaffManagement, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffShowAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffShowAction($authMiddleware, $sessionGuard, $rosterStaffManagement, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffSaveAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffSaveAction($authMiddleware, $sessionGuard, $csrfTokenService, $rosterStaffManagement, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffSelectionSaveAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffSelectionSaveAction($authMiddleware, $sessionGuard, $csrfTokenService, new \GeoFort\Services\Dashboard\Roster\RosterPlanStaffSelectionService($pdo, $rosterPlanSqlRepository, $rosterStaffSqlRepository), new JsonResponse($environmentBaseUrlProvider)),
        DashboardRosterCreateAction::class => $dashboardRosterCreateAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterBookingRefreshAction::class => $dashboardRosterBookingRefreshAction,
        DashboardRosterConvertToCustomAction::class => $dashboardRosterConvertToCustomAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterDeleteAction::class => $dashboardRosterDeleteAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterManualProgramSaveAction::class => $dashboardRosterManualProgramSaveAction,
        DashboardRosterSessionSaveAction::class => $dashboardRosterSessionSaveAction,
        DashboardRosterSessionDeleteAction::class => $dashboardRosterSessionDeleteAction,
        \GeoFort\Services\Http\Api\Admin\DashboardRosterSessionSwapAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterSessionSwapAction($authMiddleware, $sessionGuard, $csrfTokenService, $rosterSessionService, new JsonResponse($environmentBaseUrlProvider)),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffTaskAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterStaffTaskAction(
            $authMiddleware, $sessionGuard, $csrfTokenService,
            new \GeoFort\Services\Dashboard\Roster\RosterStaffTaskService($pdo),
            new JsonResponse($environmentBaseUrlProvider),
        ),
        \GeoFort\Services\Http\Api\Admin\DashboardRosterResetSessionsAction::class => new \GeoFort\Services\Http\Api\Admin\DashboardRosterResetSessionsAction(
            $authMiddleware, $sessionGuard, $csrfTokenService,
            new \GeoFort\Services\Dashboard\Roster\RosterSessionResetService($pdo, $rosterPlanSqlRepository, $rosterSessionSqlRepository),
            new JsonResponse($environmentBaseUrlProvider),
        ),
        DashboardRosterGenerationPreviewAction::class => $dashboardRosterGenerationPreviewAction,
        DashboardRosterGenerationApplyAction::class => $dashboardRosterGenerationApplyAction,
        DashboardBookingStatusUpdateAction::class => $dashboardBookingStatusUpdateAction,
        DashboardLegacyBookingPriceAcceptanceAction::class => $dashboardLegacyBookingPriceAcceptanceAction,
        DashboardBookingAttendanceUpdateAction::class => $dashboardBookingAttendanceUpdateAction,
        DashboardBookingCateringUpdateAction::class => $dashboardBookingCateringUpdateAction,
        DashboardBookingSchoolContactUpdateAction::class => $dashboardBookingSchoolContactUpdateAction,
        DashboardBookingCjpUpdateAction::class => $dashboardBookingCjpUpdateAction,
        DashboardBookingVisitDateUpdateAction::class => $dashboardBookingVisitDateUpdateAction,
        DashboardBookingProgramUpdateAction::class => $dashboardBookingProgramUpdateAction,
        DashboardBookingProgramConfigurationUpdateAction::class => $dashboardBookingProgramConfigurationUpdateAction,
        DashboardBookingVisitDateCalendarAction::class => $dashboardBookingVisitDateCalendarAction,
        DashboardCalendarAction::class => $dashboardCalendarAction,
        DashboardCalendarOverviewAction::class => $dashboardCalendarOverviewAction,
        DashboardCalendarDateManagementAction::class => $dashboardCalendarDateManagementAction,
        DashboardCalendarDateManagementPreviewAction::class => $dashboardCalendarDateManagementPreviewAction,
    ];

    $container['mail'] = [
        MailLinks::class => $mailLinks,
        'mail_host' => $mail_host,
        'mail_port' => $mail_port,
        'mail_encryption' => $mail_encryption,
        'mail_smtp_debug' => $mail_smtp_debug,
        'mail_planner_email_pwd' => $mail_planner_email_pwd,
        'mail_planner_email_user' => $mail_planner_email_user,
        'mail_from_email' => $mail_from_email,
        'mail_from_name' => $mail_from_name,
        'mail_receiver_development_email' => $mail_receiver_development_email,
        'mail_receiver_email_user' => $mail_receiver_development_email,
        'mail_cc_emails' => $mail_cc_emails,
        'mail_booking_request_bcc_emails' => $mail_booking_request_bcc_emails,
    ];

    return $container;
} catch (Throwable $e) {
    error_log('Bootstrap error: ' . $e->getMessage());
    die($defaultError);
}
