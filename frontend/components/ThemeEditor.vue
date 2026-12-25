<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import contract from '../../config/themes/contract.json'
import ThemePreview from './ThemePreview.vue'
import ThemeValue from './ThemeValue.vue'
import { defaults, groups, validateTheme, type ThemeDefinition, type ThemeDraft } from './themeEditor'

defineProps<{ slug: string }>()
const draft = defineModel<ThemeDraft>({ required: true })
const selected = ref('')
const form = ref<HTMLElement>()
const resets = ref<Record<string, number>>({})
const variants = { controls: 'Style des boutons', effects: 'Effet visuel' }
const labels: Record<string, string> = {
  solid: 'Plein', outline: 'Contour', soft: 'Doux', none: 'Aucun', glow: 'Lueur', satin: 'Satiné',
}

// Form edits always serialize to JSON, including partially typed CSS. Only a
// validated definition crosses the preview boundary or becomes saveable.
const fields = computed<ThemeDefinition>(() => {
  const { mode, definition, raw, error } = draft.value
  if (mode === 'form' && error) {
    try {
      const input = JSON.parse(raw)
      if (input?.tokens && input?.variants) return input
    } catch { /* An incomplete JSON draft has no form representation. */ }
  }
  return definition
})

function update(raw: string) {
  let definition = draft.value.definition
  let error = ''
  try {
    const input = JSON.parse(raw)
    error = validateTheme(input)
    if (!error) definition = input
  } catch {
    error = 'JSON incomplet ou invalide. Vérifiez les guillemets, les virgules et les accolades.'
  }
  draft.value = { ...draft.value, raw, error, definition }
}

function edit(section: keyof ThemeDefinition, key: string, value?: string) {
  const entries = { ...fields.value[section] }
  if (value === undefined) {
    delete entries[key]
    resets.value[key] = (resets.value[key] ?? 0) + 1
  } else entries[key] = value
  update(JSON.stringify({ ...fields.value, [section]: entries }, null, 2))
}

function switchMode(mode: ThemeDraft['mode']) {
  if (mode === draft.value.mode || (mode === 'form' && draft.value.error)) return
  draft.value = { ...draft.value, mode, raw: draft.value.raw || JSON.stringify(draft.value.definition, null, 2) }
}

async function select(group: string) {
  if (draft.value.mode !== 'form' || !groups.some(item => item.id === group)) return
  const details = form.value?.querySelector<HTMLDetailsElement>(`[data-group="${group}"]`)
  if (!details) return
  selected.value = group
  details.open = true
  await nextTick()
  const summary = details.querySelector('summary')!
  summary.focus({ preventScroll: true })
  summary.scrollIntoView?.({ block: 'start' })
}
</script>

<template>
  <div class="theme-editor">
    <div class="settings">
      <div class="modes" role="group" aria-label="Édition du thème">
        <button type="button" :aria-pressed="draft.mode === 'form'" :disabled="draft.mode === 'json' && !!draft.error" @click="switchMode('form')">Formulaire</button>
        <button type="button" :aria-pressed="draft.mode === 'json'" @click="switchMode('json')">JSON</button>
      </div>
      <div v-if="draft.error" role="alert">
        {{ draft.error }} L’aperçu conserve la dernière définition valide.
        <button type="button" @click="update(JSON.stringify(draft.definition, null, 2))">Restaurer la dernière définition valide</button>
      </div>
      <textarea v-if="draft.mode === 'json'" aria-label="Définition du thème (JSON)" :aria-invalid="!!draft.error"
        spellcheck="false" rows="20" :value="draft.raw" @input="update(($event.target as HTMLTextAreaElement).value)" />
      <div v-show="draft.mode === 'form'" ref="form">
        <div class="variants">
          <label v-for="(label, key) in variants" :key="key">{{ label }}
            <select :value="fields.variants[key] ?? ''" @change="edit('variants', key, ($event.target as HTMLSelectElement).value || undefined)">
              <option value="">Par défaut</option>
              <option v-for="choice in contract.variants[key]" :key="choice" :value="choice">{{ labels[choice] }}</option>
            </select>
          </label>
        </div>
        <details v-for="group in groups" :key="group.id" :data-group="group.id">
          <summary :class="{ selected: selected === group.id }" @click="selected = group.id">{{ group.title }}</summary>
          <fieldset v-for="field in group.fields" :key="field.key" :data-token="field.key">
            <legend>{{ field.label }}</legend>
            <div class="token">
              <code>{{ field.key }}</code>
              <button v-if="field.key in fields.tokens" type="button" @click="edit('tokens', field.key)">Réinitialiser</button>
              <span v-else>Par défaut</span>
            </div>
            <ThemeValue :key="resets[field.key]" :model-value="fields.tokens[field.key] ?? defaults[field.key]"
              :accent="draft.definition.tokens['--claire-accent'] ?? defaults['--claire-accent']"
              :gradient="field.kind === 'background' || field.kind === 'image'" :color="field.kind === 'color' || field.kind === 'background'"
              @update:model-value="edit('tokens', field.key, $event)" />
          </fieldset>
        </details>
      </div>
    </div>
    <div class="preview">
      <ThemePreview :definition="draft.definition" :slug="slug" :selectable="draft.mode === 'form'"
        :selected="draft.mode === 'form' ? selected : ''" @select="select" />
    </div>
  </div>
</template>

<style scoped>
.theme-editor { display: grid; grid-template-columns: minmax(0, 1fr) 46%; align-items: start; gap: 20px; }
.settings, .preview { min-width: 0; }
.preview { position: sticky; top: 96px; }
.modes, .variants, .token { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.variants { margin: 16px 0; }
label { display: grid; gap: 6px; flex: 1 1 9rem; font-size: .875rem; }
button, select, textarea { font: inherit; color: inherit; border-radius: var(--claire-radius-sm); padding: 8px 12px; }
select, textarea { width: 100%; background: var(--claire-field-background); border: 1px solid var(--claire-field-border); }
textarea { margin-top: 12px; font: .9rem/1.5 var(--claire-font-mono); resize: vertical; }
button { cursor: pointer; border: 0; color: var(--claire-accent-light); background: var(--claire-surface-muted); }
button[aria-pressed=true] { color: var(--claire-control-primary-text); background: var(--claire-control-primary-background); }
button:disabled { opacity: .55; cursor: not-allowed; }
details { border-top: 1px solid var(--claire-border); }
summary { padding: 14px 8px; cursor: pointer; scroll-margin-top: 100px; font-weight: 600; }
summary:hover, summary.selected { background: var(--claire-surface-active); }
summary:focus { outline: 2px solid var(--claire-focus-ring); outline-offset: -2px; }
fieldset { margin: 16px 0; min-width: 0; border: none; padding: 0 8px; }
legend { padding: 0; font-weight: 600; }
.token { justify-content: space-between; color: var(--claire-text-secondary); margin: 4px 0 8px; font-size: .8rem; overflow-wrap: anywhere; }
.token span { padding-block: 8px; }
[role=alert] { margin: 12px 0; color: var(--claire-danger-text); overflow-wrap: anywhere; }
[role=alert] button { display: block; margin-top: 8px; }
@media (max-width: 760px) {
  .theme-editor { grid-template-columns: minmax(0, 1fr); gap: 12px; }
  .preview { position: static; grid-row: 1; }
}
</style>
