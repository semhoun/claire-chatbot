<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch, type Ref } from 'vue'
import { SessionClient, SessionHttpError } from '../services/session-client'
import { connectionMessage, ping, TransportError } from '../services/connection'
import { protectAudio } from '../services/protected-audio'
import { BrowserAudio } from '../services/browser-audio'
import type { AudioDictationMode, ChatMessage, ClaireBootstrap, SseUpdate, Theme } from '../types'
import ChatMessages from './ChatMessages.vue'
import ClaireIcon from './ClaireIcon.vue'
import HistoryList from './HistoryList.vue'
import FilesList from './FilesList.vue'
import RagList from './RagList.vue'
import RagSegments from './RagSegments.vue'
import TelegramConfig from './TelegramConfig.vue'
import type {
  HistoryItem, HistoryList as HistoryData, StoredFile, FileList,
  RagDocument, RagList as RagData, RagSegments as SegmentsData, TelegramConfig as TelegramData,
} from '../options-types'

const props = defineProps<{ config: ClaireBootstrap }>()

const client = new SessionClient(
  props.config.baseUrl,
  props.config.refreshBeforeExpire,
  props.config.refreshMinInterval,
  props.config.mode === 'normal',
)
client.initialize(props.config.sessionToken, props.config.sessionMetadata)
const browserAudio = new BrowserAudio(client, props.config.audioMaxRecordingSeconds)

const rootElement = ref<HTMLElement | null>(null)
const messagesElement = ref<HTMLElement | null>(null)
const chatBodyElement = ref<HTMLElement | null>(null)
const optionsPanel = ref<HTMLElement | null>(null)
const followingConversation = ref(true)
const replyAnnouncement = ref('')
const messageInput = ref<HTMLTextAreaElement | null>(null)
const chatFileInput = ref<HTMLInputElement | null>(null)
const threadId = ref(props.config.threadId)
const sessionId = ref(props.config.sessionId)
const collapsed = ref(props.config.mode === 'embed')
const optionsOpen = ref(false)
const openMenu = ref<string | null>(null)
const histories = ref<HistoryItem[]>([])
const files = ref<FileList>({ files: [], acceptedExt: props.config.acceptedExt })
const rag = ref<RagData>({ documents: [], acceptedExt: props.config.acceptedExt })
const historyCount = ref(0)
const filesCount = ref(0)
const ragCount = ref(0)
const busy = ref(false)
const responding = ref(false)
const textTransmitting = ref(false)
let textActivityTimer: number | null = null
const chatMessages = ref<ChatMessage[]>([])
type PendingSubmission = {
  entry: ChatMessage; text: string; files: File[]; stored: Array<{ id: string; name: string }>
  revision: number; messageId?: string; persisted: boolean
}
const pendingMessages = new Map<string, PendingSubmission>()
const terminalSubmissions = new Set<string>()
const rolledBackSubmissions = new Set<string>()
const terminalMessages = new Set<string>()
const obsoleteMessages = new Set<string>()
const failedDrafts = ref<PendingSubmission[]>([])
const failedDraft = computed(() => failedDrafts.value[0] ?? null)
const generationError = ref(false)
let composerRevision = 0
const activeMessageId = ref<string | null>(null)
const activeSubmissionId = ref<string | null>(null)
const stopRequested = ref<string | null>(null)
const generationStopped = ref(false)
const message = ref('')
const refreshedChoices = ref<ClaireBootstrap>()
const choices = computed(() => refreshedChoices.value ?? props.config)
const brainUnavailable = ref(props.config.brainUnavailable === true)
const workflowUnavailable = ref(props.config.workflowUnavailable === true)
const refreshFailed = ref(false)
const refreshingChoices = ref(false)
const currentBrain = ref(props.config.currentBrain)
const selectedBrain = computed(() => choices.value.brains.find(brain => brain.slug === currentBrain.value))
const noAssistants = computed(() => choices.value.brains.length === 0)
const choiceNotice = computed(() => {
  if (refreshFailed.value) return 'Impossible de vérifier les choix disponibles.'
  if (noAssistants.value) return 'Aucun assistant actif pour le moment.'
  if (brainUnavailable.value || !selectedBrain.value) return 'Assistant indisponible. Choisissez un autre assistant dans les préférences.'
  if (workflowUnavailable.value) return 'Workflow indisponible. Choisissez un autre workflow dans les préférences.'
  return ''
})
const brainInfo = computed(() => currentBrain.value === choices.value.currentBrain
  ? choices.value.brainInfo
  : selectedBrain.value ?? choices.value.brainInfo)
const portrait = computed(() => {
  const src = brainInfo.value.avatar
  const prefix = `${props.config.baseUrl.replace(/\/$/, '')}/avatars/`
  return selectedBrain.value && src?.startsWith(prefix) && /^[\w-]+$/.test(src.slice(prefix.length)) ? src : ''
})
const portraitFailed = ref(false)
watch(portrait, () => { portraitFailed.value = false })
const theme = computed<Theme>(() => {
  const value = brainInfo.value.theme
  // The backend validates semantics; malformed transport falls back to common CSS.
  if (!value || typeof value.preset !== 'string' || !value.preset.trim()
    || !value.tokens || typeof value.tokens !== 'object' || Array.isArray(value.tokens)
    || !Object.entries(value.tokens).every(([key, token]) => key.startsWith('--') && typeof token === 'string')
    || !value.variants || typeof value.variants !== 'object' || Array.isArray(value.variants)
    || !Object.values(value.variants).every(variant => typeof variant === 'string')) {
    return { preset: 'cyberpunk', tokens: {}, variants: {} }
  }
  return value
})
const currentWorkflow = ref(props.config.currentWorkflow)
const longTermMemory = ref(props.config.longTermMemoryEnabled)
const semanticMemory = ref(props.config.semanticMemoryEnabled === true)
const semanticMemoryBusy = ref(false)
const semanticMemoryHelp = 'Seuls les nouveaux échanges terminés après activation sont mémorisés, sans reprise des anciens historiques. Des extraits sont envoyés au fournisseur d’embeddings configuré. Désactiver conserve les données ; utilisez l’effacement dédié pour les supprimer. Le profil textuel de mémoire longue durée reste indépendant et inchangé.'
const layoutMode = ref(props.config.layoutMode)
const audioEnabled = ref(props.config.audioEnabled)
const audioAutoGenerate = ref(props.config.audioAutoGenerate)
const audioDictationMode = ref<AudioDictationMode>(props.config.audioDictationMode)
const audioVoice = ref(props.config.audioVoice)
const recording = ref(false)
const transcribing = ref(false)
const playingMessageId = ref<string | null>(null)
const playbackPaused = ref(false)
watch(playingMessageId, () => { playbackPaused.value = false }, { flush: 'sync' })
const readyAudio = reactive(new Map<string, Blob[]>())
const partialAudio = new Map<string, { requestId: string, count: number, parts: Map<number, Blob> }>()
const pendingAudio = reactive(new Set<string>())
const expectedAudio = new Map<string, string>()
const abandonedAudio = new Set<string>()
let resyncAudio = false
const failedAudio = reactive(new Set<string>())
const autoPlayedAudio = new Set<string>()
const invalidAudio = new Set<string>()
let audioThreadId = threadId.value
const localFiles = ref<File[]>([])
const storedFiles = ref<Array<{ id: string; name: string }>>([])
watch([message, localFiles, storedFiles], () => { composerRevision++ }, { deep: true, flush: 'sync' })
const hasComposerDraft = computed(() => message.value !== '' || localFiles.value.length > 0 || storedFiles.value.length > 0)
let afterComposition: (() => void) | null = null
const notification = ref<{ text: string; variant: string } | null>(null)
type OptionModal = {
  title: string
  confirmLabel: string
  variant: string
} & (
  | { kind: 'confirm'; body: string; action: () => Promise<void> }
  | { kind: 'segments'; segments: SegmentsData }
  | { kind: 'text' | 'url'; name: string; input: string }
  | { kind: 'telegram'; telegram: TelegramData; input: string }
)
const modal = ref<OptionModal | null>(null)
const modalForm = ref<HTMLFormElement | null>(null)
let modalGeneration = 0
const modalBusy = ref(false)
const pendingActions = new Set<symbol>()
const lightboxUrl = ref<string | null>(null)
const modalElement = ref<HTMLElement | null>(null)
const lightboxElement = ref<HTMLElement | null>(null)

function activeElement(): Element | null {
  const root = rootElement.value?.getRootNode() as Document | ShadowRoot | undefined
  return root?.activeElement ?? null
}

function focusableElements(dialog: HTMLElement): HTMLElement[] {
  return Array.from(dialog.querySelectorAll<HTMLElement>(
    'button, a[href], input, select, textarea, [tabindex]',
  )).filter(element => element.tabIndex >= 0 && !element.matches(':disabled')
    && !element.closest('[hidden], [inert]')
    && getComputedStyle(element).display !== 'none' && getComputedStyle(element).visibility !== 'hidden')
}

function manageDialogFocus(open: () => boolean, dialog: Ref<HTMLElement | null>): void {
  let opener: HTMLElement | null = null
  watch(open, async (visible, _, onCleanup) => {
    let obsolete = false
    onCleanup(() => { obsolete = true })
    const active = activeElement()
    const ownedFocus = !!active && !!rootElement.value?.contains(active)
    if (visible) opener = ownedFocus && active instanceof HTMLElement ? active : null
    await nextTick()
    if (obsolete || destroyed) return
    if (visible && dialog.value) {
      (focusableElements(dialog.value)[0] ?? dialog.value).focus()
    } else if (ownedFocus || active === null || active === document.body) {
      const fallback = (optionsOpen.value ? optionsPanel.value?.querySelector<HTMLElement>('.claire-options-close') : null)
        ?? rootElement.value?.querySelector<HTMLElement>('.claire-embed-toolbar__left')
        ?? messageInput.value
      const target = opener?.isConnected && !opener.matches(':disabled') && !opener.closest('[inert]') ? opener : fallback
      target?.focus()
      opener = null
    }
  })
}

manageDialogFocus(() => modal.value !== null, modalElement)
manageDialogFocus(() => lightboxUrl.value !== null, lightboxElement)

watch(optionsOpen, async (open) => {
  await nextTick()
  if (open && optionsOpen.value && !modal.value && !lightboxUrl.value) {
    optionsPanel.value?.querySelector<HTMLElement>('.claire-options-close')?.focus()
  }
})

watch(threadId, () => {
  followingConversation.value = true
  replyAnnouncement.value = ''
}, { flush: 'sync' })

watch(collapsed, (closed) => {
  if (!closed && followingConversation.value) scrollToBottom()
})

let eventSource: EventSource | null = null
const streamState = ref<'loading' | 'ready' | 'unavailable'>('loading')
let reconnectTimer: number | null = null
let notificationTimer: number | null = null
let destroyed = false
let contextGeneration = 0
let connectionGeneration = 0
let playbackGeneration = 0
let pauseGeneration = 0
let audioGeneration = 0
let reconnectDelay = 1500
const protectedLinks = new Map<HTMLAnchorElement, { timer: number | null }>()
const protectedAudio = new Map<HTMLAudioElement, ReturnType<typeof protectAudio>>()

function clearProtectedResources(): void {
  for (const state of protectedLinks.values()) {
    if (state.timer !== null) window.clearTimeout(state.timer)
  }
  protectedLinks.clear()
  for (const binding of protectedAudio.values()) binding.dispose()
  protectedAudio.clear()
}

function captureContext(): () => boolean {
  const generation = contextGeneration
  const thread = threadId.value
  const session = sessionId.value
  return () => !destroyed && generation === contextGeneration
    && thread === threadId.value && session === sessionId.value
}

const connectionNotice = ref('')
const uncertain = 'La réception du message n’est pas confirmée.'
let recovery = 0
let admissionTimer: number | undefined
let awaitingAdmission: string | null = null

function recovered(): void {
  recovery++
  connectionNotice.value = ''
}

function endAdmission(id: string | null): void {
  if (awaitingAdmission !== id) return
  window.clearTimeout(admissionTimer)
  awaitingAdmission = null
  recovered()
}

async function diagnose(reason: 'stream' | 'slow' | 'lost', id?: string): Promise<void> {
  if (props.config.mode !== 'normal') return
  const before = recovery
  const result = await ping(props.config.baseUrl)
  if (destroyed || before !== recovery || (id && awaitingAdmission !== id)) return
  if (reason === 'stream') {
    if (!awaitingAdmission) connectionNotice.value = connectionMessage(result) || 'Connexion interrompue. Reconnexion en cours…'
  } else if (reason === 'slow') {
    if (result === 'unreachable') connectionNotice.value = `Impossible de joindre Claire pour le moment. ${uncertain}`
    if (result === 'unexpected') connectionNotice.value = `${connectionMessage(result)} ${uncertain}`
  } else {
    connectionNotice.value = `${connectionMessage(result)} ${uncertain}`.trim()
  }
}

