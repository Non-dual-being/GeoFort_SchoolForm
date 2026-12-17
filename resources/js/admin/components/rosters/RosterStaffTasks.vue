<script setup lang="ts">
import { computed, inject, nextTick, ref, watch } from "vue";
import { Plus, Pencil, Trash2, X } from "lucide-vue-next";
import { adminBootstrapKey } from "../../types/admin";
import type { DashboardRosterPlan, RosterStaffTask } from "../../types/roster";
import { changeRosterStaffTask, rosterTaskAvailability } from "../../services/dashboardRosterApi";
import { taskWindows, minuteOfDay, clock, type TaskAvailability, type TaskWindow } from "../../services/rosterTaskWindows";
import RosterJointStaffTimeline from "./RosterJointStaffTimeline.vue";

const props = defineProps<{ plans: DashboardRosterPlan[]; disabled?: boolean; approved?: number[]; letters?: Record<number, string> }>();
const emit = defineEmits<{ changed: [] }>();
const token = inject(adminBootstrapKey)?.rosterStaffTaskCsrfToken;
const editable = computed(() => props.plans.filter(p => p.status === "concept"));
const rows = computed(() => props.plans.flatMap(plan => (plan.planning.staffTasks ?? []).map(task => ({
  ...task, school: plan.school.name, editable: plan.status === "concept",
  name: plan.planning.staffCatalog.find(m => m.id === task.staffId)?.name ?? "Onbekende medewerker",
}))).sort((a, b) => a.startTime.localeCompare(b.startTime) || a.name.localeCompare(b.name, "nl")));
const form = ref<RosterStaffTask | null>(null);
const description = ref<HTMLInputElement>();
const deleting = ref<number | null>(null);
const error = ref("");
const saving = ref(false);
const day = ref<TaskAvailability | null>(null);
const loading = ref(false);
const retry = ref(0);
const loadError = ref("");
const approvedIds = computed(() => [...new Set([...(props.approved ?? []), ...(day.value?.approved ?? [])])]);
const enabled = computed(() => !!day.value && !props.disabled && !saving.value && !!token);
const catalog = computed(() => editable.value[0]?.planning.staffCatalog.filter(m => m.isActive)
  .sort((a, b) => a.name.localeCompare(b.name, "nl")) ?? []);
const active = computed(() => new Set(catalog.value.filter(m => !approvedIds.value.includes(m.id)).map(m => m.id)));
const windows = computed(() => {
  const availability = day.value;
  return availability && !props.disabled ? [...active.value].flatMap(id => taskWindows(props.plans, availability, id)) : [];
});
const outside = computed(() => day.value?.busy.filter(b => !props.plans.some(p => p.id === b.planId)) ?? []);
const original = computed(() => rows.value.find(r => r.id === form.value?.id));
function choicesFor(id: number) {
  if (!day.value || !active.value.has(id)) return [];
  return original.value?.staffId === id ? taskWindows(props.plans, day.value, id, original.value) : windows.value.filter(w => w.staffId === id);
}
const choices = computed(() => choicesFor(form.value?.staffId ?? 0));
const chosen = ref<TaskWindow | null>(null);
const validTime = computed(() => {
  const f = form.value;
  const w = chosen.value;
  return !!f && !!w && w.start <= f.startTime && f.startTime < f.endTime && f.endTime <= w.end
    && choices.value.some(option => option.start === w.start && option.end === w.end);
});
const preview = computed(() => validTime.value && enabled.value ? form.value : null);
const gapCount = computed(() => new Set(windows.value.filter(w => w.kind === "Tussenuur").map(w => w.staffId)).size);
const hasSchedule = computed(() => props.plans.some(p => p.planning.sessions.length || p.planning.rounds?.length));
function close() {
  form.value = null;
  deleting.value = null;
  chosen.value = null;
  error.value = "";
}
watch([() => props.plans.map(p => [p.id, p.revision, p.status].join(":")).join("|"), retry], async (_, __, onCleanup) => {
  close();
  day.value = null;
  loadError.value = "";
  const target = editable.value[0];
  if (!target || !token) return;
  const controller = new AbortController();
  onCleanup(() => controller.abort());
  loading.value = true;
  try {
    const result = await rosterTaskAvailability(target.id, target.revision, token, controller.signal);
    if (!controller.signal.aborted) day.value = result;
  } catch (e) {
    if (!controller.signal.aborted) loadError.value = e instanceof Error ? e.message : "Beschikbaarheid kon niet worden opgehaald.";
  } finally {
    if (!controller.signal.aborted) loading.value = false;
  }
}, { immediate: true });

