import type { DashboardRosterPlan, RosterStaffTask } from "../types/roster";

export interface TaskPeriod { start: string; end: string }
export interface BusyPeriod extends TaskPeriod { staffId: number; planId: number; taskId?: number }
export interface TaskAvailability {
  busy: BusyPeriod[];
  limits: (TaskPeriod & { staffId: number })[];
  approved: number[];
}
export interface TaskWindow extends TaskPeriod {
  staffId: number;
  kind: "Vooraf" | "Tussenuur" | "Na afloop" | "Vrij" | "Huidige tijd";
}
export interface TaskGrid {
  windows: TaskWindow[];
  outside: BusyPeriod[];
  selected: RosterStaffTask | null;
  enabled: boolean;
}

export const minuteOfDay = (time: string) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3, 5));
export function clock(minutes: number) {
  const clipped = Math.max(0, Math.min(1439, minutes));
  return [Math.floor(clipped / 60), clipped % 60].map(n => String(n).padStart(2, "0")).join(":");
}

function without(period: TaskPeriod, occupied: TaskPeriod[]): TaskPeriod[] {
  return occupied.reduce<TaskPeriod[]>((free, block) => free.flatMap(part => {
    if (block.start >= part.end || block.end <= part.start) return [part];
    const pieces: TaskPeriod[] = [];
    if (part.start < block.start) pieces.push({ start: part.start, end: block.start });
    if (block.end < part.end) pieces.push({ start: block.end, end: part.end });
    return pieces;
  }), period.start < period.end ? [period] : []);
}

// Day-wide conflicts include separate plans. Only lessons in the visible plans
// determine the employee's first and last shift boundaries for this workspace.
export function taskWindows(plans: DashboardRosterPlan[], day: TaskAvailability, staffId: number, edit?: RosterStaffTask): TaskWindow[] {
  const busy = day.busy.filter(b => b.staffId === staffId && !(edit?.id && b.taskId === edit.id && b.planId === edit.planId));
  const lessons = busy.filter(b => !b.taskId && plans.some(p => p.id === b.planId));
  const rounds = plans.flatMap(p => (p.planning.rounds ?? []).map(r => ({
    planId: p.id, type: r.type, start: r.startTime.slice(0, 5), end: r.endTime.slice(0, 5),
  })));
  const scheduled = plans.flatMap(p => p.planning.sessions.map(s => ({
    start: s.startTime.slice(0, 5), end: s.endTime.slice(0, 5),
  })));
  const work = lessons.length ? lessons : [...rounds, ...scheduled];
  const limits = day.limits.filter(l => l.staffId === staffId);
  const from = Math.max(0, ...limits.map(l => minuteOfDay(l.start)));
  const to = Math.min(1439, ...limits.map(l => minuteOfDay(l.end)));
  const result: TaskWindow[] = [];
  function add(kind: TaskWindow["kind"], start: number, end: number, blocks: TaskPeriod[]) {
    const range = { start: clock(Math.max(from, start)), end: clock(Math.min(to, end)) };
    for (const free of without(range, blocks)) result.push({ ...free, kind, staffId });
  }
  if (work.length) {
    let first = Math.min(...work.map(w => minuteOfDay(w.start)));
    let last = Math.max(...work.map(w => minuteOfDay(w.end)));
    // Include adjacent reception and departure in a shift. A lunch or welcome
    // at a school where this employee doesn't teach doesn't reserve their time.
    const breaks = rounds.filter(r => r.type !== "round" && (!lessons.length || lessons.some(l => l.planId === r.planId)));
    for (const r of breaks) {
      if (r.type === "welcome" && minuteOfDay(r.end) === first) first = minuteOfDay(r.start);
      if (r.type === "departure" && minuteOfDay(r.start) === last) last = minuteOfDay(r.end);
    }
    const blocked = [...busy, ...breaks];
    add("Vooraf", first - 60, first, blocked);
    add(lessons.length ? "Tussenuur" : "Vrij", first, last, blocked);
    add("Na afloop", last, last + 60, blocked);
  } else {
    add("Vrij", 0, 1439, busy);
  }
  // Existing work outside the suggested hours must remain editable.
  if (edit?.id && edit.staffId === staffId && !result.some(w => w.start <= edit.startTime && w.end >= edit.endTime)) {
    add("Huidige tijd", minuteOfDay(edit.startTime), minuteOfDay(edit.endTime), busy);
  }
  return result.sort((a, b) => a.start.localeCompare(b.start));
}
