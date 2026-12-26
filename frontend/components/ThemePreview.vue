<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import styles from '../styles/index.css?inline'
import ChatBubble from './ChatBubble.vue'
import ClaireIcon from './ClaireIcon.vue'
import type { ThemeDefinition } from './themeEditor'

const props = defineProps<{ definition: ThemeDefinition; slug: string; selectable: boolean; selected: string }>()
const emit = defineEmits<{ select: [group: string] }>()
const avatar = '/image/icon-192.png'
const widget = ref(false)
const collapsed = ref(false)
const options = ref(false)
const frame = ref<HTMLElement>()
const target = shallowRef<HTMLElement>()
const width = ref(400)
const naturalWidth = computed(() => widget.value || width.value <= 400 ? 400 : 720)
const scale = computed(() => Math.min(1, width.value / naturalWidth.value))
let observer: ResizeObserver | undefined

onMounted(() => {
  const host = frame.value!
  const shadow = host.attachShadow({ mode: 'open' })
  const sheet = document.createElement('style')
  // Keep the widget's fixed host and viewport constraints inside the miniature.
  sheet.textContent = styles + `
    :host { position: relative; inset: auto; z-index: auto; pointer-events: auto; }
    .claire-app { height: 600px; transform-origin: top left; }
    .claire-app[data-mode="normal"] { box-sizing: border-box; padding: 24px 6%; }
    .claire-app[data-mode="normal"] > .claire-chat-panel {
      border: calc(2 * var(--claire-border-width)) solid var(--claire-border);
      border-radius: var(--claire-radius);
      box-shadow: var(--claire-shadow);
    }
    .contents { display: contents; }
    .claire-embed-wrapper { position: absolute; inset: auto 0 0 auto; }
    .claire-embed:not(.is-collapsed) { width: 400px; height: 600px; }
    [data-group] { cursor: pointer; }
    [data-group]:is(:focus-visible, [aria-pressed=true], :hover:not(:has([data-group]:hover))) {
      outline: 3px dashed var(--claire-focus-ring); outline-offset: -3px;
    }
    .claire-chat-input__field { pointer-events: none; }
  `
  shadow.append(sheet)
  target.value = shadow.appendChild(document.createElement('div'))
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(([entry]) => { width.value = entry.contentRect.width })
    observer.observe(host)
  }
})
onBeforeUnmount(() => observer?.disconnect())

function showWidget(value: boolean) {
  widget.value = value
  options.value = collapsed.value = false
}

function zone(group: string, label: string) {
  if (!props.selectable) return {}
  function select(event: Event) {
    event.preventDefault()
    event.stopPropagation()
    emit('select', group)
  }
  return {
    'data-group': group, role: 'button', tabindex: 0,
    'aria-label': `Régler : ${label}`, 'aria-pressed': props.selected === group,
    onClick: select,
    onKeydown(event: KeyboardEvent) {
      if (event.key === 'Enter' || event.key === ' ') select(event)
    },
  }
}

const audio = { audioEnabled: false, playing: null, pending: new Set<string>(), ready: new Map<string, Blob[]>(), failed: new Set<string>() }
const messages = [
  { id: 'received', message: 'Bonjour ! Que souhaitez-vous apprendre ?', label: 'Messages reçus' },
  { id: 'sent', message: 'Comment afficher un message en Python ?', label: 'Messages envoyés' },
  { id: 'code', message: '```python\n# Exemple\nprint("Bonjour !")\n```', label: 'Code' },
].map((item, index) => ({ ...item, sent: item.id === 'sent', time: `2026-01-01T10:0${index}:00`, files: [], toolsCall: [] }))
</script>