function resetAudio(): void {
  for (const entry of chatMessages.value) {
    if (entry.id) invalidAudio.add(entry.id)
  }
  audioGeneration++
  playbackGeneration++
  browserAudio.cancelRecording()
  afterComposition = null
  browserAudio.stopPlayback()
  recording.value = false
  transcribing.value = false
  playingMessageId.value = null
  readyAudio.clear()
  partialAudio.clear()
  pendingAudio.clear()
  expectedAudio.clear()
  failedAudio.clear()
  autoPlayedAudio.clear()
}

function beginNavigation(): void {
  endAdmission(awaitingAdmission)
  pendingMessages.clear()
  terminalSubmissions.clear()
  rolledBackSubmissions.clear()
  terminalMessages.clear()
  obsoleteMessages.clear()
  streamState.value = 'loading'
  contextGeneration++
  connectionGeneration++
  eventSource?.close()
  eventSource = null
  if (reconnectTimer !== null) window.clearTimeout(reconnectTimer)
  reconnectTimer = null
  clearProtectedResources()
  client.invalidateResources()
  resetAudio()
  invalidAudio.clear()
  abandonedAudio.clear()
  resyncAudio = false
  finishResponse()
  busy.value = false
  pendingActions.clear()
  notification.value = null
  lightboxUrl.value = null
  closeModal()
}

const brainName = computed(() => selectedBrain.value?.name ?? 'Assistant indisponible')

const layoutLabel = computed(() => {
  return layoutMode.value === 'compact' ? 'Largeur 800px' : 'Plein écran'
})

const selectionBlocked = computed(() => !!choiceNotice.value || refreshingChoices.value)
const composerDisabled = computed(() => busy.value || responding.value || selectionBlocked.value)
const canStop = computed(() => props.config.stopAvailable === true && responding.value
  && activeMessageId.value !== null && activeSubmissionId.value !== null)
const assistantLoading = computed(() => responding.value && !textTransmitting.value)

function setTextTransmitting(active: boolean): void {
  if (textActivityTimer !== null) window.clearTimeout(textActivityTimer)
  textActivityTimer = null
  textTransmitting.value = active
  // SSE has no text-pause event; tolerate short gaps between chunks.
  if (active) textActivityTimer = window.setTimeout(() => setTextTransmitting(false), 1000)
}

function endpoint(path: string): string {
  return `${props.config.baseUrl}${path}`
}

async function checkedRequest(path: string, init: RequestInit = {}): Promise<Response> {
  const response = await client.request(path, init)
  if (!response.ok) throw new Error(`HTTP ${response.status}`)
  return response
}

async function withBusy(action: () => Promise<void>): Promise<void> {
  const current = captureContext()
  const pending = Symbol()
  pendingActions.add(pending)
  busy.value = true
  try {
    await action()
  } catch (error) {
    if (!current()) return
    console.error(error)
    notify('Une erreur est survenue.', 'error')
  } finally {
    pendingActions.delete(pending)
    if (current()) busy.value = pendingActions.size > 0
  }
}

function notify(text: string, variant = 'success'): void {
  if (destroyed) return
  if (notificationTimer !== null) window.clearTimeout(notificationTimer)
  notification.value = { text, variant }
  notificationTimer = window.setTimeout(() => {
    notification.value = null
    notificationTimer = null
  }, 4000)
}

function closeMenus(): void {
  const restoreFocus = optionsOpen.value
    && rootElement.value?.querySelector('.claire-options-panel')?.contains(activeElement())
  openMenu.value = null
  optionsOpen.value = false
  if (restoreFocus) void nextTick(() => {
    if (!optionsOpen.value && !modal.value && !lightboxUrl.value) {
      rootElement.value?.querySelector<HTMLElement>('.claire-options-toggle')?.focus()
    }
  })
}

function toggleMenu(name: string): void {
  openMenu.value = openMenu.value === name ? null : name
  if (openMenu.value === 'history') void loadHistory()
  if (openMenu.value === 'files') void loadFiles()
  if (openMenu.value === 'rag') void loadRag()
}

async function refreshCounters(): Promise<void> {
  const current = captureContext()
  const [history, files, rag] = await Promise.allSettled([
    client.request('/history/count'),
    client.request('/files/count'),
    client.request('/rag/count'),
  ])
  if (history.status === 'fulfilled' && history.value.ok) {
    const count = Number(await history.value.text()) || 0
    if (current()) historyCount.value = count
  }
  if (files.status === 'fulfilled' && files.value.ok) {
    const count = Number(await files.value.text()) || 0
    if (current()) filesCount.value = count
  }
  if (rag.status === 'fulfilled' && rag.value.ok) {
    const count = Number(await rag.value.text()) || 0
    if (current()) ragCount.value = count
  }
}

async function loadHistory(): Promise<void> {
  const current = captureContext()
  await withBusy(async () => {
    const data = await (await checkedRequest('/history/list')).json() as HistoryData
    if (current()) {
      histories.value = data.histories
      historyCount.value = data.histories.length
    }
  })
}

async function loadFiles(): Promise<void> {
  const current = captureContext()
  await withBusy(async () => {
    const data = await (await checkedRequest('/files/list')).json() as FileList
    if (current()) {
      files.value = data
      filesCount.value = data.files.length
    }
  })
}

async function loadRag(): Promise<void> {
  const current = captureContext()
  await withBusy(async () => {
    const data = await (await checkedRequest('/rag/list')).json() as RagData
    if (current()) {
      rag.value = data
      ragCount.value = data.documents.length
    }
  })
}

async function connectStream(): Promise<void> {
  if (destroyed) return
  streamState.value = 'loading'
  const connection = ++connectionGeneration
  const context = captureContext()
  const current = () => context() && connection === connectionGeneration
  eventSource?.close()
  eventSource = null
  if (reconnectTimer !== null) window.clearTimeout(reconnectTimer)
  reconnectTimer = null
  const retry = () => {
    if (!current()) return
    streamState.value = 'loading'
    eventSource?.close()
    eventSource = null
    resyncAudio = true
    // Complete cached sequences no longer depend on the stream connection.
    partialAudio.clear()
    for (const [messageId, requestId] of expectedAudio) {
      abandonedAudio.add(requestId)
      if (readyAudio.has(messageId)) continue
      expectedAudio.delete(messageId)
      pendingAudio.delete(messageId)
    }
    if (reconnectTimer !== null) window.clearTimeout(reconnectTimer)
    reconnectTimer = window.setTimeout(() => {
      if (current()) void connectStream()
    }, reconnectDelay * (1 + Math.random() * 0.2))
    reconnectDelay = Math.min(30000, reconnectDelay * 2)
  }
  try {
    const capability = await client.resourceToken({ type: 'stream', threadId: threadId.value, sessionId: sessionId.value })
    if (!current()) return
    if (!Number.isFinite(capability.expiresAt) || capability.expiresAt <= Date.now()) {
      throw new Error('Stream capability expired before connection')
    }
    const url = new URL(endpoint('/brain/stream'), window.location.href)
    url.searchParams.set('sessionId', sessionId.value)
    url.searchParams.set('threadId', threadId.value)
    url.searchParams.set('token', capability.token)
    eventSource = new EventSource(url)
    const source = eventSource
    const events = [
      'chat.error',
      'chat.snapshot',
      'chat.assistant.start',
      'chat.assistant.placeholder',
      'chat.assistant.update',
      'chat.assistant.done',
      'chat.assistant.stopped',
      'chat.audio.ready',
      'chat.audio.error',
      'chat.tool.update',
    ]
    for (const type of events) {
      source.addEventListener(type, (event) => {
        if (!current() || eventSource !== source) return
        try {
          handleStreamUpdate(type, JSON.parse((event as MessageEvent<string>).data) as SseUpdate)
        } catch (error) {
          console.error(error)
        }
      })
    }
    source.onerror = () => {
      if (!current() || eventSource !== source) return
      void diagnose('stream')
      retry()
    }
    source.onopen = () => {
      if (!current() || eventSource !== source) return
      reconnectDelay = 1500
      recovered()
    }
  } catch (error) {
    if (current() && error instanceof TransportError) void diagnose('stream')
    if (current() && error instanceof SessionHttpError) recovered()
    if (error instanceof SessionHttpError && [401, 403, 409, 503].includes(error.status)) {
      if (current()) {
        streamState.value = 'unavailable'
        playbackGeneration++
        browserAudio.stopPlayback()
        playingMessageId.value = null
        notify('La connexion est interrompue. Rechargez la page pour vous reconnecter.')
      }
      return
    }
    retry()
  }
}

