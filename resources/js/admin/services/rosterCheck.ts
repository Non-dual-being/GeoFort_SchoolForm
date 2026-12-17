import type { DashboardRosterPlan } from "../types/roster";

// Only remember that a check was requested. Never restore validity, warnings or approval from storage.
export function checkVersion(plans: DashboardRosterPlan[]): string {
  return JSON.stringify(plans.map(p => [
    p.id, p.revision, p.status, p.planning.catalogRevision, p.visitDate,
    p.needsReview, p.jointPlanning?.id, p.jointPlanning?.revision,
  ]));
}

function key(plans: DashboardRosterPlan[]) {
  return "roster-check:" + plans.map(p => p.id).join("-");
}

export function checkedBefore(plans: DashboardRosterPlan[]): boolean {
  try { return sessionStorage.getItem(key(plans)) === checkVersion(plans); }
  catch { return false; }
}

export function rememberCheck(plans: DashboardRosterPlan[]) {
  try { sessionStorage.setItem(key(plans), checkVersion(plans)); }
  catch { /* Storage is optional. The current view still keeps the server result. */ }
}
