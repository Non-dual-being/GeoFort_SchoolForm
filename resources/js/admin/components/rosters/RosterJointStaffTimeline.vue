<script setup lang="ts">
import {computed, ref, watch} from 'vue';
import {Pencil, Plus} from 'lucide-vue-next';
import {minuteOfDay, type TaskGrid, type TaskWindow} from '../../services/rosterTaskWindows';
import {rosterModulesForSchool} from '../../utils/rosterPresentation';
import RosterStaffLetter from './RosterStaffLetter.vue';
import type {DashboardRosterPlan} from '../../types/roster';
const props=defineProps<{plans:DashboardRosterPlan[];letters:Record<number,string>;approved:number[];taskGrid?:TaskGrid}>();
const emit=defineEmits<{createTask:[time:TaskWindow];editTask:[id:number]}>();
function textColor(color:string) {
  const hex = color.replace('#','');
  if (!/^[0-9a-f]{6}$/i.test(hex)) return '#111827';
  const rgb = [0,2,4].map(i => parseInt(hex.slice(i,i+2),16));
  return rgb[0]!*0.299 + rgb[1]!*0.587 + rgb[2]!*0.114 > 145 ? '#111827' : '#ffffff';
}
interface Assignment { key:string; planId:number; sessionId:number; groupId:number; staffId:number; name:string; school:number; schoolName:string; start:string; end:string; module:string; label:string; color:string; cook:boolean; groups:string[] }
const assignments = computed(() => {
  const rows = new Map<string, Assignment>();
  props.plans.forEach((plan, index) => {
    for (const task of plan.planning.staffTasks ?? []) {
      const key = 'task:' + task.id;
      const name = plan.planning.staffCatalog.find(p => p.id === task.staffId)?.name ?? 'Medewerker ' + task.staffId;
      rows.set(key, { key, planId: plan.id, sessionId: -task.id, groupId: 0, staffId: task.staffId,
        name, school: index + 1, schoolName: plan.school.name, start: task.startTime, end: task.endTime,
        module: '__task', label: 'Taak · ' + task.label, color: '#bde9dc', cook: false, groups: [] });
    }
    for (const session of plan.planning.sessions) {
      const people = new Map<number, { name:string; groups:Set<string>; groupIds:Set<number>; cook:boolean }>();
      session.groupIds.forEach((groupId, g) => {
        const kind = session.groupSupervision?.find(item => item.groupId === groupId)?.kind;
        const specific = session.groupStaffAssignments?.find(item => item.groupId === groupId)?.staffAssignments ?? [];
        const staff = kind === 'open' || kind === 'school' ? [] : kind === 'staff' ? specific : specific.length ? specific : session.staffAssignments;
        for (const person of staff) {
          const row = people.get(person.id) ?? { name:person.name, groups:new Set<string>(), groupIds:new Set<number>(), cook:false };
          row.groupIds.add(groupId); row.groups.add(plan.groups.find(group => group.id === groupId)?.label ?? session.groupLabels[g] ?? `Groep ${groupId}`); people.set(person.id,row);
        }
      });
      const cookId = session.moduleKey === 'Voedsel-Innovatie' ? (session.cookStaffId ?? plan.planning.staffingSettings.cookStaffId) : null;
      if (cookId !== null) people.set(cookId,{ name:plan.planning.staffCatalog.find(p => p.id === cookId)?.name ?? `Kok #${cookId}`, groups:new Set(session.groupLabels),groupIds:new Set(session.groupIds),cook:true });
      for (const [staffId, person] of people) {
        const key = `${plan.id}:${staffId}:${session.startTime}:${session.endTime}:${session.moduleKey}:${person.cook}`;
        const row = rows.get(key) ?? { key,planId:plan.id,sessionId:session.id,groupId:[...person.groupIds][0]!,staffId,name:person.name,school:index+1,schoolName:plan.school.name,start:session.startTime.slice(0,5),end:session.endTime.slice(0,5),module:session.moduleKey,label:session.moduleLabel,color:session.color,cook:person.cook,groups:[] };
        row.groups = [...new Set([...row.groups,...person.groups])]; rows.set(key,row);
      }
    }
  });
  return [...rows.values()];
});
const schoolAssignments = computed(() => props.plans.flatMap((plan, index) =>
  rosterModulesForSchool(plan.planning.sessions, plan.groups).map(module => ({
    ...module, key: `${plan.id}:${module.key}`, planId: plan.id, school: index + 1,
    start: module.startTime.slice(0, 5), end: module.endTime.slice(0, 5),
  })),
));
const schoolColumns = computed(() => props.plans.flatMap((plan, index) =>
  schoolAssignments.value.some(item => item.planId === plan.id)
    ? [{id: plan.id, name: plan.school.name, school: index + 1}] : [],
));
function schoolCell(planId: number, start: string, end: string) {
  return schoolAssignments.value.filter(item => item.planId === planId && item.start < end && item.end > start);
}
const schoolBlocks = computed(() => props.plans.flatMap(plan =>
  (plan.planning.rounds ?? []).filter(block => block.type !== 'round')
    .map((block, index) => ({...block, key: `${plan.id}:${index}`, planId: plan.id, start: block.startTime.slice(0,5), end: block.endTime.slice(0,5)})),
));
function schoolNeutralCell(planId: number, start: string, end: string) {
  return schoolCell(planId, start, end).length ? []
    : schoolBlocks.value.filter(item => item.planId === planId && item.start < end && item.end > start);
}
const staff = computed(() => {
  const members = new Map(assignments.value.filter(row => row.sessionId !== -(props.taskGrid?.selected?.id ?? 0))
    .map(row => [row.staffId,{id:row.staffId,name:row.name}]));
  if (props.taskGrid) {
    for (const p of props.plans) {
      for (const person of p.planning.staffCatalog) {
        if (p.planning.selectedStaffIds.includes(person.id) || person.id === props.taskGrid.selected?.staffId)
          members.set(person.id, {id:person.id,name:person.name});
      }
    }
  }
  return [...members.values()].sort((a,b) => a.name.localeCompare(b.name,'nl'));
});
// These are school timetable blocks, not additional staff assignments. A lesson at
// either school always takes precedence over a school break/welcome for that person.
const neutralBlocks = computed(() => props.plans.flatMap((plan,index) => {
  const people = [...new Map(assignments.value.filter(row => row.school === index+1 && row.module !== '__task').map(row => [row.staffId,row])).values()];
  return (plan.planning.rounds ?? []).filter(block => block.type !== 'round').flatMap((block,i) => people.map(person => ({
    key:`neutral:${plan.id}:${i}:${person.staffId}`, staffId:person.staffId, school:index+1, schoolName:plan.school.name,
    start:block.startTime.slice(0,5), end:block.endTime.slice(0,5), label:block.label,
  })));
}));
function neutralCell(id:number,start:string,end:string) {
  if (cell(id,start,end).length) return [];
  const merged = new Map<string,{key:string; label:string; schools:number[]}>();
  for (const row of neutralBlocks.value.filter(row => row.staffId === id && row.start < end && row.end > start)) {
    const key = row.label.trim().toLocaleLowerCase('nl');
    const item = merged.get(key) ?? {key,label:row.label,schools:[]};
    if (!item.schools.includes(row.school)) item.schools.push(row.school);
    merged.set(key,item);
  }
  return [...merged.values()];
}
const offers = computed(() => {
  const people = new Set(staff.value.map(p => p.id));
  if (!props.plans.some(p => p.planning.sessions.length || p.planning.rounds?.length)) return [];
  return (props.taskGrid?.windows ?? []).filter(w => people.has(w.staffId));
});
const external = computed(() => {
  const people = new Set(staff.value.map(p => p.id));
  const bounds = [...assignments.value, ...offers.value, ...schoolBlocks.value];
  const starts = bounds.map(b => b.start).sort();
  const ends = bounds.map(b => b.end).sort();
  return (props.taskGrid?.outside ?? []).filter(b => people.has(b.staffId) && b.start < ends.at(-1)! && b.end > starts[0]!)
    .map(b => ({...b, start: b.start < starts[0]! ? starts[0]! : b.start, end: b.end > ends.at(-1)! ? ends.at(-1)! : b.end}));
});
const draft = computed(() => {
  const task = props.taskGrid?.selected;
  return task ? { start: task.startTime, end: task.endTime, school:props.plans.findIndex(p=>p.id===task.planId)+1, label: task.label.trim() || "Nieuwe taak", staffId:task.staffId } : null;
});
const table = ref<HTMLElement>();
// Keep a proposed task in view without scrolling the page away from its editor.
watch(() => [draft.value?.staffId, draft.value?.start, draft.value?.end].join('|'), () => {
  const panel = table.value;
  const target = panel?.querySelector<HTMLElement>('.task-preview');
  if (!panel || !target) return;
  const bounds = panel.getBoundingClientRect();
  const cell = target.getBoundingClientRect();
  const header = panel.querySelector('thead')?.offsetHeight ?? 0;
  const time = panel.querySelector('th')?.offsetWidth ?? 0;
  if (cell.top < bounds.top + header || cell.bottom > bounds.bottom)
    panel.scrollTop += cell.top - bounds.top - header - 16;
  if (cell.left < bounds.left + time || cell.right > bounds.right)
    panel.scrollLeft += cell.left - bounds.left - time - 16;
}, {flush:'post'});
type Slice = { start:string; end:string };
function available(id:number, slot:Slice) {
  return offers.value.find(w => w.staffId===id && w.start<=slot.start && w.end>=slot.end);
}
function occupiedElsewhere(id:number, slot:Slice) {
  return external.value.some(b => b.staffId===id && b.start<slot.end && b.end>slot.start);
}
function isPreview(id:number, slot:Slice) {
  const task = draft.value;
  return task && id===task.staffId && task.start<slot.end && task.end>slot.start;
}
function canEdit(item:Assignment) {
  return item.module==='__task' && props.taskGrid?.enabled && !props.approved.includes(item.staffId)
    && props.plans.some(p=>p.id===item.planId && p.status==='concept');
}
function choose(person:number, slot:Slice) {
  const w = available(person,slot);
  if (props.taskGrid?.enabled && w) emit('createTask', w);
}
function freeKey(id:number,slot:Slice) {
  if (isPreview(id,slot)) return 'preview';
  if (occupiedElsewhere(id,slot)) return 'other';
  const w = available(id,slot);
  return w ? 'free:'+w.start+':'+w.end : '';
}
const slots = computed(() => {
  const points = [...new Set([...assignments.value,...schoolAssignments.value,...neutralBlocks.value,...schoolBlocks.value,...offers.value,...external.value,...(draft.value?[draft.value]:[])].flatMap(row => [row.start,row.end]))].sort();
  return points.slice(0,-1).map((start,i) => ({start,end:points[i+1]!}));
});
function cell(id:number,start:string,end:string) { return assignments.value.filter(row => row.sessionId !== -(props.taskGrid?.selected?.id ?? 0) && row.staffId===id && row.start<end && row.end>start); }
// Merge only slices of the same stored assignment, never adjacent separate lessons.
const spans = computed(() => {
  const result = new Map<number, number[]>();
  for (const person of staff.value) {
    const values = slots.value.map(slot => cell(person.id, slot.start, slot.end).map(item => item.key).sort().join('|') || freeKey(person.id,slot));
    const sizes = values.map(() => 1);
    for (let i = 0; i < values.length; i++) {
      if (!values[i]) continue;
      let end = i + 1;
      while (end < values.length && values[end] === values[i]) { sizes[end] = 0; end++; }
      sizes[i] = end - i;
      i = end - 1;
    }
    result.set(person.id, sizes);
  }
  return result;
});
const schoolSpans = computed(() => {
  const result = new Map<number, number[]>();
  for (const school of schoolColumns.value) {
    const values = slots.value.map(slot => schoolCell(school.id, slot.start, slot.end).map(item => item.key).sort().join('|'));
    const sizes = values.map(() => 1);
    for (let i = 0; i < values.length; i++) {
      if (!values[i]) continue;
      let end = i + 1;
      while (end < values.length && values[end] === values[i]) { sizes[end] = 0; end++; }
      sizes[i] = end - i;
      i = end - 1;
    }
    result.set(school.id, sizes);
  }
  return result;
});
</script>
<template>
    <section class="admin-card joint-overview" aria-labelledby="joint-teachers-title">
      <header class="timeline-header"><h2 id="joint-teachers-title">{{plans.length===1?'Docentenrooster':'Gezamenlijk docentenrooster'}}</h2><slot name="actions" /></header>
      <slot name="planner" />
      <p v-if="!taskGrid">Alleen bekijken · {{plans.length===1?'dit overzicht volgt de wijzigingen in het lesrooster hierboven.':'beide scholen op één tijdlijn. Dit overzicht volgt de wijzigingen in de lesroosters hierboven.'}}</p>
      <p v-if="!staff.length && !schoolColumns.length && !taskGrid">Er zijn nog geen docenten ingeroosterd. Kies Team samenstellen om te beginnen.</p>
      <div v-else-if="slots.length && (staff.length || schoolColumns.length)" ref="table" class="joint-overview__table" tabindex="0" role="region" :aria-label="plans.length===1?'Docentenrooster':'Docentenrooster voor beide scholen'">
        <table><thead><tr><th scope="col">Tijd</th><th v-for="person in staff" :key="person.id" scope="col" :class="{'task-column':draft?.staffId === person.id}"><RosterStaffLetter v-if="letters[person.id]" :letter="letters[person.id]" :name="person.name" :approved="approved.includes(person.id)" /> {{ person.name }}<small v-if="approved.includes(person.id)" class="joint-overview__approved">Goedgekeurd · vast</small></th><th v-for="school in schoolColumns" :key="`school-${school.id}`" scope="col" class="joint-overview__school-heading">Schoolbegeleiding<small>{{ school.name }}</small></th></tr></thead>
          <tbody><tr v-for="(slot, slotIndex) in slots" :key="slot.start"><th scope="row" :class="{ 'joint-overview__neutral-time': ![...assignments,...schoolAssignments].some(row => row.start < slot.end && row.end > slot.start) }">{{ slot.start }}–{{ slot.end }}</th>
            <template v-for="person in staff" :key="person.id">
            <td v-if="spans.get(person.id)?.[slotIndex]" :data-staff-id="person.id" :data-start="slot.start" :rowspan="spans.get(person.id)?.[slotIndex]" :style="(spans.get(person.id)?.[slotIndex] ?? 1) > 1 && cell(person.id,slot.start,slot.end).length === 1 ? { backgroundColor: cell(person.id,slot.start,slot.end)[0]?.color } : undefined">
              <div v-if="isPreview(person.id,slot)" class="task-preview">
                <small>Voorbeeld <template v-if="plans.length>1">· School {{draft?.school}} </template>· {{draft?.start}}–{{draft?.end}}</small>
                <strong>{{ draft?.label }}</strong>
              </div>
              <template v-else-if="cell(person.id,slot.start,slot.end).length">
                <template v-for="item in cell(person.id,slot.start,slot.end)" :key="item.key">
                  <button v-if="canEdit(item)" type="button" class="joint-overview__assignment task-saved"
                    :class="`joint-overview__assignment--${item.school}`" @click="emit('editTask', -item.sessionId)">
                    <strong v-if="plans.length>1">[School {{ item.school }}]</strong>
                    <span>{{ item.label }} <Pencil :size="14" aria-hidden="true" /></span>
                  </button>
                  <div v-else class="joint-overview__assignment" :class="`joint-overview__assignment--${item.school}`" :style="{ backgroundColor:item.color, color:textColor(item.color) }">
                    <strong v-if="plans.length>1">[School {{ item.school }}]</strong><span>{{ item.cook ? 'Kok · ' : '' }}{{ item.label }}</span><small v-if="item.groups.length">{{ item.groups.map(group => `(${group.replace(/^Groep\s+(\d+)$/i, 'Groep$1')})`).join(' ') }}</small>
                  </div>
                </template>
              </template>
              <span v-else-if="occupiedElsewhere(person.id,slot)" class="joint-overview__free">Bezet in ander rooster</span>
              <template v-else-if="available(person.id,slot)">
                <button v-if="taskGrid?.enabled" class="task-offer" type="button" :class="{'task-offer--gap':available(person.id,slot)?.kind==='Tussenuur'}"
                  :aria-label="`Taak toevoegen voor ${person.name} · ${available(person.id,slot)?.kind} ${available(person.id,slot)?.start}–${available(person.id,slot)?.end}`"
                  @click="choose(person.id,slot)">
                  <Plus :size="17" aria-hidden="true" /> {{ available(person.id,slot)?.kind }}
                  <small>{{ minuteOfDay(available(person.id,slot)!.end) - minuteOfDay(available(person.id,slot)!.start) }} min</small>
                </button>
                <span v-else class="joint-overview__free">{{ available(person.id,slot)?.kind }}</span>
              </template>
              <template v-else-if="neutralCell(person.id,slot.start,slot.end).length">
                <div v-for="item in neutralCell(person.id,slot.start,slot.end)" :key="item.key" class="joint-overview__assignment joint-overview__neutral" :class="item.schools.length > 1 ? 'joint-overview__assignment--shared' : `joint-overview__assignment--${item.schools[0]}`">
                  <strong v-if="plans.length>1">{{ item.schools.map(school => `[School ${school}]`).join(' · ') }}</strong><span>{{ item.label }}</span>
                </div>
              </template>
              <span v-else-if="taskGrid" class="joint-overview__empty" aria-label="Geen beschikbaar tijdvak">—</span>
              <span v-else class="joint-overview__free">Vrij</span>
            </td>
            </template>
            <template v-for="school in schoolColumns" :key="`school-${school.id}`">
              <td v-if="schoolSpans.get(school.id)?.[slotIndex]" :rowspan="schoolSpans.get(school.id)?.[slotIndex]" class="joint-overview__school-cell">
                <div v-for="item in schoolCell(school.id,slot.start,slot.end)" :key="item.key" class="joint-overview__assignment" :class="`joint-overview__assignment--${school.school}`" :style="{backgroundColor:item.color,color:textColor(item.color)}">
                  <span>{{ item.moduleLabel }}</span><small>{{ item.groupLabels.map(group => `(${group})`).join(' ') }}</small>
                </div>
                <div v-for="item in schoolNeutralCell(school.id,slot.start,slot.end)" :key="item.key" class="joint-overview__assignment joint-overview__neutral" :class="`joint-overview__assignment--${school.school}`">{{ item.label }}</div>
                <span v-if="!schoolCell(school.id,slot.start,slot.end).length && !schoolNeutralCell(school.id,slot.start,slot.end).length" class="joint-overview__empty">—</span>
              </td>
            </template>
          </tr></tbody>
        </table>
      </div>
      <slot name="tasks" />
    </section>