function handleStreamUpdate(type: string, update: SseUpdate): void {
  if (update.threadId && update.threadId !== threadId.value) return
  if (update.sessionId && update.sessionId !== sessionId.value) return
  if (type === 'chat.snapshot') {
    update = { ...update, messageId: update.messageId ?? update.generation?.messageId ?? update.generationMessageId ?? undefined }
    // A stale idle snapshot is not acknowledgement of a pending stop request.
    if (stopRequested.value && update.responding === false
      && (update.messageId !== stopRequested.value
        || (!['succeeded', 'stopped', 'rolled_back'].includes(update.turnStatus ?? '')
          && !['done', 'stopped', 'error'].includes(update.generationStatus ?? '')))) return
    if (update.responding && ((update.submissionId && terminalSubmissions.has(update.submissionId))
      || (update.messageId && terminalMessages.has(update.messageId)))) return
  }
  if (type !== 'chat.snapshot' && !type.startsWith('chat.audio.') && ((update.submissionId && terminalSubmissions.has(update.submissionId))
    || (update.messageId && terminalMessages.has(update.messageId)))) return
  const pending = update.submissionId ? pendingMessages.get(update.submissionId) : undefined
  if (pending?.messageId && update.messageId && pending.messageId !== update.messageId) return
  if (pending && update.submissionId) endAdmission(update.submissionId)
  const correlatedRunning = type === 'chat.snapshot' && update.responding === true
    && update.turnStatus === 'running' && update.messageId === update.activeMessageId
    && pending?.messageId !== undefined && pending.messageId === update.messageId
  if (pending && update.messageId) pending.messageId = update.messageId
  if (type === 'chat.error' && update.error === 'addon_unavailable') void refreshChoices()
  if (type !== 'chat.snapshot' && update.rollbackConfirmed === true && update.turnStatus === 'rolled_back') {
    settleTurn(update)
    void connectStream()
    return
  }
  if (type !== 'chat.snapshot' && !type.startsWith('chat.audio.')
    && update.messageId && obsoleteMessages.has(update.messageId)) return
  if (type === 'chat.assistant.start' && activeMessageId.value && update.messageId !== activeMessageId.value) return
  if (['chat.assistant.placeholder', 'chat.assistant.update', 'chat.tool.update', 'chat.assistant.done', 'chat.assistant.stopped'].includes(type)
    && (!responding.value || (activeMessageId.value !== null && update.messageId !== activeMessageId.value))) return
  if (['chat.error', 'chat.tool.update'].includes(type)
    && activeMessageId.value !== null && update.messageId && update.messageId !== activeMessageId.value) return

  if (type === 'chat.error') {
    if (streamState.value === 'loading') streamState.value = 'unavailable'
    finishResponse()
    showGenerationError()
  } else if (type === 'chat.snapshot') {
    if (activeMessageId.value && activeMessageId.value !== update.activeMessageId) obsoleteMessages.add(activeMessageId.value)
    // A delayed pre-admission snapshot may have superseded this local generation.
    if (correlatedRunning) obsoleteMessages.delete(update.messageId!)
    settleTurn(update)
    const messages = [...(update.messages ?? [])]
    const activeId = update.responding ? update.activeMessageId : null
    const last = messages.at(-1)
    if (activeId && !messages.some(entry => entry.id === activeId) && last && !last.sent
      && /^history-message-\d+$/.test(last.id) && last.toolsCall.length > 0) {
      messages[messages.length - 1] = { ...last, id: activeId }
    }
    const live = chatMessages.value.find(entry => !entry.sent && entry.id === activeId)
    const snapshotIndex = messages.findIndex(entry => !entry.sent && entry.id === activeId)
    const snapshotEntry = messages[snapshotIndex]
    // History persists completed tool rounds; text from the current round can be newer.
    if (update.turnStatus !== 'rolled_back' && live && snapshotEntry && live.message.length > snapshotEntry.message.length
      && live.message.startsWith(snapshotEntry.message)) {
      messages[snapshotIndex] = { ...snapshotEntry, message: live.message, files: live.files }
    }
    // Queued/running snapshots can precede persistence of the submitted user turn.
    for (const [id, pending] of pendingMessages) {
      if (messages.some(entry => entry.sent && (entry.id === id || entry.submissionId === id))) {
        endAdmission(id)
        pending.persisted = true
        continue
      }
      if (pending.persisted || update.turnStatus === 'rolled_back'
        || (update.submissionId && update.submissionId !== id)) continue
      const activeIndex = messages.findIndex(entry => !entry.sent && entry.id === activeId)
      messages.splice(activeIndex < 0 ? messages.length : activeIndex, 0, pending.entry)
    }
    chatMessages.value = messages
    if (update.generationStatus === 'error' && update.turnStatus !== 'succeeded'
      && !(update.submissionId && terminalSubmissions.has(update.submissionId))) showGenerationError()
    else if (['done', 'stopped'].includes(update.generationStatus ?? '') && !failedDraft.value) generationError.value = false
    generationStopped.value = update.turnStatus === 'stopped' || update.generationStatus === 'stopped'
    if (generationStopped.value && update.messageId) {
      terminalMessages.add(update.messageId)
      invalidAudio.add(update.messageId)
    }
    const retainedAudioIds = audioThreadId === threadId.value
      ? new Set(chatMessages.value.filter(entry => !entry.sent).map(entry => entry.id))
      : new Set<string>()
    for (const cache of [readyAudio, partialAudio, pendingAudio, failedAudio, autoPlayedAudio, expectedAudio]) {
      for (const id of cache.keys()) if (!retainedAudioIds.has(id)) {
        invalidAudio.add(id)
        cache.delete(id)
      }
    }
    if (playingMessageId.value !== null && !retainedAudioIds.has(playingMessageId.value)) {
      browserAudio.stopPlayback()
      playingMessageId.value = null
    }
    audioThreadId = threadId.value
    for (const [messageId, requestId] of Object.entries(update.audioRequestIds ?? {})) {
      // Pub/Sub cannot replay results missed during the gap, including unknown requests.
      if (resyncAudio && expectedAudio.get(messageId) !== requestId) abandonedAudio.add(requestId)
      expectAutoAudio(messageId, requestId, false)
    }
    resyncAudio = false
    streamState.value = 'ready'
    if (typeof update.responding === 'boolean') {
      if (activeMessageId.value !== update.activeMessageId) setTextTransmitting(false)
      responding.value = update.responding
      activeMessageId.value = update.activeMessageId ?? null
      activeSubmissionId.value = update.responding ? update.submissionId ?? null : null
      if (!responding.value) finishResponse()
    }
    void resolvePendingTurns()
  } else if (type === 'chat.assistant.start') {
    setTextTransmitting(false)
    responding.value = true
    activeMessageId.value = update.messageId ?? null
    activeSubmissionId.value = update.submissionId ?? activeSubmissionId.value
    generationStopped.value = false
  } else if (type === 'chat.assistant.placeholder') {
    if (activeMessageId.value !== null && update.messageId !== activeMessageId.value) return
    activeMessageId.value = update.messageId ?? null
    if (update.entry && !chatMessages.value.some(entry => entry.id === update.messageId)) {
      chatMessages.value.push(update.entry)
    }
  } else if (type === 'chat.assistant.update') {
    if (update.messageId && !chatMessages.value.some(entry => entry.id === update.messageId)) {
      chatMessages.value.push({ id: update.messageId, message: '', sent: false, time: new Date().toISOString(), files: [], toolsCall: [] })
    }
    const entry = chatMessages.value.find(entry => entry.id === update.messageId)
    if (entry) {
      const text = update.message ?? ''
      if (text !== entry.message) setTextTransmitting(text.trim() !== '')
      entry.message = text
      entry.files = update.files ?? []
    }
  } else if (type === 'chat.tool.update') {
    setTextTransmitting(false)
    if (update.messageId && !chatMessages.value.some(entry => entry.id === update.messageId)) {
      chatMessages.value.push({ id: update.messageId, message: '', sent: false, time: new Date().toISOString(), files: [], toolsCall: [] })
    }
    const entry = chatMessages.value.find(entry => entry.id === update.messageId)
    if (entry) entry.toolsCall = update.toolsCall ?? []
  } else if (type === 'chat.assistant.done' || type === 'chat.assistant.stopped') {
    if (type === 'chat.assistant.stopped') {
      update = { ...update, turnStatus: 'stopped', generationStatus: 'stopped' }
      generationStopped.value = true
      if (update.messageId) invalidAudio.add(update.messageId)
    }
    settleTurn(update)
    finishResponse()
    if (type === 'chat.assistant.done') {
      replyAnnouncement.value = 'La réponse est prête.'
      expectAutoAudio(update.messageId, update.audioRequestId)
    }
  } else if (type === 'chat.audio.ready') {
    receiveReadyAudio(update)
  } else if (type === 'chat.audio.error' && update.messageId && audioEnabled.value
    && matchesAudioRequest(update)) {
    failAudio(update.messageId)
    if (update.code === 'input_too_long') notify(audioTooLongMessage, 'error')
  }
  void nextTick(() => enhanceRenderedMessages())
  if (followingConversation.value) scrollToBottom()
}

function findMessage(messageId?: string): ChatMessage | null {
  if (!messageId) return null
  return chatMessages.value.find(entry => entry.id === messageId) ?? null
}

function finishResponse(): void {
  setTextTransmitting(false)
  if (activeMessageId.value) obsoleteMessages.add(activeMessageId.value)
  responding.value = false
  activeMessageId.value = null
  activeSubmissionId.value = null
  stopRequested.value = null
  for (const entry of chatMessages.value) {
    for (const tool of entry.toolsCall) {
      if (tool.running) { tool.running = false; tool.interrupted = true }
    }
  }
}

async function stopGeneration(): Promise<void> {
  const generation = activeMessageId.value
  if (!canStop.value || !generation || stopRequested.value === generation) return
  const context = captureContext()
  const current = () => context() && activeMessageId.value === generation
  stopRequested.value = generation
  try {
    const status = await client.stopGeneration(threadId.value, generation)
    if (!current()) return
    // Acknowledgement is not completion; reconcile terminal races from durable history.
    if (['stopped', 'succeeded', 'rolled_back'].includes(status)) void connectStream()
  } catch {
    if (!current()) return
    stopRequested.value = null
    notify('La demande d’arrêt a échoué. Réessayez.', 'error')
  }
}

function showGenerationError(): void {
  generationError.value = true
}

function restoreDraft(draft: PendingSubmission): void {
  if (busy.value || composerIsComposing()) return
  const restore = async () => {
    if (!busy.value && !composerIsComposing()
      && failedDrafts.value.some(entry => entry.entry.id === draft.entry.id)) applyDraft(draft)
  }
  if (hasComposerDraft.value) {
    confirmComposerChange('Restaurer le message ?',
      'Le brouillon actuel et ses pièces jointes seront remplacés.', 'Remplacer le brouillon', restore)
  } else void restore()
}

function applyDraft(draft: PendingSubmission): void {
  message.value = draft.text
  localFiles.value = [...draft.files]
  storedFiles.value = [...draft.stored]
  if (chatFileInput.value !== null) chatFileInput.value.value = ''
  failedDrafts.value = failedDrafts.value.filter(entry => entry.entry.id !== draft.entry.id)
}

function settleTurn(result: SseUpdate): boolean {
  const id = result.submissionId
  if (!id || terminalSubmissions.has(id)) return false
  if (result.turnStatus !== 'succeeded' && result.turnStatus !== 'stopped'
    && !(result.turnStatus === 'rolled_back' && result.rollbackConfirmed === true)) return false
  terminalSubmissions.add(id)
  const draft = pendingMessages.get(id)
  pendingMessages.delete(id)
  if (result.turnStatus === 'succeeded' || result.turnStatus === 'stopped') {
    if (result.messageId) terminalMessages.add(result.messageId)
    generationStopped.value = result.turnStatus === 'stopped'
    if (activeMessageId.value === (result.messageId ?? draft?.messageId)) finishResponse()
    return true
  }
  rolledBackSubmissions.add(id)
  const generation = result.messageId ?? draft?.messageId
  if (generation) terminalMessages.add(generation)
  chatMessages.value = chatMessages.value.filter(entry => entry.id !== id
    && entry.submissionId !== id && entry.id !== generation)
  void nextTick(() => enhanceRenderedMessages())
  if (!activeMessageId.value || activeMessageId.value === generation) {
    finishResponse()
  }
  if (generation) {
    invalidAudio.add(generation)
    for (const cache of [readyAudio, partialAudio, pendingAudio, failedAudio, autoPlayedAudio, expectedAudio]) cache.delete(generation)
    if (playingMessageId.value === generation) {
      playbackGeneration++
      browserAudio.stopPlayback()
      playingMessageId.value = null
    }
  }
  showGenerationError()
  if (draft) {
    if (composerRevision === draft.revision && !composerIsComposing()) applyDraft(draft)
    else failedDrafts.value.push(draft)
  }
  return true
}

let resolvingTurns: number | null = null
async function resolvePendingTurns(): Promise<void> {
  if (resolvingTurns === contextGeneration || pendingMessages.size === 0) return
  const generation = contextGeneration
  resolvingTurns = generation
  const current = captureContext()
  try {
    for (const id of [...pendingMessages.keys()]) {
      const response = await client.request(`/brain/turn/${encodeURIComponent(id)}`)
      if (!current()) return
      if (!response.ok) continue // 404 means not journaled yet, not a failed admission.
      const result = await response.json() as SseUpdate
      if (!current()) return
      if (result.submissionId !== id || result.threadId !== threadId.value) continue
      endAdmission(id)
      if (settleTurn(result)) void connectStream()
    }
  } catch { /* A later snapshot retries unresolved outcomes without resending. */ }
  finally { if (resolvingTurns === generation) resolvingTurns = null }
}

function protectFileLink(link: HTMLAnchorElement): void {
  if (protectedLinks.has(link)) return
  const context = captureContext()
  const state: { timer: number | null } = { timer: null }
  const path = link.getAttribute('href') ?? ''
  protectedLinks.set(link, state)
  const current = () => context() && protectedLinks.get(link) === state && rootElement.value?.contains(link)
  const refresh = async () => {
    if (!current()) {
      if (protectedLinks.get(link) === state) protectedLinks.delete(link)
      return
    }
    state.timer = null
    try {
      const resource = await client.protectedResource(path)
      if (!current()) return
      link.href = resource.url
      // Keep native target/download/modifier-click behavior: only refresh href.
      if (resource.renewAt !== null) {
        state.timer = window.setTimeout(() => void refresh(), Math.max(1, resource.renewAt - Date.now()))
      }
    } catch {
      if (current()) state.timer = window.setTimeout(() => void refresh(), 5000)
    }
  }
  void refresh()
}

function enhanceRenderedMessages(scope: Element | null = rootElement.value): void {
  if (scope === null) return
  for (const [link, state] of protectedLinks) {
    if (rootElement.value?.contains(link)) continue
    if (state.timer !== null) window.clearTimeout(state.timer)
    protectedLinks.delete(link)
  }
  for (const [audio, binding] of protectedAudio) {
    if (rootElement.value?.contains(audio) && audio.dataset.protectedSrc === binding.path) continue
    binding.dispose()
    protectedAudio.delete(audio)
  }
  const current = captureContext()
  const protect = (element: HTMLImageElement, path: string) => {
    if (element.dataset.authorizedSrc !== path) element.removeAttribute('src')
    void client.protectedResource(path).then(({ url }) => {
      if (!current() || !rootElement.value?.contains(element) || element.dataset.protectedSrc !== path) return
      element.dataset.authorizedSrc = path
      if (element.src !== url) element.src = url
    }).catch(() => { /* Unauthorized or obsolete assets remain unavailable. */ })
  }
  for (const link of scope.querySelectorAll<HTMLAnchorElement>('a.claire-generated-file[href]')) {
    protectFileLink(link)
  }
  for (const image of scope.querySelectorAll<HTMLImageElement>('img.claire-generated-image')) {
    const src = image.dataset.protectedSrc ?? image.getAttribute('src') ?? ''
    protect(image, src)
  }
  for (const audio of scope.querySelectorAll<HTMLAudioElement>('audio.claire-generated-audio')) {
    const src = audio.dataset.protectedSrc ?? ''
    if (src === '') continue
    if (!protectedAudio.has(audio)) {
      const binding = protectAudio(audio, client, () => current()
        && protectedAudio.get(audio) === binding && !!rootElement.value?.contains(audio))
      protectedAudio.set(audio, binding)
    }
    void protectedAudio.get(audio)!.refresh()
  }
}

