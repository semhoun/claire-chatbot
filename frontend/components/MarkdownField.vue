<script setup lang="ts">
import { ref, useId } from 'vue'
import MarkdownContent from './MarkdownContent'

defineProps<{ label: string; name: string; rows: number; placeholder?: string }>()
const text = defineModel<string>({ required: true })
const id = useId()
const preview = ref(false)
</script>

<template>
  <div class="markdown-field">
    <div class="toolbar">
      <label :for="id">{{ label }}</label>
      <button type="button" :aria-expanded="preview" :aria-controls="`${id}-preview`" @click="preview = !preview">
        {{ preview ? 'Masquer l’aperçu' : 'Aperçu' }}
      </button>
    </div>
    <textarea :id="id" v-model="text" :name="name" :rows="rows" :placeholder="placeholder" required />
    <div v-if="preview" :id="`${id}-preview`" class="preview">
      <MarkdownContent v-if="text.trim()" class="claire-message__text" :text="text" :files="[]" />
      <span v-else>Saisissez du Markdown pour voir le résultat.</span>
    </div>
  </div>
</template>

<style scoped>
.markdown-field { min-width: 0; flex: 1; }
.toolbar { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
label, button { font-size: .875rem; font-weight: 600; }
button { cursor: pointer; background: transparent; color: var(--claire-accent-light); border: none; padding: 8px; }
button:hover { text-decoration: underline; }
textarea, .preview { width: 100%; padding: 12px; border: 1px solid var(--claire-border); border-radius: var(--claire-radius-md); }
textarea { display: block; font: 1rem/1.5 var(--claire-font-mono); background: var(--claire-field-background); color: inherit; resize: vertical; }
.preview { margin-top: 8px; background: var(--claire-surface-muted); overflow: auto; max-height: 36dvh; }
</style>
