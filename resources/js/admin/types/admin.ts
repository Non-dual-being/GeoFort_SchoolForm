import type { InjectionKey } from "vue";

export type AdminRole = "admin" | string;
export type AdminFlashType = "success" | "error" | "info";

export interface AdminUser {
  id: number;
  name: string;
  email: string;
  role: AdminRole;
  previousLoginAt: string | null;
}

export interface AdminFlashMessage {
  message: string;
  type: AdminFlashType;
  autoDismiss: boolean;
}

export interface AdminBootstrapData {
  user: AdminUser;
  logoutCsrfToken: string;
  sessionTimeoutSeconds: number;
  bookingStatusCsrfToken: string;
  bookingAttendanceCsrfToken: string;
  bookingCateringCsrfToken: string;
  bookingSchoolContactCsrfToken: string;
  bookingCjpCsrfToken: string;
  bookingVisitDateCsrfToken: string;
  bookingProgramCsrfToken: string;
  bookingProgramConfigurationCsrfToken: string;
  rosterPlanCsrfToken: string;
  rosterBookingRefreshCsrfToken: string;
  rosterSessionCsrfToken: string;
  rosterGenerationCsrfToken: string;
  rosterJointWorkspaceCsrfToken?: string;
  rosterSingleWorkspaceCsrfToken?: string;
  rosterJointOptimizeCsrfToken?: string;
  rosterJointLifecycleCsrfToken?: string;
  rosterPairLinkCsrfToken?: string;
  rosterPairArchiveCsrfToken?: string;
  rosterDayLessonsCsrfToken?: string;
  rosterFinalizeCsrfToken: string;
  rosterReopenCsrfToken: string;
  rosterDocumentCsrfToken: string;
  rosterStaffCreateCsrfToken: string;
  rosterStaffUpdateCsrfToken: string;
  rosterStaffImpactCsrfToken: string;
  rosterStaffDeactivateCsrfToken: string;
  rosterStaffSelectionCsrfToken: string;
  rosterResetSessionsCsrfToken: string;
  rosterStaffTaskCsrfToken: string;
  calendarDateManagementCsrfToken: string;
  legacyPriceAcceptanceCsrfToken: string;
  capacityTargetCsrfToken: string;
  flashMessages: AdminFlashMessage[];
  publicBookingUrl: string;
  dashboardTitle: string;
  environment: "development" | "production";
}

export const adminBootstrapKey: InjectionKey<AdminBootstrapData> = Symbol("adminBootstrap");