function expectAutoAudio(messageId?: string, requestId?: string | null, pending = true): void {
  if (!audioEnabled.value || !messageId || !requestId || !chatMessages.value.some(entry => entry.id === messageId)
    || invalidAudio.has(messageId) || abandonedAudio.has(requestId)) return
  const expected = expectedAudio.get(messageId)
  if (expected !== undefined && expected !== requestId) return
  expectedAudio.set(messageId, requestId)
  // Persisted identities also describe old, already delivered audio after a page reload.
  if (pending && !readyAudio.has(messageId) && !failedAudio.has(messageId)) pendingAudio.add(messageId)
}

function matchesAudioRequest(update: SseUpdate): boolean {
  return audioEnabled.value && !!update.messageId && !!update.audioRequestId
    && expectedAudio.get(update.messageId) === update.audioRequestId
    && !abandonedAudio.has(update.audioRequestId)
    && !invalidAudio.has(update.messageId) && !!findMessage(update.messageId)
}

function receiveReadyAudio(update: SseUpdate): void {
  if (!update.messageId || !matchesAudioRequest(update)) return
  const legacy = update.chunkIndex === undefined && update.chunkCount === undefined
  const index = legacy ? 0 : update.chunkIndex
  const count = legacy ? 1 : update.chunkCount
  const existing = partialAudio.get(update.messageId)
  if (typeof index !== 'number' || typeof count !== 'number'
    || !Number.isSafeInteger(index) || !Number.isSafeInteger(count) || count < 1 || count > 256
    || index < 0 || index >= count || (existing && (existing.count !== count
      || existing.requestId !== update.audioRequestId))
    || (readyAudio.has(update.messageId) && readyAudio.get(update.messageId)!.length !== count)) {
    failAudio(update.messageId)
    return
  }
  if (readyAudio.has(update.messageId) || existing?.parts.has(index)) return
  try {
    if (!update.audioData) throw new Error('Empty audio segment')
    const binary = atob(update.audioData)
    const bytes = Uint8Array.from(binary, character => character.charCodeAt(0))
    const audio = new Blob(
      [bytes],
      { type: update.mimeType || 'audio/mpeg' },
    )
    const assembly = existing ?? { requestId: update.audioRequestId!, count, parts: new Map<number, Blob>() }
    assembly.parts.set(index, audio)
    partialAudio.set(update.messageId, assembly)
    pendingAudio.add(update.messageId)
    if (assembly.parts.size !== assembly.count) return
    const sequence = Array.from({ length: assembly.count }, (_, part) => assembly.parts.get(part)!)
    partialAudio.delete(update.messageId)
    readyAudio.set(update.messageId, sequence)
    pendingAudio.delete(update.messageId)
    failedAudio.delete(update.messageId)
    if (!autoPlayedAudio.has(update.messageId)) {
      autoPlayedAudio.add(update.messageId)
      void playSpeech(update.messageId, sequence)
    }
  } catch (error) {
    console.error(error)
    failAudio(update.messageId)
  }
}

function failAudio(messageId: string): void {
  const requestId = expectedAudio.get(messageId)
  if (requestId) abandonedAudio.add(requestId)
  partialAudio.delete(messageId)
  readyAudio.delete(messageId)
  pendingAudio.delete(messageId)
  failedAudio.add(messageId)
  if (playingMessageId.value === messageId) {
    playbackGeneration++
    browserAudio.stopPlayback()
    playingMessageId.value = null
  }
}

function updateScrollPosition(): void {
  const body = chatBodyElement.value
  if (body?.clientHeight) {
    followingConversation.value = body.scrollHeight - body.scrollTop - body.clientHeight <= 48
  }
}

function scrollToBottom(event?: MouseEvent): void {
  if (event) chatBodyElement.value?.focus({ preventScroll: true })
  followingConversation.value = true
  void nextTick(() => {
    const body = chatBodyElement.value
    if (body && followingConversation.value) body.scrollTop = body.scrollHeight
  })
}

function randomRequestId(): string {
  // HTTP embed hosts expose secure random bytes, but not randomUUID.
  return typeof crypto.randomUUID === 'function'
    ? crypto.randomUUID()
    : Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
}

function optimisticMessage(text: string): string {
  replyAnnouncement.value = ''
  const id = `submission-${randomRequestId()}`
  const entry = { id, submissionId: id, message: text, sent: true, time: new Date().toISOString(), toolsCall: [], files: [] }
  pendingMessages.set(id, { entry, text: message.value, files: [...localFiles.value],
    stored: [...storedFiles.value], revision: composerRevision, persisted: false })
  chatMessages.value.push(entry)
  void nextTick(() => enhanceRenderedMessages())
  scrollToBottom()
  return id
}

async function submitMessage(): Promise<void> {
  const current = captureContext()
  const text = message.value.trim()
  if (text === '' || composerDisabled.value || composerIsComposing() || modal.value !== null) return
  const optimisticId = optimisticMessage(text)
  responding.value = true
  activeMessageId.value = null
  activeSubmissionId.value = optimisticId
  generationStopped.value = false
  const draft = pendingMessages.get(optimisticId)!
  generationError.value = false
  const data = new FormData()
  data.set('submissionId', optimisticId)
  data.set('message', text)
  data.set('threadId', threadId.value)
  data.set('sessionId', sessionId.value)
  for (const file of localFiles.value) data.append('upload_files[]', file)
  for (const file of storedFiles.value) data.append('file_ids[]', file.id)
  if (props.config.mode === 'normal') {
    endAdmission(awaitingAdmission)
    awaitingAdmission = optimisticId
  }
  try {
    const response = await client.request('/brain/messages', { method: 'POST', body: data }, () => {
      if (current() && awaitingAdmission === optimisticId) {
        admissionTimer = window.setTimeout(() => void diagnose('slow', optimisticId), 10000)
      }
    })
    if (!current()) return
    endAdmission(optimisticId)
    if (!response.ok) {
      if (response.status >= 400 && response.status < 500) {
        pendingMessages.delete(optimisticId)
        chatMessages.value = chatMessages.value.filter(entry => entry.id !== optimisticId
          && entry.submissionId !== optimisticId)
        if (await unavailable(response)) {
          if (current() && activeMessageId.value === null) finishResponse()
          return
        }
      }
      throw new Error(`HTTP ${response.status}`)
    }
    const admission = await response.json() as SseUpdate
    if (!current()) return
    if (rolledBackSubmissions.has(optimisticId)) return
    if (admission.submissionId === optimisticId && admission.messageId) {
      draft.messageId = admission.messageId
      if (!terminalSubmissions.has(optimisticId) && activeMessageId.value === null) {
        activeMessageId.value = admission.messageId
        activeSubmissionId.value = optimisticId
        responding.value = true
      }
    }
    if (composerRevision !== draft.revision || composerIsComposing()) return
    message.value = ''
    localFiles.value = []
    storedFiles.value = []
    draft.revision = composerRevision
    if (chatFileInput.value !== null) chatFileInput.value.value = ''
  } catch (error) {
    if (!current()) return
    console.error(error)
    if (terminalSubmissions.has(optimisticId)) return
    const lost = error instanceof TransportError
    if (lost) {
      if (awaitingAdmission !== optimisticId) return
      window.clearTimeout(admissionTimer)
      connectionNotice.value = uncertain
      void diagnose('lost', optimisticId)
    } else endAdmission(optimisticId)
    if (activeMessageId.value === null) finishResponse()
    if (!lost) notify('Le message n’a pas pu être envoyé.', 'error')
    void resolvePendingTurns()
  }
}

async function toggleRecording(): Promise<void> {
  const context = captureContext()
  const generation = audioGeneration
  const current = () => context() && generation === audioGeneration && audioEnabled.value
  if (recording.value) {
    recording.value = false
    browserAudio.stopRecording()
    return
  }
  if (transcribing.value || afterComposition !== null || composerDisabled.value || modal.value !== null) return
  if (!browserAudio.supported()) {
    notify('L’enregistrement audio n’est pas pris en charge par ce navigateur.', 'error')
    return
  }

  const revision = composerRevision
  const startedWithDraft = hasComposerDraft.value || composerIsComposing()
  try {
    recording.value = true
    await browserAudio.startRecording(async (audio, mediaType) => {
      if (!current()) return
      recording.value = false
      transcribing.value = true
      try {
        const transcription = await browserAudio.transcribe(
          audio,
          mediaType,
          props.config.audioTranscriptionModel,
        )
        if (!current()) return
        if (composerIsComposing()) {
          afterComposition = () => { if (current()) appendComposerText(transcription) }
          return
        }
        const autoSend = !startedWithDraft && composerRevision === revision && !modal.value
          && !composerDisabled.value && audioDictationMode.value === 'auto_send'
        appendComposerText(transcription)
        const appliedRevision = composerRevision
        await nextTick()
        if (current() && !modal.value) messageInput.value?.focus()
        if (current() && autoSend && composerRevision === appliedRevision) await submitMessage()
      } catch (error) {
        if (!current()) return
        console.error(error)
        notify('La transcription audio a échoué.', 'error')
      } finally {
        if (current()) transcribing.value = false
      }
    })
  } catch (error) {
    if (!current()) return
    recording.value = false
    console.error(error)
    notify('L’accès au microphone a été refusé ou a échoué.', 'error')
  }
}

async function toggleSpeech(action: HTMLElement): Promise<void> {
  const article = action.closest<HTMLElement>('.claire-message')
  const text = article?.querySelector<HTMLElement>('.claire-message__text')?.textContent?.trim() ?? ''
  const messageId = action.dataset.audioMessageId ?? ''
  const audio = readyAudio.get(messageId)
  if (text === '' || messageId === '') return

  if (playingMessageId.value === messageId) {
    playbackGeneration++
    browserAudio.stopPlayback()
    playingMessageId.value = null
    return
  }

  if (audio === undefined) {
    await requestSpeech(messageId, text)
    return
  }

  await playSpeech(messageId, audio)
}

async function togglePlaybackPause(action: HTMLElement): Promise<void> {
  const messageId = action.dataset.audioMessageId
  if (!audioEnabled.value || !messageId || playingMessageId.value !== messageId) return
  const attempt = ++pauseGeneration
  if (!playbackPaused.value) {
    playbackPaused.value = true
    browserAudio.pausePlayback()
    return
  }
  const context = captureContext()
  const generation = playbackGeneration
  playbackPaused.value = false
  try {
    await browserAudio.resumePlayback()
  } catch (error) {
    if (!context() || generation !== playbackGeneration || attempt !== pauseGeneration
      || playingMessageId.value !== messageId || !audioEnabled.value) return
    console.error(error)
    browserAudio.stopPlayback()
    playingMessageId.value = null
    notify('Le navigateur n’a pas pu lire le fichier audio généré.', 'error')
  }
}

async function playSpeech(messageId: string, audio: Blob[]): Promise<void> {
  if (!audioEnabled.value || !findMessage(messageId)) return
  const context = captureContext()
  const generation = ++playbackGeneration
  const current = () => context() && generation === playbackGeneration
    && audioEnabled.value && playingMessageId.value === messageId && findMessage(messageId) !== null
  try {
    playbackPaused.value = false
    playingMessageId.value = messageId
    await browserAudio.playReady(
      audio,
      (error) => {
        if (!current()) return
        playingMessageId.value = null
        if (error !== undefined) {
          console.error(error)
          notify('Le navigateur n’a pas pu lire le fichier audio généré.', 'error')
        }
      },
    )
  } catch (error) {
    if (!current()) return
    console.error(error)
    browserAudio.stopPlayback()
    playingMessageId.value = null
    notify('La synthèse vocale a échoué.', 'error')
  }
}

const audioTooLongMessage = 'Ce message dépasse la taille maximale autorisée pour la synthèse vocale.'

async function requestSpeech(messageId: string, text: string): Promise<void> {
  // Only the initial snapshot confirms that the replacement subscription is ready.
  if (streamState.value !== 'ready' || !audioEnabled.value || !findMessage(messageId)) return
  const context = captureContext()
  const generation = audioGeneration
  const audioRequestId = randomRequestId()
  const previousRequest = expectedAudio.get(messageId)
  if (previousRequest) abandonedAudio.add(previousRequest)
  partialAudio.delete(messageId)
  if (playingMessageId.value === messageId) {
    playbackGeneration++
    browserAudio.stopPlayback()
    playingMessageId.value = null
  }
  expectedAudio.set(messageId, audioRequestId)
  invalidAudio.delete(messageId)
  readyAudio.delete(messageId)
  autoPlayedAudio.delete(messageId)
  pendingAudio.add(messageId)
  failedAudio.delete(messageId)
  try {
    const response = await client.request('/brain/audio', {
      method: 'POST',
      body: new URLSearchParams({
        threadId: threadId.value,
        sessionId: sessionId.value,
        messageId,
        audioRequestId,
        text,
      }),
    })
    if (!response.ok) {
      const payload = await response.json().catch(() => null) as { error?: { code?: string } } | null
      throw new Error(payload?.error?.code === 'input_too_long' ? audioTooLongMessage : `HTTP ${response.status}`)
    }
  } catch (error) {
    if (!context() || generation !== audioGeneration || !audioEnabled.value
      || expectedAudio.get(messageId) !== audioRequestId
      || invalidAudio.has(messageId) || !findMessage(messageId)) return
    console.error(error)
    failAudio(messageId)
    notify(error instanceof Error && error.message === audioTooLongMessage
      ? audioTooLongMessage : 'La génération audio n’a pas pu démarrer.', 'error')
  }
}

