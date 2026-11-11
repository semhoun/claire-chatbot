import { defineCustomElement } from 'vue'
import ClaireApp from './components/ClaireApp.vue'
import { parseBootstrap } from './bootstrap'
import { SessionClient } from './services/session-client'
import type { ClaireBootstrap } from './types'
import claireCss from './styles/index.css?inline'

const ELEMENT_NAME = 'claire-chat-widget'
const CONTAINER_ID = 'claire-embed-root'

interface ClaireElement extends HTMLElement {
  config: ClaireBootstrap
}

let currentElement: ClaireElement | null = null
let currentContainer: HTMLElement | null = null
let initialization: AbortController | null = null
let generation = 0

function normalizedBaseUrl(value?: string): string {
  const baseUrl = value?.trim() || window.location.origin
  return baseUrl.replace(/\/$/, '')
}

function resolveTarget(target?: string | Element): Element {
  if (target instanceof Element) return target
  if (typeof target === 'string') return document.querySelector(target) ?? document.body
  return document.body
}

async function exchangeToken(
  baseUrl: string,
  token: string,
  signal: AbortSignal,
  tokenType?: string,
): Promise<string> {
  const response = await window.fetch(`${baseUrl}/auth/embed/exchange`, {
    method: 'POST',
    signal,
    redirect: 'error',
    credentials: 'omit',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({
      sso_token: token,
      ...(tokenType?.trim() ? { sso_token_type: tokenType.trim() } : {}),
    }),
  })
  if (!response.ok) throw new Error(`SSO exchange failed with status ${response.status}`)
  const credential = response.headers.get('X-Claire-Token')
  if (!credential) throw new Error('SSO exchange returned no session credential')
  return credential
}

async function fetchBootstrap(baseUrl: string, signal: AbortSignal, authToken?: string): Promise<ClaireBootstrap> {
  const client = new SessionClient(baseUrl, 3600, 30)
  const abort = () => client.destroy()
  signal.addEventListener('abort', abort, { once: true })
  try {
    signal.throwIfAborted()
    client.initialize(authToken)
    const status = await client.status()
    if (!status.ok || !client.hasSession()) throw new Error(`Embed status failed with status ${status.status}`)
    const response = await client.request('/embed', { signal, headers: { Accept: 'application/json' } })
    if (!response.ok) throw new Error(`Embed page fetch failed with status ${response.status}`)
    const config = parseBootstrap(await response.json(), baseUrl)
    config.sessionToken = client.getCredential()
    config.sessionMetadata = client.getMetadata()
    return config
  } finally {
    signal.removeEventListener('abort', abort)
    client.destroy()
  }
}

function registerElement(): void {
  if (customElements.get(ELEMENT_NAME)) return
  const ClaireElementConstructor = defineCustomElement(ClaireApp, {
    styles: [claireCss],
  })
  customElements.define(ELEMENT_NAME, ClaireElementConstructor)
}

function destroyClaireEmbed(): void {
  generation++
  initialization?.abort()
  initialization = null
  currentElement?.remove()
  currentElement = null
  currentContainer?.remove()
  currentContainer = null
}

async function claireEmbed(options: ClaireEmbedConfig = {}): Promise<HTMLElement> {
  destroyClaireEmbed()
  const ownGeneration = generation
  const controller = new AbortController()
  initialization = controller
  const assertCurrent = () => {
    if (ownGeneration !== generation) throw new DOMException('Embed initialization superseded', 'AbortError')
    controller.signal.throwIfAborted()
  }
  try {
    const baseUrl = normalizedBaseUrl(options.baseUrl)
    const genericToken = options.token?.trim() ?? ''
    let sessionToken = options.sessionToken?.trim() ?? ''
    if (!sessionToken) sessionToken = genericToken
    const exchangeCandidate = options.ssoToken?.trim()
    if (!sessionToken && exchangeCandidate) {
      const exchange = await exchangeToken(baseUrl, exchangeCandidate, controller.signal, options.ssoTokenType)
      assertCurrent()
      sessionToken = exchange
    }

    const config = await fetchBootstrap(baseUrl, controller.signal, sessionToken)
    assertCurrent()
    config.sessionToken ||= sessionToken || undefined
    registerElement()

    const container = document.createElement('div')
    container.id = CONTAINER_ID
    const element = document.createElement(ELEMENT_NAME) as ClaireElement
    element.config = config
    element.addEventListener('claire:logout', () => {
      if (currentElement === element) destroyClaireEmbed()
    })
    container.appendChild(element)
    resolveTarget(options.target).appendChild(container)
    currentElement = element
    currentContainer = container
    return element
  } finally {
    if (initialization === controller) initialization = null
  }
}

window.claireEmbed = claireEmbed
window.destroyClaireEmbed = destroyClaireEmbed
