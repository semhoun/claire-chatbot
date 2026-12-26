<script setup lang="ts">
import { ref } from 'vue'
import ClaireIcon from './ClaireIcon.vue'

defineProps<{ checked: boolean; disabled: boolean }>()
defineEmits<{ change: [event: Event] }>()

const open = ref(false)
const below = ref(false)

function showHelp(event: Event): void {
  const button = event.currentTarget as HTMLElement
  const panel = button.closest('.claire-options-panel, .claire-embed-toolbar__subpanel')
  if (panel) {
    const bounds = panel.getBoundingClientRect()
    below.value = button.getBoundingClientRect().top < bounds.top + bounds.height / 2
  }
  open.value = true
}
</script>

<template>
  <div class="claire-memory-row">
    <label for="claire-semantic-memory">Mémoire sémantique</label>
    <span @pointerleave="($event.pointerType === 'mouse') && (open = false)">
      <button type="button" class="claire-memory-info" aria-label="À propos de la mémoire sémantique"
        aria-describedby="claire-semantic-memory-help" @mouseenter="showHelp" @focus="showHelp"
        @click="showHelp" @blur="open = false" @keydown.esc="open && ($event.stopPropagation(), open = false)">
        <ClaireIcon name="info" />
      </button>
      <span v-show="open" id="claire-semantic-memory-help" role="tooltip" class="claire-semantic-memory-help" :class="{ 'is-below': below }">
        Claire mémorise uniquement vos nouveaux échanges et envoie des extraits au fournisseur d’embeddings. Désactiver cette option n’efface pas les données.
      </span>
    </span>
    <input id="claire-semantic-memory" :checked="checked" type="checkbox" role="switch"
      aria-describedby="claire-semantic-memory-help" :disabled="disabled" @change="$emit('change', $event)">
  </div>
</template>
