<script setup lang="ts">
import { computed, inject, nextTick, ref } from "vue";
import { ClipboardList, Plus, Pencil, Trash2 } from "lucide-vue-next";
import { adminBootstrapKey } from "../../types/admin";
import type { DashboardRosterPlan, RosterStaffTask } from "../../types/roster";
import { changeRosterStaffTask } from "../../services/dashboardRosterApi";

const props = defineProps<{ plans: DashboardRosterPlan[]; disabled?: boolean; approved?: number[] }>();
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
const plan = computed(() => editable.value.find(p => p.id === form.value?.planId));
const people = computed(() => (plan.value?.planning.staffCatalog ?? []).filter(m => m.isActive)
  .sort((a, b) => a.name.localeCompare(b.name, "nl")));

async function edit(task?: RosterStaffTask) {
  deleting.value = null;
  error.value = "";
  form.value = task ? { ...task } : {
    id: 0, planId: editable.value[0]!.id, staffId: 0, label: "", startTime: "", endTime: "",
  };
  await nextTick();
  description.value?.focus();
}

async function submit(task: RosterStaffTask, remove = false) {
  if (!token || saving.value || props.disabled) return;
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
  <section class="admin-card staff-tasks" aria-label="Medewerkerstaken">
    <header>
      <h2><ClipboardList :size="21" aria-hidden="true" /> Medewerkerstaken</h2>
      <button v-if="editable.length && !form" type="button" class="primary" :disabled="disabled || saving || !token" @click="edit()">
        <Plus :size="17" aria-hidden="true" /> Taak toevoegen
      </button>
    </header>
    <p>Plan bijvoorbeeld opbouw of opruimen. De tijd telt mee voor personeelsinzet en blijft vrij van lessen.</p>
    <p v-if="disabled" role="status">Pas eerst de roosterwijzigingen toe of maak ze ongedaan.</p>
    <p v-else-if="!token && editable.length" role="alert">Laad de pagina opnieuw om taken te beheren.</p>
    <ul v-if="rows.length">
      <li v-for="row in rows" :key="row.id">
        <strong>{{ row.startTime }}–{{ row.endTime }}</strong>
        <span>{{ row.name }}<small v-if="plans.length > 1">{{ row.school }}</small></span>
        <span>{{ row.label }}</span>
        <div v-if="row.editable && !form" class="actions">
          <small v-if="approved?.includes(row.staffId)">Goedgekeurd · geef eerst vrij</small>
          <template v-else-if="deleting === row.id">
            <span>Taak verwijderen?</span>
            <button type="button" :disabled="disabled || saving" @click="submit(row, true)">Ja, verwijderen</button>
            <button type="button" :disabled="saving" @click="deleting = null">Annuleren</button>
          </template>
          <template v-else>
            <button type="button" :disabled="disabled || saving || !token" @click="edit(row)"><Pencil :size="15" aria-hidden="true" /> Wijzigen</button>
            <button type="button" :disabled="disabled || saving || !token" :aria-label="'Verwijder ' + row.label" @click="deleting = row.id"><Trash2 :size="16" aria-hidden="true" /></button>
          </template>
        </div>
      </li>
    </ul>
    <form v-if="form" @submit.prevent="submit(form)">
      <label v-if="plans.length > 1">School
        <select v-model="form.planId" :disabled="Boolean(form.id) || saving" @change="form.staffId = 0">
          <option v-for="p in editable" :key="p.id" :value="p.id">{{ p.school.name }}</option>
        </select>
      </label>
      <label>Taak<input ref="description" v-model="form.label" maxlength="100" required placeholder="Bijv. Dynamische Globe opbouwen" /></label>
      <label>Medewerker
        <select v-model="form.staffId" required>
          <option disabled :value="0">Kies een medewerker</option>
          <option v-for="m in people" :key="m.id" :value="m.id" :disabled="approved?.includes(m.id)">
            {{ m.name }}{{ approved?.includes(m.id) ? " · goedgekeurd" : "" }}
          </option>
        </select>
      </label>
      <label>Van<input v-model="form.startTime" type="time" required /></label>
      <label>Tot<input v-model="form.endTime" type="time" required /></label>
      <div class="actions">
        <button type="submit" class="primary" :disabled="disabled || saving || !token">{{ saving ? "Opslaan…" : "Taak opslaan" }}</button>
        <button type="button" :disabled="saving" @click="form = null; error = ''">Annuleren</button>
      </div>
    </form>
    <p v-if="error" role="alert">{{ error }}</p>
  </section>
</template>

<style scoped>
.staff-tasks { display: grid; gap: .85rem; color: #102454; }
header, h2, .actions, button { display: flex; align-items: center; flex-wrap: wrap; gap: .5rem; }
header { justify-content: space-between; }
h2, p, ul { margin: 0; }
p, small { color: #506484; }
small { display: block; }
[role=alert] { color: #a11b31; }
ul { padding: 0; }
li { display: grid; grid-template-columns: auto 1fr 1.4fr auto; align-items: center; gap: 1rem; border-top: 1px solid #d5dfed; padding: .7rem 0; overflow-wrap: anywhere; }
li strong { background: #d7f3ed; color: #17584e; border-radius: .4rem; padding: .4rem; font-variant-numeric: tabular-nums; }
form { display: flex; flex-wrap: wrap; align-items: end; gap: .8rem; background: #f2f6fc; padding: 1rem; border-radius: .7rem; }
label { display: grid; gap: .35rem; font-weight: 600; flex: 1 1 14rem; min-width: 0; }
label:has([type=time]) { flex: 1 1 7rem; }
input, select, button { font: inherit; background: white; color: inherit; border: 1px solid #aec4df; border-radius: .5rem; min-height: 2.7rem; padding: .5rem .75rem; min-width: 0; }
input, select { font-weight: 400; width: 100%; }
button { cursor: pointer; justify-content: center; }
.primary { color: white; background: #123064; }
button:enabled:hover, :focus-visible { outline: 2px solid #4779bb; outline-offset: 2px; }
button:disabled { opacity: .55; cursor: not-allowed; }
@media (max-width: 800px) { li { grid-template-columns: 1fr 1fr; gap: .7rem; } .actions { grid-column: 1 / -1; } }
</style>
