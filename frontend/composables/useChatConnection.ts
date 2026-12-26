import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'
import { connectionMessage, ping, TransportError } from '../services/connection'
import { SessionHttpError, type SessionClient } from '../services/session-client'
import type { ClaireBootstrap, SseUpdate } from '../types'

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
const uncertain = 'La réception du message n’est pas confirmée.'

interface ChatConnectionOptions {
  client: SessionClient
  config: () => ClaireBootstrap
  threadId: Ref<string>
  sessionId: Ref<string>
  onUpdate: (type: string, update: SseUpdate) => void
  onRetry: () => void
  onUnavailable: () => void
}

export function useChatConnection(options: ChatConnectionOptions) {
  const { client, config, threadId, sessionId } = options
  const streamState = ref<'loading' | 'ready' | 'unavailable'>('loading')
  const connectionNotice = ref('')
  let destroyed = false
  let eventSource: EventSource | null = null
  let connectionGeneration = 0
  let reconnectDelay = 1500
  let reconnectTimer: number | undefined
  let recovery = 0
  let admissionTimer: number | undefined
  let awaitingAdmission: string | null = null

  function recovered(): void {
    recovery++
    connectionNotice.value = ''
  }

  async function diagnose(reason: 'stream' | 'slow' | 'lost', id?: string): Promise<void> {
    if (config().mode !== 'normal') return
    const before = recovery
    const result = await ping(config().baseUrl)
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

  function endAdmission(id = awaitingAdmission): void {
    if (awaitingAdmission !== id) return
    window.clearTimeout(admissionTimer)
    awaitingAdmission = null
    recovered()
  }

  function beginAdmission(id: string): void {
    if (config().mode !== 'normal') return
    endAdmission()
    awaitingAdmission = id
  }

  function admissionSent(id: string): void {
    if (awaitingAdmission !== id) return
    admissionTimer = window.setTimeout(() => void diagnose('slow', id), 10000)
  }

  function reportLostAdmission(id: string): boolean {
    if (awaitingAdmission !== id) return false
    window.clearTimeout(admissionTimer)
    connectionNotice.value = uncertain
    void diagnose('lost', id)
    return true
  }

  function closeStream(): void {
    eventSource?.close()
    eventSource = null
    window.clearTimeout(reconnectTimer)
    reconnectTimer = undefined
  }

  function resetStream(): void {
    streamState.value = 'loading'
    connectionGeneration++
    closeStream()
  }

  async function connectStream(): Promise<void> {
    if (destroyed) return
    resetStream()
    const connection = connectionGeneration
    const thread = threadId.value
    const session = sessionId.value
    const current = () => !destroyed && connection === connectionGeneration
      && thread === threadId.value && session === sessionId.value

    function retry(): void {
      if (!current()) return
      streamState.value = 'loading'
      closeStream()
      options.onRetry()
      reconnectTimer = window.setTimeout(() => {
        if (current()) void connectStream()
      }, reconnectDelay * (1 + Math.random() * 0.2))
      reconnectDelay = Math.min(30000, reconnectDelay * 2)
    }

    try {
      const capability = await client.resourceToken({ type: 'stream', threadId: thread, sessionId: session })
      if (!current()) return
      if (!Number.isFinite(capability.expiresAt) || capability.expiresAt <= Date.now()) {
        throw new Error('Stream capability expired before connection')
      }
      const url = new URL(`${config().baseUrl}/brain/stream`, window.location.href)
      url.searchParams.set('sessionId', session)
      url.searchParams.set('threadId', thread)
      url.searchParams.set('token', capability.token)
      const source = new EventSource(url)
      eventSource = source
      for (const type of events) {
        source.addEventListener(type, (event) => {
          if (!current() || eventSource !== source) return
          try {
            options.onUpdate(type, JSON.parse((event as MessageEvent<string>).data) as SseUpdate)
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
      if (!current()) return
      if (error instanceof TransportError) void diagnose('stream')
      if (error instanceof SessionHttpError) {
        recovered()
        if ([401, 403, 409, 503].includes(error.status)) {
          streamState.value = 'unavailable'
          options.onUnavailable()
          return
        }
      }
      retry()
    }
  }

  onMounted(() => { void connectStream() })
  onBeforeUnmount(() => {
    destroyed = true
    window.clearTimeout(admissionTimer)
    closeStream()
  })

  return {
    streamState, connectionNotice, connectStream, resetStream,
    beginAdmission, admissionSent, endAdmission, reportLostAdmission,
  }
}