function composerIsComposing(): boolean {
  // Vue's textarea v-model keeps the composition in the DOM until commit.
  return !!(messageInput.value as (HTMLTextAreaElement & { composing?: boolean }) | null)?.composing
}

watch(messageInput, (input, _, onCleanup) => {
  if (input === null) return
  const start = () => { composerRevision++ }
  const finish = () => {
    // Vue commits the composition before these listeners run (including its change fallback).
    const apply = afterComposition
    afterComposition = null
    apply?.()
  }
  input.addEventListener('compositionstart', start)
  input.addEventListener('compositionend', finish)
  input.addEventListener('change', finish)
  onCleanup(() => {
    input.removeEventListener('compositionstart', start)
    input.removeEventListener('compositionend', finish)
    input.removeEventListener('change', finish)
  })
}, { flush: 'post' })

function appendComposerText(text: string): void {
  if (text.trim() === '') return
  message.value = message.value === '' ? text : `${message.value}\n${text}`
}

function handleComposerKeydown(event: KeyboardEvent): void {
  if (event.isComposing || event.keyCode === 229 || composerIsComposing()) return
  if (event.key === 'Enter' && !event.shiftKey) {
    event.preventDefault()
    void submitMessage()
  }
}

function resizeComposer(): void {
  const input = messageInput.value
  if (input === null) return
  input.style.height = 'auto'
  input.style.height = `${Math.min(input.scrollHeight, 160)}px`
}

watch([message, collapsed], resizeComposer, { flush: 'post' })

function selectLocalFiles(event: Event): void {
  const input = event.target as HTMLInputElement
  localFiles.value = Array.from(input.files ?? [])
}

function removeLocalFile(index: number): void {
  localFiles.value.splice(index, 1)
}

function removeStoredFile(id: string): void {
  storedFiles.value = storedFiles.value.filter((file) => file.id !== id)
}

function confirmComposerChange(title: string, body: string, label: string, action: () => Promise<void>): void {
  const revision = composerRevision
  confirmAction(title, body, label, async () => {
    if (composerRevision !== revision || composerIsComposing()) {
      notify('Le brouillon a changé. Relancez l’action pour confirmer.', 'error')
      return
    }
    await action()
  })
}

function navigateConversation(action: () => Promise<void>): void {
  if (hasComposerDraft.value || failedDrafts.value.length > 0 || composerIsComposing()) {
    confirmComposerChange('Quitter la conversation ?',
      'Les brouillons non envoyés et leurs pièces jointes seront abandonnés.', 'Quitter sans conserver', action)
  } else void action()
}

function clearConversationDrafts(): void {
  message.value = ''
  localFiles.value = []
  storedFiles.value = []
  if (chatFileInput.value !== null) chatFileInput.value.value = ''
  failedDrafts.value = []
  generationError.value = false
  generationStopped.value = false
}

function createConversation(): void {
  if (selectionBlocked.value) return
  navigateConversation(startNewConversation)
}

async function startNewConversation(): Promise<void> {
  beginNavigation()
  const current = captureContext()
  await withBusy(async () => {
    const data = new URLSearchParams({ sessionId: sessionId.value })
    const response = await client.request('/history/new', { method: 'POST', body: data })
    if (!response.ok) {
      if (await unavailable(response)) return
      throw new Error(`HTTP ${response.status}`)
    }
    if (!current()) return
    const payload = await response.json() as { threadId: string; sessionId: string }
    if (!current()) return
    busy.value = false
    threadId.value = payload.threadId
    sessionId.value = payload.sessionId
    clearConversationDrafts()
    chatMessages.value = []
    connectStream()
    closeMenus()
    await refreshCounters()
  })
  if (current()) void connectStream()
}

function deleteLastExchange(): void {
  if (composerDisabled.value || composerIsComposing()) return
  if (message.value !== '') {
    confirmComposerChange('Annuler le dernier échange ?',
      'Le message restauré remplacera le texte du brouillon actuel.', 'Annuler et restaurer', undoLastExchange)
  } else void undoLastExchange()
}

async function undoLastExchange(): Promise<void> {
  const current = captureContext()
  const revision = composerRevision
  await withBusy(async () => {
    const data = new URLSearchParams({ threadId: threadId.value, sessionId: sessionId.value })
    const response = await checkedRequest('/history/exchange/last', { method: 'DELETE', body: data })
    if (!current()) return
    const payload = await response.json() as { messages?: ChatMessage[]; removedMessage?: string }
    if (!current()) return
    resetAudio()
    endAdmission(awaitingAdmission)
    pendingMessages.clear()
    chatMessages.value = payload.messages ?? []
    if (typeof payload.removedMessage === 'string') {
      const restored = payload.removedMessage
      if (composerIsComposing()) afterComposition = () => { if (current()) appendComposerText(restored) }
      else if (composerRevision !== revision) appendComposerText(restored)
      else message.value = restored
    }
    await nextTick()
    enhanceRenderedMessages()
    scrollToBottom()
  })
}

function openHistory(history: HistoryItem): void {
  navigateConversation(() => switchHistory(history))
}

async function switchHistory(history: HistoryItem): Promise<void> {
  beginNavigation()
  const current = captureContext()
  const path = `/history/open/${encodeURIComponent(history.threadId)}`
  await withBusy(async () => {
    const response = await checkedRequest(`${path}?sessionId=${encodeURIComponent(sessionId.value)}`)
    if (!current()) return
    const payload = await response.json() as { threadId: string }
    if (!current()) return
    busy.value = false
    threadId.value = payload.threadId
    chatMessages.value = []
    clearConversationDrafts()
    connectStream()
    histories.value = []
    closeMenus()
  })
  if (current()) void connectStream()
}

function deleteHistory(history: HistoryItem): void {
  const current = captureContext()
  confirmAction('Confirmer la suppression', 'Supprimer cette conversation ? Cette action est irréversible.', 'Supprimer', async () => {
    await checkedRequest(`/history/delete/${encodeURIComponent(history.threadId)}`, { method: 'DELETE' })
    if (current()) await Promise.all([loadHistory(), refreshCounters()])
  })
}

function addStoredFile(file: StoredFile): void {
  const id = file.fileId
  const name = file.filename
  if (!storedFiles.value.some((file) => file.id === id)) storedFiles.value.push({ id, name })
  notify('Fichier ajouté à la conversation.')
}

function deleteFile(file: StoredFile): void {
  const current = captureContext()
  confirmAction('Confirmer la suppression', 'Supprimer ce fichier ? Cette action est irréversible.', 'Supprimer', async () => {
    const data = await (await checkedRequest(`/files/delete/${encodeURIComponent(file.fileId)}`, { method: 'DELETE' })).json() as FileList
    if (!current()) return
    files.value = data
    filesCount.value = data.files.length
    removeStoredFile(file.fileId)
  })
}

async function uploadFile(file: File, kind: 'files' | 'rag'): Promise<boolean> {
  const current = captureContext()
  let success = false
  await withBusy(async () => {
    const body = new FormData()
    body.set('file', file)
    const response = await checkedRequest(`/${kind}/upload`, { method: 'POST', body })
    if (kind === 'files') {
      const data = await response.json() as FileList
      if (!current()) return
      files.value = data
      filesCount.value = data.files.length
    } else {
      const data = await response.json() as RagData
      if (!current()) return
      rag.value = data
      ragCount.value = data.documents.length
    }
    success = true
    notify(kind === 'files' ? 'Fichier ajouté.' : 'Document ajouté au RAG.')
  })
  return success
}

function closeModal(): void {
  modalGeneration++
  modal.value = null
}

function confirmAction(
  title: string,
  body: string,
  confirmLabel: string,
  action: () => Promise<void>,
): void {
  closeModal()
  modal.value = { title, body, confirmLabel, variant: 'danger', action, kind: 'confirm' }
}

async function confirmModal(): Promise<void> {
  const active = modal.value
  if (active === null || modalBusy.value) return
  if (active.kind === 'segments') { closeModal(); return }
  if ((active.kind === 'text' || active.kind === 'url') && !modalForm.value?.reportValidity()) return
  const context = captureContext()
  const current = () => context() && modal.value === active
  modalBusy.value = true
  try {
    if (active.kind === 'telegram') {
      // Validation/conflict responses are form state, not generic HTTP failures.
      const response = await client.request('/config/telegram', {
        method: 'POST', body: new URLSearchParams({ telegram_id: active.input ?? '' }),
      })
      if (!response.ok && response.status !== 409 && response.status !== 422) throw new Error(`HTTP ${response.status}`)
      const data = await response.json() as TelegramData
      if (!current()) return
      active.telegram = data
      if (response.ok) {
        active.input = data.telegramId ?? ''
        notify(data.success ?? 'Configuration Telegram enregistrée.')
      }
      return
    }
    if (active.kind === 'text' || active.kind === 'url') {
      const data = await (await checkedRequest(`/rag/${active.kind}`, {
        method: 'POST', body: new URLSearchParams({ name: active.name ?? '', [active.kind === 'text' ? 'content' : 'url']: active.input ?? '' }),
      })).json() as RagData
      if (!context()) return
      rag.value = data
      ragCount.value = data.documents.length
      if (current()) notify('Document ajouté au RAG.')
    } else if (active.kind === 'confirm') await active.action()
    if (current()) closeModal()
  } catch (error) {
    if (!current()) return
    console.error(error)
    notify('L’action a échoué.', 'error')
  } finally {
    modalBusy.value = false
  }
}

async function toggleRag(document: RagDocument): Promise<void> {
  const current = captureContext()
  await withBusy(async () => {
    const data = await (await checkedRequest(`/rag/toggle/${encodeURIComponent(document.documentId)}`, { method: 'POST' })).json() as RagData
    if (!current()) return
    rag.value = data
    ragCount.value = data.documents.length
  })
}

function deleteRag(document: RagDocument): void {
  const current = captureContext()
  confirmAction('Confirmer la suppression', 'Supprimer ce document RAG ? Cette action est irréversible.', 'Supprimer', async () => {
    const data = await (await checkedRequest(`/rag/delete/${encodeURIComponent(document.documentId)}`, { method: 'DELETE' })).json() as RagData
    if (!current()) return
    rag.value = data
    ragCount.value = data.documents.length
  })
}

async function openRagSegmentsModal(document: RagDocument): Promise<void> {
  closeModal()
  const generation = modalGeneration
  const current = captureContext()
  await withBusy(async () => {
    const segments = await (await checkedRequest(`/rag/segments/${encodeURIComponent(document.documentId)}`)).json() as SegmentsData
    if (!current() || generation !== modalGeneration) return
    modal.value = {
      title: 'Segments du document', confirmLabel: 'Fermer', variant: 'default', kind: 'segments', segments,
    }
  })
}

function openRagForm(kind: 'text' | 'url'): void {
  closeModal()
  modal.value = {
    title: kind === 'text' ? 'Ajouter un document texte' : 'Ajouter un document URL',
    confirmLabel: 'Ajouter', variant: 'default', kind, name: '', input: '',
  }
}

async function openTelegram(): Promise<void> {
  closeModal()
  const generation = modalGeneration
  const current = captureContext()
  await withBusy(async () => {
    const telegram = await (await checkedRequest('/config/telegram_form')).json() as TelegramData
    if (!current() || generation !== modalGeneration) return
    modal.value = {
      title: 'Configuration Telegram', confirmLabel: 'Enregistrer', variant: 'default',
      kind: 'telegram', telegram, input: telegram.telegramId ?? '',
    }
  })
}

async function postSetting(path: string, values: Record<string, string>): Promise<void> {
  await withBusy(async () => {
    await checkedRequest(path, { method: 'POST', body: new URLSearchParams(values) })
  })
}

async function unavailable(response: Response): Promise<boolean> {
  if (response.status !== 422 || (await response.json().catch(() => null))?.error !== 'addon_unavailable') return false
  void refreshChoices()
  return true
}

