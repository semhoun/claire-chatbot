import type { SessionMetadata } from './services/session-client'

export interface Theme {
  preset: string
  tokens: Record<string, string>
  variants: Record<string, string>
}

export const assistantTypes = {
  agent: 'Assistant polyvalent',
  rag: 'Assistant documentaire',
}
export type AssistantType = keyof typeof assistantTypes

export interface BrainOption extends BrainInfo {
  slug: string
}

export interface PageData {
  page: 'app' | 'callback' | 'error'
  baseUrl: string
  sessionToken?: string
  sessionMetadata?: SessionMetadata
  redirectUrl?: string
  code?: number
  title?: string
  details?: Record<string, unknown> | null
}

export interface WorkflowOption {
  slug: string
  label: string
}

export interface BrainInfo {
  type?: AssistantType
  name: string
  description: string
  avatar: string
  theme: Theme
}

export interface UserInfo {
  id: string
  displayName: string
}

export type DisplayMode = 'normal' | 'embed'
export type LayoutMode = 'full' | 'compact'
export type AudioDictationMode = 'review' | 'auto_send'

export interface AudioVoice {
  id: string
  label: string
}

export interface ClaireBootstrap {
  admin?: boolean
  adminExpiresAt?: number | null
  adminSubject?: string
  brainUnavailable?: boolean
  workflowUnavailable?: boolean
  mode: DisplayMode
  baseUrl: string
  acceptedExt: string
  threadId: string
  sessionId: string
  brainInfo: BrainInfo
  currentBrain: string
  brains: BrainOption[]
  comfyuiEnabled: boolean
  workflows: WorkflowOption[]
  currentWorkflow: string
  longTermMemoryEnabled: boolean
  stopAvailable?: boolean
  semanticMemoryAvailable?: boolean
  semanticMemoryEnabled?: boolean
  layoutMode: LayoutMode
  audioAvailable: boolean
  audioEnabled: boolean
  audioAutoGenerate: boolean
  audioDictationMode: AudioDictationMode
  audioVoice: string
  audioVoices: AudioVoice[]
  audioTranscriptionModel: string
  audioSpeechModel: string
  audioMaxRecordingSeconds: number
  user: UserInfo | null
  refreshBeforeExpire: number
  refreshMinInterval: number
  sessionToken?: string
  sessionMetadata?: SessionMetadata
}

export interface GeneratedFile {
  id: string
  name: string
  type: string
  url: string | null
}

export interface ToolCall {
  id: string
  name: string
  inputs: Array<{ name: string; value: unknown }>
  running: boolean
  interrupted?: boolean
  failed?: boolean
  result: unknown
}

export interface ChatMessage {
  submissionId?: string
  error?: boolean
  id: string
  message: string
  sent: boolean
  time: string
  toolsCall: ToolCall[]
  files: GeneratedFile[]
}

export interface SseUpdate {
  error?: string
  code?: string
  generation?: { messageId: string; status: 'queued' | 'running' | 'done' | 'stopped' | 'error' | '' }
  generationMessageId?: string | null
  submissionId?: string
  turnStatus?: 'running' | 'succeeded' | 'stopped' | 'rolled_back'
  rollbackConfirmed?: boolean
  generationStatus?: 'queued' | 'running' | 'done' | 'stopped' | 'error' | null
  audioRequestId?: string | null
  chunkIndex?: number
  chunkCount?: number
  audioRequestIds?: Record<string, string>
  responding?: boolean
  activeMessageId?: string | null
  audioData?: string
  messages?: ChatMessage[]
  entry?: ChatMessage
  toolsCall?: ToolCall[]
  files?: GeneratedFile[]
  message?: string
  messageId?: string
  mimeType?: string
  restoredMessage?: string | null
  sessionId?: string
  threadId?: string
}
