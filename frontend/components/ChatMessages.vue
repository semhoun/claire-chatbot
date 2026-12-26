<script setup lang="ts">
import { computed } from 'vue'
import type { ChatMessage } from '../types'
import ChatBubble from './ChatBubble.vue'

const props = defineProps<{
  threadId?: string
  sessionId?: string
  messages: ChatMessage[]
  loading: boolean
  syncing?: boolean
  activeMessageId?: string | null
  audioEnabled: boolean
  playing: string | null
  paused?: boolean
  pending: Set<string>
  ready: Map<string, Blob[]>
  failed: Set<string>
}>()
const loadingMessage = computed(() => props.loading
  ? props.messages.find(entry => entry.id === props.activeMessageId && !entry.sent && !entry.error)
  : undefined)
const groupPositions = computed(() => props.messages.map((entry, index) => {
  if (entry.error) return 'single'
  const previous = props.messages[index - 1]
  const next = props.messages[index + 1]
  const joinsPrevious = previous && !previous.error && previous.sent === entry.sent
  const joinsNext = next && !next.error && next.sent === entry.sent
  return joinsPrevious ? (joinsNext ? 'middle' : 'last') : (joinsNext ? 'first' : 'single')
}))
</script>

<template>
  <div id="claire-chat-stream" :data-thread-id="threadId" :data-stream-session-id="sessionId" style="display: contents">
    <div id="claire-messages" class="claire-messages">
      <ChatBubble v-for="(entry, index) in messages" :key="entry.id || `message-${index}`" :entry="entry" :loading="entry === loadingMessage" :group-position="groupPositions[index]" :audio-enabled="audioEnabled" :playing="playing" :paused="paused" :pending="pending" :ready="ready" :failed="failed" />
      <article v-if="loading && !loadingMessage" class="claire-message claire-message--single" data-role="claire-assistant-loader"><div class="claire-message__bubble"><span class="claire-typing-indicator" role="status" aria-label="Réponse en cours"><span v-for="dot in 3" :key="dot" class="claire-typing-indicator__dot" /></span></div></article>
      <div v-if="syncing && !loading && messages.length === 0" class="claire-message claire-stream-status" role="status">
        <div class="claire-message__bubble">
          <span class="claire-typing-indicator" aria-hidden="true"><span v-for="dot in 3" :key="dot" class="claire-typing-indicator__dot" /></span>
          <span>Chargement de la conversation…</span>
        </div>
      </div>
    </div>
  </div>
</template>