let choiceRevision = 0
async function refreshChoices(): Promise<void> {
  const revision = ++choiceRevision
  refreshingChoices.value = true
  try {
    const path = props.config.mode === 'normal' ? '/?choices=1' : '/embed?choices=1'
    const response = await checkedRequest(path, { headers: { Accept: 'application/json' }, cache: 'no-store' })
    const result = await response.json() as ClaireBootstrap
    if (destroyed || revision !== choiceRevision) return
    refreshedChoices.value = result
    currentBrain.value = result.currentBrain
    currentWorkflow.value = result.currentWorkflow
    brainUnavailable.value = result.brainUnavailable === true
    workflowUnavailable.value = result.workflowUnavailable === true
    refreshFailed.value = false
  } catch {
    if (revision === choiceRevision) refreshFailed.value = true
  } finally {
    if (revision === choiceRevision) refreshingChoices.value = false
  }
}

async function changeChoice(brain: boolean): Promise<void> {
  const selection = brain ? currentBrain : currentWorkflow
  const slug = selection.value
  const path = brain ? '/config/brain_avatar' : '/config/comfyui_workflow'
  await withBusy(async () => {
    try {
      await checkedRequest(path, { method: 'POST', body: new URLSearchParams({ [brain ? 'avatar' : 'workflow']: slug }) })
      if (selection.value !== slug) return
      if (brain) brainUnavailable.value = false
      else workflowUnavailable.value = false
      notify(brain ? 'Assistant sélectionné.' : 'Workflow sélectionné.')
    } catch (error) {
      if (selection.value === slug) await refreshChoices()
      throw error
    }
  })
}

async function changeMemory(): Promise<void> {
  await postSetting('/config/long_term_memory', { enabled: String(longTermMemory.value) })
}

async function changeSemanticMemory(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const enabled = input.checked
  input.checked = semanticMemory.value
  if (props.config.semanticMemoryAvailable !== true || semanticMemoryBusy.value) return
  semanticMemoryBusy.value = true
  try {
    await checkedRequest('/config/semantic-memory', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ enabled }),
    })
    if (!destroyed) semanticMemory.value = enabled
  } catch {
    notify('La préférence de mémoire sémantique n’a pas pu être enregistrée.', 'error')
  } finally {
    semanticMemoryBusy.value = false
  }
}

function clearSemanticMemory(): void {
  if (props.config.semanticMemoryAvailable !== true || semanticMemoryBusy.value) return
  confirmAction('Effacer la mémoire sémantique', 'Supprimer les extraits mémorisés ? Le profil textuel et les conversations restent inchangés. Si la mémoire sémantique reste activée, les prochains échanges terminés pourront être mémorisés.', 'Effacer', async () => {
    await checkedRequest('/config/semantic-memory/clear', { method: 'POST' })
    notify('Mémoire sémantique effacée.')
  })
}

async function changeAudioEnabled(): Promise<void> {
  if (!audioEnabled.value) {
    resetAudio()
  }
  enhanceRenderedMessages()
  await postSetting('/config/audio', { enabled: String(audioEnabled.value) })
}

async function changeAudioAutoGenerate(): Promise<void> {
  await postSetting('/config/audio', {
    auto_generate: String(audioAutoGenerate.value),
  })
}

async function changeAudioDictationMode(): Promise<void> {
  await postSetting('/config/audio', { dictation_mode: audioDictationMode.value })
}

async function changeAudioVoice(): Promise<void> {
  playbackGeneration++
  browserAudio.stopPlayback()
  playingMessageId.value = null
  await postSetting('/config/audio', { voice: audioVoice.value })
}

function rebuildMemory(): void {
  if (!longTermMemory.value) {
    notify('Activez d’abord la mémoire longue durée.', 'error')
    return
  }
  confirmAction('Reconstruire la mémoire', 'Reconstruire la mémoire depuis tout l’historique ?', 'Reconstruire', async () => {
    await checkedRequest('/config/long_term_memory/rebuild', { method: 'POST' })
    notify('Mémoire reconstruite.')
  })
}

async function toggleLayout(): Promise<void> {
  layoutMode.value = layoutMode.value === 'full' ? 'compact' : 'full'
  await postSetting('/config/layout_mode', { mode: layoutMode.value })
}

async function logout(): Promise<void> {
  {
    try {
      const response = props.config.mode === 'normal' ? await client.remember(true) : await client.request('/logout', { method: 'POST' })
      if (!response.ok) throw new Error(`HTTP ${response.status}`)
    } catch {
      notify('La déconnexion a échoué. Réessayez une fois la connexion rétablie.')
      return
    }
  }
  beginNavigation()
  clearConversationDrafts()
  destroyed = true
  client.clear()
  if (props.config.mode === 'normal') sessionStorage.removeItem('claireStreamSessionId')
  if (props.config.mode === 'normal') {
    window.location.assign(endpoint('/'))
  } else {
    rootElement.value?.dispatchEvent(new CustomEvent('claire:logout', { bubbles: true, composed: true }))
  }
}

function onRootClick(event: MouseEvent): void {
  const target = event.target as Element
  const pauseAction = target.closest<HTMLElement>('[data-audio-pause]')
  if (pauseAction !== null) {
    event.preventDefault()
    void togglePlaybackPause(pauseAction)
    return
  }
  const audioAction = target.closest<HTMLElement>('[data-audio-listen]')
  if (audioAction !== null) {
    event.preventDefault()
    void toggleSpeech(audioAction)
    return
  }
  const image = target.closest<HTMLImageElement>('.claire-generated-image')
  if (image !== null) {
    event.preventDefault()
    openImage(image)
  }
}

function openImage(image: HTMLImageElement): void {
  // Only use a source already resolved by the protected-resource pipeline.
  if (!image.getAttribute('src') || image.dataset.authorizedSrc !== image.dataset.protectedSrc) return
  image.focus()
  lightboxUrl.value = image.src
}

function onRootKeydown(event: KeyboardEvent): void {
  const dialog = lightboxElement.value ?? modalElement.value ?? (optionsOpen.value ? optionsPanel.value : null)
  if (event.key === 'Tab' && dialog) {
    const elements = focusableElements(dialog)
    const first = elements[0] ?? dialog
    const last = elements.at(-1) ?? dialog
    const active = activeElement()
    if (!active || !dialog.contains(active) || active === dialog
      || (event.shiftKey ? active === first : active === last)) {
      event.preventDefault()
      const target = event.shiftKey ? last : first
      target.focus()
    }
  }
  if (event.key === 'Escape' && (lightboxUrl.value || modal.value || optionsOpen.value || openMenu.value)) {
    event.stopPropagation()
    handleEscape(event)
    return
  }
  const target = event.target
  if ((event.key === 'Enter' || event.key === ' ') && target instanceof HTMLImageElement
    && target.matches('.claire-generated-image[role="button"]')) {
    event.preventDefault()
    openImage(target)
  }
}

function handleEscape(event: KeyboardEvent): void {
  if (event.key !== 'Escape') return
  if (lightboxUrl.value !== null) lightboxUrl.value = null
  else if (modal.value !== null) closeModal()
  else {
    const trigger = !optionsOpen.value && openMenu.value
      ? rootElement.value?.querySelector<HTMLElement>(`[data-panel="${openMenu.value}"]`)
      : null
    closeMenus()
    trigger?.focus()
  }
}

onMounted(() => {
  connectStream()
  void refreshCounters()
})

onBeforeUnmount(() => {
  destroyed = true
  window.clearTimeout(admissionTimer)
  setTextTransmitting(false)
  clearProtectedResources()
  eventSource?.close()
  eventSource = null
  if (reconnectTimer !== null) window.clearTimeout(reconnectTimer)
  if (notificationTimer !== null) window.clearTimeout(notificationTimer)
  browserAudio.destroy()
  readyAudio.clear()
  partialAudio.clear()
  pendingAudio.clear()
  failedAudio.clear()
  autoPlayedAudio.clear()
  client.destroy()
})
</script>