function selectTime(w?: TaskWindow) {
  if (!form.value) return;
  chosen.value = w ?? null;
  form.value.startTime = w?.start ?? "";
  form.value.endTime = w?.end ?? "";
  if (!hasSchedule.value && w && w.start <= "09:00" && w.end >= "10:00") {
    form.value.startTime = "09:00";
    form.value.endTime = "10:00";
  }
  error.value = "";
}
function selectPerson() {
  const options = choices.value;
  const f = form.value;
  const sameTime = options.find(w => f && w.start <= f.startTime && w.end >= f.endTime);
  if (sameTime) chosen.value = sameTime;
  else selectTime(options.find(w => w.kind === "Tussenuur") ?? options[0]);
}
function minutes(start: string, end: string) {
  return Array.from({ length: minuteOfDay(end) - minuteOfDay(start) }, (_, i) => minuteOfDay(start) + i);
}
async function edit(task?: RosterStaffTask, time?: TaskWindow) {
  if (!enabled.value || (task && approvedIds.value.includes(task.staffId))) return;
  close();
  const work = day.value?.busy.filter(b => b.staffId === time?.staffId && !b.taskId) ?? [];
  const nearest = time && work.find(b => b.start === time.end || b.end === time.start);
  const school = editable.value.find(p => p.id === nearest?.planId)
    ?? editable.value.find(p => work.some(b => b.planId === p.id)) ?? editable.value[0]!;
  form.value = task ? { ...task } : {
    id: 0, planId: school.id, staffId: time?.staffId ?? 0, label: "", startTime: "", endTime: "",
  };
  if (task) chosen.value = choices.value.find(w => w.start <= task.startTime && w.end >= task.endTime) ?? null;
  else if (time) selectTime(time);
  await nextTick();
  description.value?.focus({ preventScroll: true });
  description.value?.closest("form")?.scrollIntoView({ block: "nearest" });
}
function editFromGrid(id: number) {
  const row = rows.value.find(r => r.id === id && r.editable);
  if (row && !form.value) void edit(row);
}

