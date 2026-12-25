<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { safeThemeValue } from './themeEditor'
import { colorCss, gradientCss, parseGradient, pickerColor, type GradientStop } from './themePaint'

const props = defineProps<{ modelValue: string; accent: string; gradient: boolean; color: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [css: string] }>()
const bar = ref<HTMLElement>()
const selected = ref(0)
const isGradient = computed(() => props.gradient && /gradient\(/i.test(props.modelValue))
const paint = computed(() => isGradient.value && safeThemeValue(props.modelValue) ? parseGradient(props.modelValue) : null)
const point = computed(() => paint.value?.stops[selected.value])
const current = computed(() => point.value?.color ?? props.modelValue)
const picker = computed(() => pickerColor(current.value))
const opacity = computed(() => Math.round((picker.value?.alpha ?? 1) * 1000) / 10)
watch(paint, value => {
  if (value && selected.value >= value.stops.length) selected.value = 0
})

let solid: string | undefined
let gradientCssDraft: string | undefined
// A paste in the CSS field or a JSON edit can also switch modes.
watch(() => props.modelValue, (css, previous) => {
  if (!props.gradient) return
  if (/gradient\(/i.test(previous)) gradientCssDraft = previous
  else solid = previous
})

function switchMode() {
  if (isGradient.value) {
    emit('update:modelValue', solid ?? paint.value?.stops[0].color ?? props.accent)
  } else {
    emit('update:modelValue', gradientCssDraft ?? `linear-gradient(135deg, ${props.modelValue}, ${props.accent})`)
  }
}

function setAngle(angle: number) {
  if (paint.value && Number.isFinite(angle)) {
    emit('update:modelValue', gradientCss({ ...paint.value, angle: Math.max(0, Math.min(360, angle)) }))
  }
}

function updateStops(stops: GradientStop[], active: GradientStop) {
  if (!paint.value) return
  stops.sort((a, b) => a.position - b.position)
  selected.value = stops.indexOf(active)
  emit('update:modelValue', gradientCss({ ...paint.value, stops }))
}

function changePoint(change: Partial<GradientStop>) {
  if (!paint.value || !point.value) return
  const active = { ...point.value, ...change }
  const stops = [...paint.value.stops]
  stops[selected.value] = active
  updateStops(stops, active)
}

function replaceColor(hex: string, alpha: number) {
  const color = colorCss(hex, alpha)
  if (point.value) changePoint({ color })
  else emit('update:modelValue', color)
}

function focusPoint() {
  nextTick(() => bar.value?.querySelector<HTMLElement>('.active')?.focus({ preventScroll: true }))
}

function addPoint(position?: number) {
  if (!paint.value) return
  const { stops } = paint.value
  if (position === undefined) {
    // Choose the widest gap so the new handle isn't hidden behind an existing one.
    let gap = -1
    let left = 0
    for (const right of [...stops.map(s => s.position), 100]) {
      if (right - left > gap) {
        gap = right - left
        position = left + gap / 2
      }
      left = right
    }
  }
  const active = { color: props.accent, position: position ?? 50 }
  updateStops([...stops, active], active)
  focusPoint()
}

function removePoint() {
  if (!paint.value || paint.value.stops.length <= 2) return
  const stops = paint.value.stops.filter((_, i) => i !== selected.value)
  updateStops(stops, stops[selected.value] ?? stops.at(-1)!)
  focusPoint()
}

function move(position: number) {
  if (Number.isFinite(position)) changePoint({ position: Math.max(0, Math.min(100, position)) })
}

function keyMove(event: KeyboardEvent, i: number) {
  const position = paint.value!.stops[i].position
  const positions: Record<string, number> = {
    ArrowLeft: position - 1, ArrowDown: position - 1, ArrowRight: position + 1, ArrowUp: position + 1,
    Home: 0, End: 100, PageUp: position + 10, PageDown: position - 10,
  }
  if (!(event.key in positions) && event.key !== 'Delete') return
  event.preventDefault()
  selected.value = i
  if (event.key === 'Delete') removePoint()
  else move(positions[event.key])
  focusPoint()
}

function percent(event: MouseEvent) {
  const { left, width } = bar.value!.getBoundingClientRect()
  return width ? Math.max(0, Math.min(100, Math.round(100 * (event.clientX - left) / width))) : 50
}

let pointer: number | null = null
function startDrag(event: PointerEvent, i: number) {
  if (pointer !== null || event.button > 0) return
  selected.value = i
  pointer = event.pointerId
  const handle = event.currentTarget as HTMLElement
  handle.setPointerCapture(pointer)
}

function endDrag(event: PointerEvent) {
  if (pointer !== event.pointerId) return
  pointer = null
  focusPoint()
}
</script>

<template>
  <div class="theme-value">
    <div v-if="gradient && color" class="row">
      <button type="button" :aria-pressed="!isGradient" @click="isGradient && switchMode()">Couleur unie</button>
      <button type="button" :aria-pressed="isGradient" @click="!isGradient && switchMode()">Dégradé</button>
    </div>
    <template v-if="paint && point">
      <div class="row">
        Angle
        <input type="range" min="0" max="360" aria-label="Angle" :value="paint.angle"
          @input="setAngle(($event.target as HTMLInputElement).valueAsNumber)">
        <input type="number" min="0" max="360" step="any" aria-label="Angle en degrés" :value="paint.angle"
          @input="setAngle(($event.target as HTMLInputElement).valueAsNumber)">°
      </div>
      <div ref="bar" class="bar" :style="{ backgroundImage: gradientCss({ ...paint, angle: 90 }) }"
        @click.self="addPoint(percent($event))" @pointermove="pointer === $event.pointerId && move(percent($event))"
        @pointerup="endDrag" @pointercancel="endDrag" @lostpointercapture="endDrag">
        <button v-for="(stop, i) of paint.stops" :key="i" type="button" role="slider" :class="{ active: selected === i }"
          :aria-label="`Point ${i + 1}`" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="stop.position"
          :aria-valuetext="`${stop.position} %, ${stop.color}`" :style="{ left: `${stop.position}%`, backgroundColor: stop.color }"
          @pointerdown="startDrag($event, i)" @focus="selected = i" @click="!$event.detail && (selected = i)" @keydown="keyMove($event, i)" />
      </div>
      <div class="row">
        <label>Position <input type="number" min="0" max="100" step="any" :value="point.position"
          @input="move(($event.target as HTMLInputElement).valueAsNumber)"> %</label>
        <button type="button" @click="addPoint()">Ajouter un point</button>
        <button type="button" :disabled="paint.stops.length <= 2" @click="removePoint">Retirer le point</button>
      </div>
    </template>
    <template v-if="point || (!isGradient && color)">
      <div class="row">
        <input type="color" aria-label="Couleur" :value="picker?.hex ?? '#000000'"
          @input="replaceColor(($event.target as HTMLInputElement).value, picker?.alpha ?? 1)">
        Opacité
        <input type="range" min="0" max="100" step="0.1" aria-label="Opacité" :value="opacity" :disabled="!picker"
          @input="replaceColor(picker!.hex, ($event.target as HTMLInputElement).valueAsNumber / 100)">
        <span>{{ picker ? `${opacity} %` : 'CSS' }}</span>
      </div>
      <small v-if="!picker">Choisir une couleur remplacera l’expression CSS.</small>
    </template>
    <input type="text" spellcheck="false" aria-label="Valeur CSS" :value="modelValue"
      @input="emit('update:modelValue', ($event.target as HTMLInputElement).value)">
  </div>
</template>

<style scoped>
.theme-value { display: grid; grid-template-columns: minmax(0, 1fr); gap: 8px; font-size: var(--claire-text-sm); }
.row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
button, input { color: inherit; font: inherit; min-width: 0; min-height: 38px; margin: 0; }
button, input:not([type=range]) {
  background: var(--claire-surface-muted); border: 1px solid var(--claire-border); border-radius: var(--claire-radius-sm); padding: 6px 9px;
}
button, input[type=color], input[type=range] { cursor: pointer; }
button[aria-pressed=true], button:hover:not(:disabled) { background: var(--claire-surface-active); border-color: var(--claire-accent); }
button:disabled, input:disabled { opacity: .5; cursor: default; }
input[type=text] { font: 1rem var(--claire-font-mono); }
input[type=number] { width: 5rem; font-size: 1rem; }
input[type=color] { width: 44px; padding: 2px; }
input[type=range] { flex: 1 1 60px; accent-color: var(--claire-accent); }
span { min-width: 4em; text-align: right; font-variant-numeric: tabular-nums; }
.bar { position: relative; margin: 8px 20px; height: 28px; border-radius: 6px; cursor: crosshair; }
.bar button {
  position: absolute; top: 50%; transform: translate(-50%, -50%); touch-action: none; cursor: ew-resize;
  width: 24px; min-height: 32px; border: 2px solid white; box-shadow: 0 0 0 1px black;
}
.bar button::before { content: ''; position: absolute; inset: -8px; }
.bar button.active { z-index: 1; outline: 3px solid var(--claire-focus-ring); outline-offset: 3px; }
button:focus-visible, input:focus-visible { outline: 2px solid var(--claire-focus-ring); outline-offset: 2px; }
</style>