</template>
<style scoped>

.joint-overview { display:grid; gap:1rem; min-width:0; }
.joint-overview__actions { display:flex; flex-wrap:wrap; gap:1rem; margin-top:1.25rem; align-items:center; }
.joint-overview__free { display:block; background:#eef0f2; color:#4b5563; padding:.75rem; border-radius:.35rem; }
.joint-overview__neutral { background:#fff; color:#374151; }
.joint-overview__manage { min-width:0; }
.joint-overview__schools { display:grid; grid-template-columns:minmax(0,1fr); gap:1rem; }
.joint-overview__school { min-width:0; overflow:hidden; }
.joint-overview__table { overflow:auto; margin-top:1rem; max-height:42rem; }
.joint-overview table { border-collapse:collapse; width:100%; }
.joint-overview th,.joint-overview td { padding:.65rem; border:1px solid var(--admin-border); vertical-align:top; text-align:left; }
.joint-overview thead th { position:sticky; top:0; background:var(--admin-surface-soft); z-index:1; }
.joint-overview tbody th { white-space:nowrap; background:#dfe8f5; }
.joint-overview td { min-width:13rem; }
.joint-overview td[rowspan]:not([rowspan="1"]) { vertical-align:middle; }
.joint-overview__assignment { display:grid; gap:.25rem; border-left:5px solid #374151; border-radius:.35rem; padding:.6rem; margin-bottom:.4rem; }
.joint-overview__assignment--2 { border-color:#9ca3af; }
.joint-overview__assignment--shared { border-left:0; position:relative; padding-left:calc(.6rem + 5px); }
.joint-overview__assignment--shared::before { content:''; position:absolute; left:0; top:0; bottom:0; width:5px; border-radius:.35rem 0 0 .35rem; background:linear-gradient(to bottom,#374151 0 50%,#9ca3af 50% 100%); }
.joint-overview .joint-overview__neutral-time { background:#fff; }
@media(max-width:900px) { .joint-overview__schools { grid-template-columns:1fr; } }

.joint-overview__school-heading small{display:block;margin-top:.4rem;font-weight:400}
.joint-overview__school-cell{background:var(--admin-surface-soft)}
.joint-overview__empty{color:#667085}
.joint-overview__approved{display:block;margin-top:.4rem;color:#34577e;font-weight:500}

.timeline-header { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.7rem; }
.timeline-header h2 { margin:0; }
.joint-overview .joint-overview__table { margin-top:0; }
.joint-overview th:first-child { position:sticky; left:0; z-index:1; font-variant-numeric:tabular-nums; }
.joint-overview thead th:first-child { z-index:2; }
.joint-overview thead .task-column { background:#d7e7ff; box-shadow:inset 0 -3px #3367ad; }
.joint-overview .task-offer, .joint-overview .task-saved, .task-preview {
  width:100%; min-height:2.9rem; padding:.62rem; font:inherit; font-size:.92rem;
  border-radius:.45rem; text-align:left; overflow-wrap:anywhere; cursor:pointer;
}
.joint-overview .task-offer {
  display:flex; align-items:center; gap:.35rem; background:#f6f9ff; color:#244e85;
  border:1px dashed #90acd0; font-weight:600;
}
.task-offer small { font-size:.79rem; margin-left:auto; font-weight:500; }
.joint-overview .task-offer--gap { color:#103c7a; background:#e2edff; border-color:#4b79bd; }
.joint-overview .task-saved { margin:0; background:#bde9dc; color:#133d39; border-block:0; border-right:0; }
.joint-overview .task-saved svg { vertical-align:middle; }
.task-preview { display:grid; gap:.25rem; border:2px dashed #237867; background:#e0f6ef; color:#15463c; cursor:default; }
.joint-overview button:hover, .joint-overview button:focus-visible { outline:2px solid #4779bb; outline-offset:2px; }
@media(max-width:700px) {
  .joint-overview th,.joint-overview td { padding:.35rem; }
  .joint-overview tbody th { font-size:.78rem; }
  .joint-overview td { min-width:11.5rem; }
}
</style>