async function submit(task: RosterStaffTask, remove = false) {
  if (!token || !enabled.value || (!remove && !validTime.value)) return;
  const target = editable.value.find(p => p.id === task.planId);
  if (!target) return;
  const base = { planId: target.id, expectedRevision: target.revision };
  error.value = "";
  if (!remove && (task.endTime <= task.startTime || !task.label.trim() || !task.staffId)) {
    error.value = "Kies een medewerker, vul een taak in en kies een eindtijd na de begintijd.";
    return;
  }
  saving.value = true;
  try {
    await changeRosterStaffTask(remove ? { ...base, action: "delete", taskId: task.id } : {
      ...base, action: "save", taskId: task.id || null, staffId: task.staffId,
      label: task.label.trim(), startTime: task.startTime, endTime: task.endTime,
    }, token);
    form.value = null;
    deleting.value = null;
    emit("changed");
  } catch (e) {
    error.value = e instanceof Error ? e.message : "De taak kon niet worden opgeslagen.";
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <RosterJointStaffTimeline :plans="plans" :letters="letters ?? {}" :approved="approvedIds"
    :task-grid="editable.length ? { windows, outside, selected: preview, enabled: enabled && !form && !deleting } : undefined"
    @create-task="edit(undefined, $event)" @edit-task="editFromGrid">
    <template v-if="editable.length" #actions>
      <button v-if="!form" type="button" class="task-btn primary" :disabled="!enabled" @click="edit()">
        <Plus :size="17" aria-hidden="true" /> Taak toevoegen
      </button>
    </template>
    <template v-if="editable.length" #planner>
      <div class="staff-tasks">
        <p v-if="disabled" role="status">Pas eerst de roosterwijzigingen toe of maak ze ongedaan.</p>
        <p v-else-if="!token" role="alert">Laad de pagina opnieuw om taken te beheren.</p>
        <p v-else-if="loading" role="status">Beschikbaarheid controleren…</p>
        <p v-else-if="loadError" role="alert">{{ loadError }} <button type="button" class="task-btn" @click="retry++">Opnieuw proberen</button></p>
        <div v-else-if="!form" class="task-guide">
          <strong v-if="hasSchedule">{{ gapCount ? gapCount + (gapCount === 1 ? ' medewerker met een tussenuur' : ' medewerkers met een tussenuur') : 'Geen vrije tussenuren' }}</strong>
          <span>{{hasSchedule ? 'Kies een vrij vak voor een taak. Je kunt ook tot een uur voor of na de inzet plannen.' : 'Voeg een taak toe voor een medewerker. Er staan nog geen lessen in dit rooster.'}}</span>
        </div>
        <form v-if="form" @submit.prevent="submit(form)">
          <header><h3>{{ form.id ? "Taak wijzigen" : "Taak toevoegen" }}</h3>
            <button type="button" class="task-btn" aria-label="Taak sluiten" :disabled="saving" @click="close"><X :size="17" aria-hidden="true" /></button>
          </header>
          <div class="fields">
            <label v-if="plans.length > 1">School
              <select v-model="form.planId" :disabled="Boolean(form.id) || saving">
                <option v-for="p in editable" :key="p.id" :value="p.id">{{ p.school.name }}</option>
              </select>
            </label>
            <label>Medewerker
              <select v-model="form.staffId" required :disabled="saving" @change="selectPerson">
                <option disabled :value="0">Kies een medewerker</option>
                <option v-for="m in catalog" :key="m.id" :value="m.id" :disabled="!choicesFor(m.id).length">
                  {{ m.name }}{{ approvedIds.includes(m.id) ? " · goedgekeurd" : !choicesFor(m.id).length ? " · geen vrije tijd" : "" }}
                </option>
              </select>
            </label>
            <label>Taak<input ref="description" v-model="form.label" maxlength="100" required :disabled="saving" placeholder="Bijv. Dynamische Globe opbouwen" /></label>
          </div>
          <div v-if="choices.length" class="time-options" role="group" aria-label="Beschikbare tijdvakken">
            <button v-for="w in choices" :key="w.start + w.kind" type="button" class="task-btn"
              :aria-pressed="chosen?.start === w.start && chosen?.kind === w.kind" :disabled="saving" @click="selectTime(w)">
              {{ w.kind }} · {{ w.start }}–{{ w.end }}
            </button>
          </div>
          <p v-else-if="form.staffId">Geen vrij tijdvak. Kies een andere medewerker.</p>
          <p v-else>Kies eerst een medewerker om de beschikbare tijden te zien.</p>
          <div class="footer">
            <div v-if="chosen" class="times">
              <template v-if="hasSchedule">
                <label>Van
                  <select v-model="form.startTime" :disabled="saving" @change="form.endTime <= form.startTime && (form.endTime = chosen.end)">
                    <option v-for="t in minutes(chosen.start, chosen.end)" :key="t" :value="clock(t)">{{clock(t)}}</option>
                  </select>
                </label>
                <label>Tot
                  <select v-model="form.endTime" :disabled="saving">
                    <option v-for="t in minutes(form.startTime, chosen.end)" :key="t" :value="clock(t+1)">{{clock(t+1)}}</option>
                  </select>
                </label>
              </template>
              <template v-else>
                <label>Van<input v-model="form.startTime" type="time" :min="chosen.start" :max="chosen.end" :disabled="saving" required /></label>
                <label>Tot<input v-model="form.endTime" type="time" :min="chosen.start" :max="chosen.end" :disabled="saving" required /></label>
              </template>
              <strong v-if="validTime">{{minuteOfDay(form.endTime) - minuteOfDay(form.startTime)}} min</strong>
              <span v-else role="alert">Kies een tijd binnen het vrije vak.</span>
            </div>
            <div class="actions">
              <button type="button" class="task-btn" :disabled="saving" @click="close">Annuleren</button>
              <button type="submit" class="task-btn primary" :disabled="!enabled || !validTime || !form.label.trim()">{{ saving ? "Opslaan…" : "Taak opslaan" }}</button>
            </div>
          </div>
        </form>
        <p v-if="error" role="alert">{{ error }}</p>
      </div>
    </template>
    <template v-if="rows.length && editable.length" #tasks>
      <details class="staff-tasks task-list">
        <summary>Ingeplande taken ({{ rows.length }})</summary>
        <ul v-if="rows.length">
          <li v-for="row in rows" :key="row.id">
            <strong>{{ row.startTime }}–{{ row.endTime }}</strong>
            <span>{{ row.name }}<small v-if="plans.length > 1">{{ row.school }}</small></span>
            <span>{{ row.label }}</span>
            <div v-if="row.editable && !form" class="actions">
              <small v-if="approvedIds.includes(row.staffId)">Goedgekeurd · geef eerst vrij</small>
              <template v-else-if="deleting === row.id">
                <span>Taak verwijderen?</span>
                <button class="task-btn" type="button" :disabled="!enabled" @click="submit(row, true)">Ja, verwijderen</button>
                <button class="task-btn" type="button" :disabled="saving" @click="deleting = null">Annuleren</button>
              </template>
              <template v-else>
                <button class="task-btn" type="button" :disabled="!enabled" @click="edit(row)"><Pencil :size="15" aria-hidden="true" /> Wijzigen</button>
                <button class="task-btn" type="button" :disabled="!enabled" :aria-label="'Verwijder ' + row.label" @click="deleting = row.id"><Trash2 :size="16" aria-hidden="true" /></button>
              </template>
            </div>
          </li>
        </ul>
      </details>
    </template>
  </RosterJointStaffTimeline>
</template>

<style scoped>
.staff-tasks { min-width:0; color:var(--admin-header-bg); }
.task-guide, header, .actions, .times, .footer, .time-options, .task-btn { display:flex; align-items:center; flex-wrap:wrap; gap:.55rem; }
header, .footer { justify-content:space-between; }
h3, p, ul { margin:0; }
.task-guide, p, small { color:#506484; font-size:.91rem; }
.task-guide strong { background:#e4efff; border-radius:.45rem; color:#194782; padding:.45rem .7rem; }
small { display:block; }
[role=alert] { color:#a11b31; }
summary { cursor:pointer; font-weight:600; }
ul { padding:0; }
li { display:grid; grid-template-columns:auto 1fr 1.4fr auto; align-items:center; gap:1rem; border-top:1px solid #d5dfed; padding:.7rem 0; overflow-wrap:anywhere; }
li strong { background:#d7f3ed; color:#17584e; border-radius:.4rem; padding:.4rem; font-variant-numeric:tabular-nums; }
form { display:grid; gap:.85rem; background:var(--admin-surface-soft); padding:1rem; border:1px solid #c5d6ec; border-radius:.7rem; }
.fields { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr)); gap:.8rem; }
label { display:grid; gap:.35rem; font-weight:600; font-size:.91rem; min-width:0; }
input, select, .task-btn { font:inherit; background:white; color:inherit; border:1px solid #aec4df; border-radius:.5rem; min-height:2.55rem; padding:.5rem .75rem; min-width:0; }
input, select { font-weight:400; width:100%; }
.times { align-items:end; }
.times strong { padding:.65rem; font-size:.91rem; }
.task-btn { cursor:pointer; justify-content:center; font-size:.91rem; }
.task-btn.primary, .task-btn[aria-pressed=true] { color:white; background:#123064; border-color:#123064; }
.task-btn:enabled:hover, :focus-visible { outline:2px solid #4779bb; outline-offset:2px; }
.task-btn:disabled { opacity:.55; cursor:not-allowed; }
@media (max-width:800px) { li { grid-template-columns:1fr 1fr; gap:.7rem; } .actions { grid-column:1 / -1; } .times strong { padding-inline:0; } }
</style>
