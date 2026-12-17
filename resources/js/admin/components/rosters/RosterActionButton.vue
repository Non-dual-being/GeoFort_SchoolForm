<script setup lang="ts">
import { ref, useId } from "vue";
import { LoaderCircle, LockKeyhole } from "lucide-vue-next";

const props = withDefaults(defineProps<{
  reason?: string;
  busy?: boolean;
  primary?: boolean;
  pressed?: boolean;
}>(), { pressed: undefined });
const emit = defineEmits<{ click: [] }>();
const hint = useId();
const dismissed = ref(false);
function activate() {
  if (!props.reason && !props.busy) emit("click");
}
</script>

<template>
  <span class="roster-action" @pointerenter="dismissed = false" @focusin="dismissed = false" @keydown.esc="dismissed = true">
    <button type="button" class="roster-action__button" :class="{ 'is-primary': primary || pressed }"
      :aria-pressed="pressed" :aria-disabled="Boolean(reason || busy)" :aria-busy="busy || undefined"
      :aria-describedby="reason ? hint : undefined" @click="activate">
      <LoaderCircle v-if="busy" class="spinner" :size="16" aria-hidden="true" />
      <LockKeyhole v-else-if="reason" :size="15" aria-hidden="true" />
      <slot />
    </button>
    <span v-if="reason" :id="hint" role="tooltip" class="roster-action__hint" :class="{ dismissed }">{{ reason }}</span>
  </span>
</template>

<style scoped>
.roster-action { display: inline-flex; position: relative; min-width: 0; align-self: stretch; }
.roster-action .roster-action__button {
  background: white; border: 1px solid #b1c5e1; border-radius: .65rem; color: #122e60;
  padding: .65rem .95rem; min-height: 44px; width: 100%; font: inherit; font-size: .94rem;
  font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; justify-content: center;
  gap: .42rem; transition: background .15s, border-color .15s, box-shadow .15s;
}
.roster-action .roster-action__button.is-primary { background: #102858; border-color: #102858; color: white; }
.roster-action .roster-action__button[aria-disabled=true] {
  background: #edf1f6; color: #53647a; border-color: #d3dce8; box-shadow: none; cursor: not-allowed;
}
.roster-action .roster-action__button[aria-disabled=false]:hover {
  background: #ebf3ff; border-color: #2f64b3; box-shadow: 0 0 0 3px #336cc41c;
}
.roster-action .roster-action__button.is-primary[aria-disabled=false]:hover { background: #1d4588; }
.roster-action .roster-action__button[aria-disabled=true]:hover { border-color: #899db8; }
.roster-action .roster-action__button:focus-visible { outline: 3px solid #4680d3; outline-offset: 3px; }
.roster-action__hint {
  position: absolute; z-index: 20; bottom: calc(100% + .5rem); right: 0; width: max-content;
  max-width: min(17rem, 78vw); padding: .65rem .85rem; border-radius: .55rem;
  background: #102454; color: white; font-size: .86rem; line-height: 1.45; font-weight: 500;
  opacity: 0; pointer-events: none; box-shadow: 0 5px 16px #10245422;
}
.roster-action:is(:hover, :focus-within) .roster-action__hint:not(.dismissed) { opacity: 1; pointer-events: auto; }
.roster-action__hint::before { content: ""; position: absolute; inset: 100% 0 -.55rem; }
.roster-action:first-child .roster-action__hint, .admin-roster-workspace-bar__mode .roster-action__hint { left: 0; right: auto; }
.spinner { animation: roster-spin 1s linear infinite; }
@keyframes roster-spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
@media (max-width: 640px) {
  .roster-action__hint { max-width: min(15rem, 70vw); }
  .admin-roster-workspace-bar__mode .roster-action__hint { left: auto; right: 0; max-width: min(13rem, 58vw); }
}
</style>