<template>
  <section class="theme-preview" aria-label="Aperçu du thème">
    <div class="theme-preview-tabs">
      <button type="button" class="claire-btn" :class="widget ? 'claire-btn--secondary' : 'claire-btn--primary'" :aria-pressed="!widget" @click="showWidget(false)">Chat</button>
      <button type="button" class="claire-btn" :class="widget ? 'claire-btn--primary' : 'claire-btn--secondary'" :aria-pressed="widget" @click="showWidget(true)">Widget</button>
    </div>
    <div ref="frame" class="theme-preview-frame" :class="{ widget }" :style="{ height: `${600 * scale}px` }" />
    <Teleport v-if="target" :to="target">
      <div class="claire-app" :data-mode="widget ? 'embed' : 'normal'"
        :data-theme="slug" :data-theme-controls="definition.variants.controls" :data-theme-effects="definition.variants.effects"
        :style="[definition.tokens, { width: `${naturalWidth}px`, transform: `scale(${scale})` }]" @click.stop @keydown.stop>
        <div :class="widget ? 'claire-embed-wrapper' : 'claire-chat-panel'">
          <div :class="widget ? ['claire-embed', { 'is-collapsed': collapsed }] : 'claire-chat-shell'">
            <nav v-if="widget" class="claire-embed-toolbar">
              <button type="button" class="claire-embed-toolbar__left" :aria-label="collapsed ? 'Agrandir' : 'Réduire'" :aria-expanded="!collapsed" @click="collapsed = !collapsed; options = false">
                <img class="claire-embed-toolbar__avatar" :src="avatar" alt="">
                <span class="claire-embed-toolbar__title">Claire</span>
              </button>
              <div class="claire-embed-toolbar__right">
                <span v-for="icon in ['plus', 'rag', 'file', 'history'] as const" :key="icon" class="claire-embed-toolbar__item" v-bind="zone('controls', 'Boutons')">
                  <ClaireIcon :name="icon" /><span v-if="icon !== 'plus'" class="claire-embed-toolbar__badge">0</span>
                </span>
                <button type="button" class="claire-embed-toolbar__item" aria-label="Options" :aria-expanded="options" @click="options = !options"><ClaireIcon name="settings" /></button>
              </div>
            </nav>
            <header v-else class="claire-chat-header">
              <div class="claire-chat-header__main">
                <img class="claire-chat-header__avatar" :src="avatar" alt="" v-bind="zone('avatar', 'Avatar')">
                <div class="claire-chat-header__info" v-bind="zone('header', 'En-tête')">
                  <span class="claire-chat-header__title">Claire</span><span class="claire-chat-header__subtitle">Assistante virtuelle</span>
                </div>
              </div>
              <button class="claire-options-toggle" type="button" aria-label="Options" :aria-expanded="options" @click="options = true">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
              </button>
            </header>
            <div :class="widget ? 'claire-chat-panel' : 'contents'" :inert="options">
              <div :class="widget ? 'claire-chat-shell' : 'contents'">
                <div class="claire-chat-body" v-bind="zone('general', 'Fond de la conversation')">
                  <div class="claire-messages">
                    <template v-for="entry in messages" :key="entry.id">
                      <div v-if="entry.id === 'code'" style="align-self: flex-start; max-width: 100%" v-bind="zone(entry.id, entry.label)">
                        <ChatBubble inert :entry="entry" group-position="single" v-bind="audio" />
                      </div>
                      <ChatBubble v-else :entry="entry" group-position="single" v-bind="{ ...audio, ...zone(entry.id, entry.label) }" />
                    </template>
                  </div>
                </div>
                <footer class="claire-chat-input" v-bind="zone('composer', 'Saisie')">
                  <div class="claire-chat-input__form">
                    <span class="claire-chat-icon-btn claire-chat-icon-btn--upload" v-bind="zone('controls', 'Boutons')"><ClaireIcon name="plus" /></span>
                    <textarea inert readonly rows="1" class="claire-chat-input__field claire-chat-input__field--multiline" placeholder="Votre message…" />
                    <div class="claire-chat-input__actions" v-bind="zone('controls', 'Boutons')">
                      <span class="claire-chat-icon-btn"><ClaireIcon name="undo" /></span>
                      <span class="claire-chat-icon-btn"><ClaireIcon name="send" /></span>
                    </div>
                  </div>
                </footer>
              </div>
            </div>
          </div>
          <div v-if="options && !widget" class="claire-options-backdrop claire-is-visible" @click="options = false" />
          <aside v-if="options" :class="widget ? 'claire-embed-toolbar__subpanel is-visible' : 'claire-options-panel claire-is-open'">
            <button v-if="!widget" type="button" class="claire-options-close" aria-label="Fermer les options" @click="options = false"><ClaireIcon name="close" /></button>
            <section class="claire-options-panel__section" v-bind="zone('panel', 'Panneau des options')">
              <h2 class="claire-options-panel__title">Assistant</h2>
              <span class="claire-options-item">Profil : Claire</span>
            </section>
            <div class="claire-option-list__actions" v-bind="zone('controls', 'Boutons')">
              <span class="claire-btn claire-btn--primary">Nouvelle conversation</span>
              <span class="claire-btn claire-btn--secondary">Historique</span>
            </div>
          </aside>
        </div>
      </div>
    </Teleport>
  </section>
</template>

<style scoped>
.theme-preview { min-width: 0; }
.theme-preview-tabs { display: flex; justify-content: center; gap: .5rem; margin-bottom: .75rem; }
.theme-preview-tabs button { min-width: 0; }
.theme-preview-frame { overflow: clip; width: min(100%, 720px); margin: auto; border-radius: .75rem; }
.theme-preview-frame.widget { width: min(100%, 400px, 36dvh); }
@media (max-width: 760px) {
  .theme-preview-frame { width: min(100%, 400px, 36dvh); }
}
</style>