<template>
  <div
    id="claire-embed-container"
    ref="rootElement"
    class="claire-app"
    :data-mode="config.mode"
    :data-layout="layoutMode"
    :style="theme.tokens"
    :data-theme="theme.preset"
    :data-theme-controls="theme.variants.controls"
    :data-theme-effects="theme.variants.effects"
    @click="onRootClick"
    @keydown="onRootKeydown"
  >
    <div v-if="config.mode === 'embed'" class="claire-embed-wrapper" :inert.attr="modal || lightboxUrl ? true : undefined">
      <div class="claire-embed" :class="{ 'is-collapsed': collapsed }">
        <nav class="claire-embed-toolbar" aria-label="Menu embed" @click.self="collapsed = !collapsed">
          <button class="claire-embed-toolbar__left" type="button" :aria-label="`${collapsed ? 'Ouvrir' : 'Réduire'} la conversation avec ${brainName}`" :aria-expanded="!collapsed" @click="collapsed = !collapsed">
            <img v-if="portrait && !portraitFailed" :key="portrait" class="claire-embed-toolbar__avatar" :src="portrait" alt="" width="32" height="32" @error="portraitFailed = true">
            <ClaireIcon v-else class="claire-embed-toolbar__avatar" name="user" />
            <span class="claire-embed-toolbar__title">{{ brainName }}</span>
          </button>
          <div class="claire-embed-toolbar__right">
              <button class="claire-embed-toolbar__item" type="button" title="Nouvelle conversation" aria-label="Nouvelle conversation" :disabled="selectionBlocked" @click="createConversation"><ClaireIcon name="plus" /></button>
                <button v-if="config.user" class="claire-embed-toolbar__item" type="button" title="Compte" aria-label="Compte" data-panel="account" :aria-expanded="openMenu === 'account'" @click="toggleMenu('account')"><ClaireIcon name="user" /></button>
                <div class="claire-embed-toolbar__dropdown">
                  <button id="claire-rag-toggle" class="claire-embed-toolbar__item" type="button" title="Documents RAG" aria-label="Documents RAG" data-panel="rag" :aria-expanded="openMenu === 'rag'" @click="toggleMenu('rag')"><ClaireIcon name="rag" /><span id="claire-rag-count-badge" class="claire-embed-toolbar__badge">{{ ragCount }}</span></button>
                  <div v-if="openMenu === 'rag'" id="claire-rag-list" class="claire-embed-toolbar__subpanel is-visible claire-rag-root"><RagList :data="rag" :busy="busy" :upload="file => uploadFile(file, 'rag')" @segments="openRagSegmentsModal" @toggle="toggleRag" @delete="deleteRag" @text="openRagForm('text')" @url="openRagForm('url')" /></div>
                </div>
                <div class="claire-embed-toolbar__dropdown">
              <button id="claire-files-toggle" class="claire-embed-toolbar__item" type="button" title="Fichiers" aria-label="Fichiers" data-panel="files" :aria-expanded="openMenu === 'files'" @click="toggleMenu('files')"><ClaireIcon name="file" /><span id="claire-files-count-badge" class="claire-embed-toolbar__badge">{{ filesCount }}</span></button>
              <div v-if="openMenu === 'files'" id="claire-files-list" class="claire-embed-toolbar__subpanel is-visible claire-files-root"><FilesList :data="files" :busy="busy" :upload="file => uploadFile(file, 'files')" @add="addStoredFile" @delete="deleteFile" /></div>
            </div>
            <div class="claire-embed-toolbar__dropdown">
              <button id="claire-history-toggle" class="claire-embed-toolbar__item" type="button" title="Historique" aria-label="Historique" data-panel="history" :aria-expanded="openMenu === 'history'" @click="toggleMenu('history')"><ClaireIcon name="history" /><span id="claire-history-count-badge" class="claire-embed-toolbar__badge">{{ historyCount }}</span></button>
              <div v-if="openMenu === 'history'" id="claire-history-list" class="claire-embed-toolbar__subpanel is-visible"><HistoryList :histories="histories" :busy="busy" @open="openHistory" @delete="deleteHistory" /></div>
            </div>
            <div class="claire-embed-toolbar__dropdown">
              <button class="claire-embed-toolbar__item" type="button" title="Préférences" aria-label="Préférences" data-panel="preferences" :aria-expanded="openMenu === 'preferences'" @click="toggleMenu('preferences')"><ClaireIcon name="settings" /></button>
              <div v-if="openMenu === 'preferences'" class="claire-embed-toolbar__subpanel claire-embed-toolbar__subpanel--prefs is-visible">
                 <h2 class="claire-options__heading">Assistant</h2>
                <label class="claire-embed-toolbar__subpanel-section">Profil
                  <select id="claire-brain-selector" v-model="currentBrain" :disabled="refreshingChoices || noAssistants" @change="changeChoice(true)">
                    <option v-if="noAssistants" disabled :value="currentBrain">Aucun assistant actif</option>
                    <option v-else-if="!selectedBrain" disabled :value="currentBrain">Indisponible : {{ currentBrain }}</option>
                    <option v-for="brain in choices.brains" :key="brain.slug" :value="brain.slug">{{ brain.name }}</option>
                  </select>
                </label>
                <label v-if="choices.comfyuiEnabled" class="claire-embed-toolbar__subpanel-section">Workflow
                  <select id="claire-comfyui-workflow-selector" v-model="currentWorkflow" :disabled="refreshingChoices" @change="changeChoice(false)">
                    <option v-if="workflowUnavailable" disabled :value="choices.currentWorkflow">Indisponible : {{ choices.currentWorkflow }}</option>
                    <option v-for="workflow in choices.workflows" :key="workflow.slug" :value="workflow.slug">{{ workflow.label }}</option>
                  </select>
                </label>
                 <h2 class="claire-options__heading">Mémoire</h2>
                 <label class="claire-embed-toolbar__subpanel-section">Mémoire longue durée <input id="claire-long-term-memory" v-model="longTermMemory" type="checkbox" role="switch" @change="changeMemory"></label>
                <button id="claire-rebuild-long-term-memory" class="claire-embed-toolbar__subpanel-section claire-memory-rebuild" type="button" @click="rebuildMemory">Reconstruire depuis l’historique</button>
                <template v-if="config.semanticMemoryAvailable === true">
                  <label class="claire-embed-toolbar__subpanel-section">Mémoire sémantique <input id="claire-semantic-memory" :checked="semanticMemory" type="checkbox" role="switch" aria-describedby="claire-semantic-memory-help" :disabled="semanticMemoryBusy || modalBusy" @change="changeSemanticMemory"></label>
                  <p id="claire-semantic-memory-help" class="claire-semantic-memory-help">{{ semanticMemoryHelp }}</p>
                  <button class="claire-embed-toolbar__subpanel-section" type="button" :disabled="semanticMemoryBusy || modalBusy" @click="clearSemanticMemory">Effacer la mémoire sémantique</button>
                </template>
                 <h2 v-if="config.audioAvailable" class="claire-options__heading">Audio</h2>
                <label v-if="config.audioAvailable" class="claire-embed-toolbar__subpanel-section">Audio <input v-model="audioEnabled" type="checkbox" role="switch" @change="changeAudioEnabled"></label>
                <label v-if="config.audioAvailable && audioEnabled" class="claire-embed-toolbar__subpanel-section">Voix
                  <select v-model="audioVoice" @change="changeAudioVoice"><option v-for="voice in config.audioVoices" :key="voice.id" :value="voice.id">{{ voice.label }}</option></select>
                </label>
                <label v-if="config.audioAvailable && audioEnabled" class="claire-embed-toolbar__subpanel-section">Génération automatique <input v-model="audioAutoGenerate" type="checkbox" role="switch" @change="changeAudioAutoGenerate"></label>
                <label v-if="config.audioAvailable && audioEnabled" class="claire-embed-toolbar__subpanel-section">Après dictée
                  <select v-model="audioDictationMode" @change="changeAudioDictationMode"><option value="review">Relire avant envoi</option><option value="auto_send">Envoyer automatiquement</option></select>
                </label>
              </div>
            </div>
            <div v-if="openMenu === 'account' && config.user" class="claire-embed-toolbar__subpanel claire-embed-toolbar__subpanel--account is-visible">
              <div class="claire-embed-toolbar__subpanel-section">{{ config.user.displayName }}</div>
              <button class="claire-embed-toolbar__subpanel-section" type="button" @click="openTelegram">Configuration Telegram</button>
              <button class="claire-embed-toolbar__subpanel-section" type="button" @click="logout">Se déconnecter</button>
            </div>
          </div>
        </nav>
        <section class="claire-chat-panel"><div class="claire-chat-shell">
          <main ref="chatBodyElement" class="claire-chat-body" tabindex="-1" aria-label="Conversation" @scroll.passive="updateScrollPosition">
            <div id="claire-chat-stream" :data-thread-id="threadId" :data-stream-session-id="sessionId" style="display: contents"><div id="claire-messages" ref="messagesElement" class="claire-messages"><ChatMessages :messages="chatMessages" :active-message-id="activeMessageId" :loading="assistantLoading" :syncing="streamState === 'loading' && !responding && !generationError" :audio-enabled="audioEnabled" :playing="playingMessageId" :paused="playbackPaused" :pending="pendingAudio" :ready="readyAudio" :failed="failedAudio" /></div></div>
          </main>
          <button v-if="!followingConversation && chatMessages.length" id="claire-scroll-down-btn" class="claire-scroll-down-button" type="button" @click="scrollToBottom"><ClaireIcon name="arrow-down" /> Revenir au dernier message</button>
          <footer class="claire-chat-input">
            <p v-if="choiceNotice" class="claire-turn-notice" role="status">{{ choiceNotice }} <button class="claire-btn claire-btn--secondary" :disabled="refreshingChoices" @click="refreshChoices">Actualiser</button></p>
            <p v-if="stopRequested || generationStopped" class="claire-turn-notice" role="status">{{ stopRequested ? 'Arrêt demandé. Un outil en cours peut encore se terminer ; ses effets ne sont pas annulés.' : 'Génération arrêtée. Le texte partiel a été conservé.' }}</p>
            <div v-if="generationError || failedDraft" class="claire-is-visible claire-turn-notice" id="claire-history-tooltip-banner" data-variant="error" role="alert"><span v-if="generationError">Désolé, une erreur est survenue lors du traitement de votre message.</span><span v-else>Un message échoué et ses pièces jointes peuvent être restaurés.</span>
              <div class="claire-turn-notice__actions"><button v-if="failedDraft" class="claire-btn claire-btn--secondary" type="button" @click="restoreDraft(failedDraft)">Restaurer le message et ses pièces jointes</button>
                <button v-if="generationError" class="claire-btn claire-btn--secondary" type="button" aria-label="Fermer la notification" @click="generationError = false">Fermer</button></div>
            </div>
             <form id="claire-brain-chat" class="claire-chat-input__form" @submit.prevent="submitMessage">
            <label class="claire-chat-icon-btn claire-chat-icon-btn--upload claire-chat-input__toggleable" for="claire-chat-upload" aria-label="Joindre un fichier" :aria-disabled="composerDisabled">
              <ClaireIcon name="paperclip" />
            </label>
            <input id="claire-thread-id-input" type="hidden" :value="threadId">
            <input id="claire-session-id-input" type="hidden" :value="sessionId">
            <input id="claire-chat-upload" ref="chatFileInput" class="claire-chat-input__file" type="file" multiple :accept="config.acceptedExt" :disabled="composerDisabled" @change="selectLocalFiles">
            <span id="claire-chat-attached-files-chat" class="claire-chat-attached"><span v-for="(file, index) in localFiles" :key="`${file.name}-${file.lastModified}`" class="claire-chat-chip">{{ file.name }}<button type="button" aria-label="Retirer le fichier" :disabled="composerDisabled" @click="removeLocalFile(index)"><ClaireIcon name="close" /></button></span><span v-for="file in storedFiles" :key="file.id" class="claire-chat-chip">{{ file.name }}<button type="button" aria-label="Retirer le fichier" :disabled="composerDisabled" @click="removeStoredFile(file.id)"><ClaireIcon name="close" /></button></span></span>
             <textarea ref="messageInput" v-model="message" class="claire-chat-input__field claire-chat-input__field--multiline" aria-label="Votre message" :placeholder="responding ? '' : 'Votre message…'" rows="1" required :disabled="composerDisabled" @keydown="handleComposerKeydown"></textarea>
            <button v-if="config.audioAvailable && audioEnabled" class="claire-chat-icon-btn claire-chat-input__toggleable" :class="{ 'claire-is-recording': recording }" type="button" :aria-label="recording ? 'Arrêter l’enregistrement' : 'Dicter un message'" :disabled="composerDisabled || transcribing" @click="toggleRecording"><ClaireIcon name="microphone" /></button>
            <div class="claire-chat-input__actions">
              <button class="claire-chat-icon-btn claire-chat-input__toggleable" type="button" aria-label="Annuler le dernier échange" :disabled="composerDisabled" @click="deleteLastExchange"><ClaireIcon name="undo" /></button>
              <button v-if="canStop" class="claire-chat-icon-btn" type="button" :aria-label="stopRequested ? 'Arrêt demandé' : 'Arrêter la génération'" :title="stopRequested ? 'Arrêt demandé' : 'Arrêter la génération'" :disabled="stopRequested !== null" :aria-busy="stopRequested !== null" @click="stopGeneration"><ClaireIcon name="stop" /></button>
              <button v-else class="claire-chat-icon-btn" type="submit" aria-label="Envoyer" :disabled="composerDisabled || message.trim() === ''"><ClaireIcon name="send" /></button>
            </div>
          </form></footer>
        </div></section>
      </div>
    </div>

    <section v-else class="claire-chat-panel">
        <div class="claire-chat-shell" :inert.attr="optionsOpen || modal || lightboxUrl ? true : undefined">
          <header class="claire-chat-header">
            <div class="claire-chat-header__main">
              <img v-if="portrait && !portraitFailed" :key="portrait" class="claire-chat-header__avatar" :src="portrait" alt="" @error="portraitFailed = true">
              <ClaireIcon v-else class="claire-chat-header__avatar" name="user" />
              <div class="claire-chat-header__info"><span class="claire-chat-header__title">{{ brainName }}</span><span v-if="selectedBrain" class="claire-chat-header__subtitle">{{ brainInfo.description }}</span></div>
            </div>
            <button class="claire-options-toggle" :class="{ 'claire-is-active': optionsOpen }" type="button" aria-label="Ouvrir le menu" :aria-expanded="optionsOpen" @click="optionsOpen ? closeMenus() : (optionsOpen = true)">
              <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
              </svg>
            </button>
          </header>
          <main ref="chatBodyElement" class="claire-chat-body" tabindex="-1" aria-label="Conversation" @scroll.passive="updateScrollPosition">
            <div id="claire-chat-stream" :data-thread-id="threadId" :data-stream-session-id="sessionId" style="display: contents"><div id="claire-messages" ref="messagesElement" class="claire-messages"><ChatMessages :messages="chatMessages" :active-message-id="activeMessageId" :loading="assistantLoading" :syncing="streamState === 'loading' && !responding && !generationError" :audio-enabled="audioEnabled" :playing="playingMessageId" :paused="playbackPaused" :pending="pendingAudio" :ready="readyAudio" :failed="failedAudio" /></div></div>
          </main>
          <button v-if="!followingConversation && chatMessages.length" id="claire-scroll-down-btn" class="claire-scroll-down-button" type="button" @click="scrollToBottom"><ClaireIcon name="arrow-down" /> Revenir au dernier message</button>
          <footer class="claire-chat-input">
            <p v-if="choiceNotice" class="claire-turn-notice" role="status">{{ choiceNotice }} <button class="claire-btn claire-btn--secondary" :disabled="refreshingChoices" @click="refreshChoices">Actualiser</button></p>
            <p v-if="stopRequested || generationStopped" class="claire-turn-notice" role="status">{{ stopRequested ? 'Arrêt demandé. Un outil en cours peut encore se terminer ; ses effets ne sont pas annulés.' : 'Génération arrêtée. Le texte partiel a été conservé.' }}</p>
            <div v-if="generationError || failedDraft" class="claire-is-visible claire-turn-notice" id="claire-history-tooltip-banner" data-variant="error" role="alert"><span v-if="generationError">Désolé, une erreur est survenue lors du traitement de votre message.</span><span v-else>Un message échoué et ses pièces jointes peuvent être restaurés.</span>
              <div class="claire-turn-notice__actions"><button v-if="failedDraft" class="claire-btn claire-btn--secondary" type="button" @click="restoreDraft(failedDraft)">Restaurer le message et ses pièces jointes</button>
                <button v-if="generationError" class="claire-btn claire-btn--secondary" type="button" aria-label="Fermer la notification" @click="generationError = false">Fermer</button></div>
            </div>
             <form id="claire-brain-chat" class="claire-chat-input__form" @submit.prevent="submitMessage">
            <label class="claire-chat-icon-btn claire-chat-icon-btn--upload claire-chat-input__toggleable" for="claire-chat-upload" aria-label="Joindre un fichier" :aria-disabled="composerDisabled">
              <ClaireIcon name="paperclip" />
            </label>
            <input id="claire-thread-id-input" type="hidden" :value="threadId">
            <input id="claire-session-id-input" type="hidden" :value="sessionId">
            <input id="claire-chat-upload" ref="chatFileInput" class="claire-chat-input__file" type="file" multiple :accept="config.acceptedExt" :disabled="composerDisabled" @change="selectLocalFiles">
            <span id="claire-chat-attached-files-chat" class="claire-chat-attached"><span v-for="(file, index) in localFiles" :key="`${file.name}-${file.lastModified}`" class="claire-chat-chip">{{ file.name }}<button type="button" aria-label="Retirer le fichier" :disabled="composerDisabled" @click="removeLocalFile(index)"><ClaireIcon name="close" /></button></span><span v-for="file in storedFiles" :key="file.id" class="claire-chat-chip">{{ file.name }}<button type="button" aria-label="Retirer le fichier" :disabled="composerDisabled" @click="removeStoredFile(file.id)"><ClaireIcon name="close" /></button></span></span>
             <textarea ref="messageInput" v-model="message" class="claire-chat-input__field claire-chat-input__field--multiline" aria-label="Votre message" :placeholder="responding ? '' : 'Votre message…'" rows="1" required :disabled="composerDisabled" @keydown="handleComposerKeydown"></textarea>
            <button v-if="config.audioAvailable && audioEnabled" class="claire-chat-icon-btn claire-chat-input__toggleable" :class="{ 'claire-is-recording': recording }" type="button" :aria-label="recording ? 'Arrêter l’enregistrement' : 'Dicter un message'" :disabled="composerDisabled || transcribing" @click="toggleRecording"><ClaireIcon name="microphone" /></button>
            <div class="claire-chat-input__actions">
              <button class="claire-chat-icon-btn claire-chat-input__toggleable" type="button" aria-label="Annuler le dernier échange" :disabled="composerDisabled" @click="deleteLastExchange"><ClaireIcon name="undo" /></button>
              <button v-if="canStop" class="claire-chat-icon-btn" type="button" :aria-label="stopRequested ? 'Arrêt demandé' : 'Arrêter la génération'" :title="stopRequested ? 'Arrêt demandé' : 'Arrêter la génération'" :disabled="stopRequested !== null" :aria-busy="stopRequested !== null" @click="stopGeneration"><ClaireIcon name="stop" /></button>
              <button v-else class="claire-chat-icon-btn" type="submit" aria-label="Envoyer" :disabled="composerDisabled || message.trim() === ''"><ClaireIcon name="send" /></button>
            </div>
          </form></footer>
        </div>
      <div class="claire-options-backdrop" :class="{ 'claire-is-visible': optionsOpen }" @click="closeMenus"></div>
       <aside ref="optionsPanel" class="claire-options-panel" :class="{ 'claire-is-open': optionsOpen }" :inert.attr="!optionsOpen || modal || lightboxUrl ? true : undefined" :role="optionsOpen && !modal && !lightboxUrl ? 'dialog' : undefined" :aria-modal="optionsOpen && !modal && !lightboxUrl ? 'true' : undefined" :aria-label="`Menu de ${brainName}`" tabindex="-1">
        <button class="claire-options-close" type="button" aria-label="Fermer" @click="closeMenus"><ClaireIcon name="close" /></button>
         <section class="claire-options-panel__section"><h2 class="claire-options-panel__title">Conversations</h2>
          <button class="claire-options-item" type="button" :disabled="selectionBlocked" @click="createConversation"><span class="claire-options-item__label">Nouvelle conversation</span></button>
           <button id="claire-history-toggle" class="claire-options-item" type="button" :aria-expanded="openMenu === 'history'" @click="toggleMenu('history')"><span class="claire-options-item__label">Historique des conversations</span><span id="claire-history-count-badge" class="claire-options-item__badge">{{ historyCount }}</span></button>
          <div v-if="openMenu === 'history'" id="claire-history-list" class="claire-options-subpanel"><HistoryList :histories="histories" :busy="busy" @open="openHistory" @delete="deleteHistory" /></div>
        </section>
         <section class="claire-options-panel__section"><h2 class="claire-options-panel__title">Données</h2>
           <button id="claire-files-toggle" class="claire-options-item" type="button" :aria-expanded="openMenu === 'files'" @click="toggleMenu('files')"><span class="claire-options-item__label">Fichiers</span><span id="claire-files-count-badge" class="claire-options-item__badge">{{ filesCount }}</span></button>
          <div v-if="openMenu === 'files'" id="claire-files-list" class="claire-options-subpanel claire-files-root"><FilesList :data="files" :busy="busy" :upload="file => uploadFile(file, 'files')" @add="addStoredFile" @delete="deleteFile" /></div>
           <button id="claire-rag-toggle" class="claire-options-item" type="button" :aria-expanded="openMenu === 'rag'" @click="toggleMenu('rag')"><span class="claire-options-item__label">Documents RAG</span><span id="claire-rag-count-badge" class="claire-options-item__badge">{{ ragCount }}</span></button>
          <div v-if="openMenu === 'rag'" id="claire-rag-list" class="claire-options-subpanel claire-rag-root"><RagList :data="rag" :busy="busy" :upload="file => uploadFile(file, 'rag')" @segments="openRagSegmentsModal" @toggle="toggleRag" @delete="deleteRag" @text="openRagForm('text')" @url="openRagForm('url')" /></div>
        </section>
         <section class="claire-options-panel__section"><h2 class="claire-options-panel__title">Préférences</h2>
          <label class="claire-options-item"><span class="claire-options-item__label">Assistant</span>
            <select id="claire-brain-selector" v-model="currentBrain" :disabled="refreshingChoices || noAssistants" @change="changeChoice(true)">
              <option v-if="noAssistants" disabled :value="currentBrain">Aucun assistant actif</option>
              <option v-else-if="!selectedBrain" disabled :value="currentBrain">Indisponible : {{ currentBrain }}</option>
              <option v-for="brain in choices.brains" :key="brain.slug" :value="brain.slug">{{ brain.name }}</option>
            </select>
          </label>
          <label v-if="choices.comfyuiEnabled" class="claire-options-item"><span class="claire-options-item__label">Workflow ComfyUI</span>
            <select id="claire-comfyui-workflow-selector" v-model="currentWorkflow" :disabled="refreshingChoices" @change="changeChoice(false)">
              <option v-if="workflowUnavailable" disabled :value="choices.currentWorkflow">Indisponible : {{ choices.currentWorkflow }}</option>
              <option v-for="workflow in choices.workflows" :key="workflow.slug" :value="workflow.slug">{{ workflow.label }}</option>
            </select>
          </label>
          <label class="claire-options-item"><span class="claire-options-item__label">Mémoire longue durée</span><input id="claire-long-term-memory" v-model="longTermMemory" type="checkbox" role="switch" @change="changeMemory"></label>
          <button id="claire-rebuild-long-term-memory" class="claire-options-item" type="button" @click="rebuildMemory"><span class="claire-options-item__label">Reconstruire la mémoire depuis l’historique</span></button>
          <template v-if="config.semanticMemoryAvailable === true">
            <label class="claire-options-item"><span class="claire-options-item__label">Mémoire sémantique</span><input id="claire-semantic-memory" :checked="semanticMemory" type="checkbox" role="switch" aria-describedby="claire-semantic-memory-help" :disabled="semanticMemoryBusy || modalBusy" @change="changeSemanticMemory"></label>
            <p id="claire-semantic-memory-help" class="claire-semantic-memory-help">{{ semanticMemoryHelp }}</p>
            <button class="claire-options-item" type="button" :disabled="semanticMemoryBusy || modalBusy" @click="clearSemanticMemory"><span class="claire-options-item__label">Effacer la mémoire sémantique</span></button>
          </template>
          <label v-if="config.audioAvailable" class="claire-options-item"><span class="claire-options-item__label">Audio</span><input v-model="audioEnabled" type="checkbox" role="switch" @change="changeAudioEnabled"></label>
          <label v-if="config.audioAvailable && audioEnabled" class="claire-options-item"><span class="claire-options-item__label">Voix</span><select v-model="audioVoice" @change="changeAudioVoice"><option v-for="voice in config.audioVoices" :key="voice.id" :value="voice.id">{{ voice.label }}</option></select></label>
          <label v-if="config.audioAvailable && audioEnabled" class="claire-options-item"><span class="claire-options-item__label">Génération audio automatique</span><input v-model="audioAutoGenerate" type="checkbox" role="switch" @change="changeAudioAutoGenerate"></label>
          <label v-if="config.audioAvailable && audioEnabled" class="claire-options-item"><span class="claire-options-item__label">Après dictée</span><select v-model="audioDictationMode" @change="changeAudioDictationMode"><option value="review">Relire avant envoi</option><option value="auto_send">Envoyer automatiquement</option></select></label>
          <button id="claire-toggle-layout-mode" class="claire-options-item" type="button" @click="toggleLayout"><span class="claire-options-item__label">Mode largeur</span><span class="claire-options-item__badge">{{ layoutLabel }}</span></button>
        </section>
         <section v-if="config.user" class="claire-options-panel__section"><h2 class="claire-options-panel__title">Compte</h2>
          <div class="claire-options-item"><span class="claire-options-item__label">{{ config.user.displayName }}</span></div>
          <button class="claire-options-item" type="button" @click="openTelegram"><span class="claire-options-item__label">Configuration Telegram</span></button>
          <button class="claire-options-item" type="button" @click="logout"><span class="claire-options-item__label">Se déconnecter</span></button>
        </section>
        <slot name="adminButton" />
      </aside>
    </section>

    <slot v-if="config.mode === 'normal'" name="administration" :client="client" :refresh="refreshChoices" />
    <span class="claire-visually-hidden" role="status">{{ replyAnnouncement }}</span>
    <div v-if="modal" class="claire-modal-backdrop claire-is-visible" @click="closeModal"></div>
    <div v-if="modal" ref="modalElement" class="claire-modal claire-is-open" role="dialog" aria-modal="true" aria-labelledby="claire-modal-title" tabindex="-1" :aria-busy="modalBusy" :data-variant="modal.variant">
      <div class="claire-modal__container">
        <div class="claire-modal__header"><h2 id="claire-modal-title" class="claire-modal__title">{{ modal.title }}</h2><button class="claire-modal__close" type="button" aria-label="Fermer" @click="closeModal"><ClaireIcon name="close" /></button></div>
        <div class="claire-modal__body">
          <RagSegments v-if="modal.kind === 'segments'" :data="modal.segments" />
          <TelegramConfig v-else-if="modal.kind === 'telegram'" v-model="modal.input" :data="modal.telegram" :busy="modalBusy" @submit="confirmModal" />
          <form v-else-if="modal.kind === 'text' || modal.kind === 'url'" ref="modalForm" @submit.prevent="confirmModal">
            <label class="claire-modal__field"><span>Nom</span><input v-model="modal.name" type="text" required maxlength="255" :disabled="modalBusy"></label>
            <label class="claire-modal__field"><span>{{ modal.kind === 'text' ? 'Contenu' : 'URL' }}</span><textarea v-if="modal.kind === 'text'" v-model="modal.input" rows="6" required :disabled="modalBusy"></textarea><input v-else v-model="modal.input" type="url" required :disabled="modalBusy"></label>
          </form>
          <template v-else-if="modal.kind === 'confirm'">{{ modal.body }}</template>
        </div>
        <div class="claire-modal__footer"><button class="claire-btn claire-btn--secondary" type="button" @click="closeModal">{{ modal.kind === 'telegram' ? 'Fermer' : 'Annuler' }}</button><button class="claire-btn claire-btn--primary" type="button" :disabled="busy || modalBusy" @click="confirmModal">{{ modal.confirmLabel }}</button></div>
      </div>
    </div>
    <div v-if="busy || modalBusy || transcribing" class="claire-global-action-indicator claire-is-requesting" role="status"><div class="claire-global-action-indicator__pill"><span class="claire-global-action-indicator__spinner"></span><span>{{ transcribing ? 'Transcription en cours...' : 'Action en cours...' }}</span></div></div>
    <div v-if="!generationError && !failedDraft && (notification || connectionNotice)" class="claire-is-visible" id="claire-history-tooltip-banner" :data-variant="notification?.variant ?? 'error'" role="status">{{ notification?.text || connectionNotice }}</div>
    <div v-if="lightboxUrl" ref="lightboxElement" class="claire-image-lightbox claire-is-open" role="dialog" aria-modal="true" aria-label="Image agrandie" tabindex="-1" @click="lightboxUrl = null"><div class="claire-image-lightbox__backdrop"></div><div class="claire-image-lightbox__content"><button class="claire-image-lightbox__close" type="button" aria-label="Fermer l’image agrandie" @click.stop="lightboxUrl = null"><ClaireIcon name="close" /></button><img class="claire-image-lightbox__img" :src="lightboxUrl" alt="Image agrandie"></div></div>
  </div>
</template>
