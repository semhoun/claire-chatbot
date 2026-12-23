import { fetchWithTransportError } from './connection'

export const SESSION_KEY = 'claire.session.v2'
const AUTH_HEADER = 'X-Claire-Auth'
const TOKEN_HEADER = 'X-Claire-Token'

interface StoredToken {
  token: string
  expiresAt: number
}

export interface SessionMetadata {
  tokenExpiresAt: number
  tokenRefreshAt: number
  idleExpiresAt: number
  absoluteExpiresAt: number
}

interface SessionCredential {
  token: string
  metadata?: SessionMetadata
}

export class SessionHttpError extends Error {
  public constructor(public readonly status: number) { super(`Session authorization failed: HTTP ${status}`) }
}

export function responseMetadata(response: Response): SessionMetadata | undefined {
  const values = ['Token', 'Idle', 'Absolute'].map(name => Number(response.headers.get(`X-Session-${name}-Expires-At`)))
  if (!values.every(value => Number.isSafeInteger(value) && value > 0)) return undefined
  const tokenRefreshAt = Number(response.headers.get('X-Session-Token-Refresh-At'))
  if (!Number.isSafeInteger(tokenRefreshAt) || tokenRefreshAt <= 0 || tokenRefreshAt > values[0]) return undefined
  return { tokenExpiresAt: values[0], tokenRefreshAt, idleExpiresAt: values[1], absoluteExpiresAt: values[2] }
}

interface ResourceToken extends StoredToken {
  renewAt: number
  resources: ResourceScope[]
}

type ResourceScope = { type: 'file'; fileId: string } | {
  type: 'stream'; threadId: string; sessionId: string
}

function loadToken(): SessionCredential | null {
  try {
    const raw = sessionStorage.getItem(SESSION_KEY)
    if (raw === null) return null
    const value = JSON.parse(raw) as SessionCredential
    return typeof value.token === 'string' && value.token ? { token: value.token } : null
  } catch {
    return null
  }
}

export class SessionClient {
  private session: SessionCredential | null = null
  private refreshTimer: number | null = null
  private expiryTimer: number | null = null
  private refreshing: Promise<Response> | null = null
  private generation = 0
  private destroyed = false
  private tokenRevision = 0
  private authUpdating = false
  private authQueue: Promise<unknown> = Promise.resolve()
  private resourceGeneration = 0
  private readonly resources = new Map<string, Promise<ResourceToken>>()
  private resourceBatch: { resources: ResourceScope[]; promise: Promise<ResourceToken> } | null = null
  private readonly requests = new Set<AbortController>()
  private remembering: Promise<Response> | null = null
  private loggingOut: Promise<Response> | null = null

  public constructor(
    private readonly baseUrl: string,
    _refreshBeforeExpire: number,
    private readonly refreshMinInterval: number,
    private readonly normalMode = false,
  ) { if (normalMode) this.session = loadToken() }

  public async remember(logout = false): Promise<Response> {
    const url = new URL(this.absolute(logout ? '/logout' : '/auth/remember'))
    if (!this.normalMode || url.origin !== window.location.origin) throw new Error('Invalid remember origin')
    if (this.destroyed) throw new DOMException('Session destroyed', 'AbortError')
    if (this.loggingOut) {
      if (logout) return this.loggingOut
      throw new DOMException('Logout pending', 'AbortError')
    }
    if (!logout && this.remembering) return this.remembering
    const logoutToken = logout ? this.getSessionToken() : null
    // Preserve the credential for revocation, but cancel every older auth response.
    if (logout) this.invalidate()
    const generation = this.generation
    const revision = this.tokenRevision
    const controller = new AbortController()
    this.requests.add(controller)
    const pending = (async () => {
      try {
        const response = await fetchWithTransportError(url.toString(), {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
          headers: { Accept: 'application/json', 'X-Claire-Remember': '1',
            ...(logoutToken ? { [AUTH_HEADER]: `Bearer ${logoutToken}` } : {}) }, signal: controller.signal,
        })
        controller.signal.throwIfAborted()
        if (generation !== this.generation || revision !== this.tokenRevision) throw new DOMException('Session invalidated', 'AbortError')
        if (logout) {
          // A rejected credential must not block a later explicit cookie logout.
          // Still return the failure: local cleanup does not confirm revocation.
          if (response.ok || response.status === 401) this.clear()
        } else if (response.ok) {
          const token = response.headers.get(TOKEN_HEADER)
          if (!token || !responseMetadata(response)) {
            throw new Error('Invalid remembered session')
          }
          this.captureTokens(response)
        } else if ([401, 403].includes(response.status)) this.clear()
        return response
      } finally {
        this.requests.delete(controller)
      }
    })()
    if (logout) this.loggingOut = pending
    else this.remembering = pending
    try { return await pending } finally {
      if (this.remembering === pending) this.remembering = null
      if (this.loggingOut === pending) {
        this.loggingOut = null
        this.scheduleRefresh()
      }
    }
  }

  public initialize(sessionToken?: string, metadata?: SessionMetadata): void {
    if (this.destroyed) return
    this.tokenRevision++
    this.refreshing = null
    this.remembering = null
    this.invalidateResources()
    if (sessionToken) this.session = { token: sessionToken, metadata }
    else if (this.session && metadata) this.session.metadata = metadata
    this.persist()
    this.scheduleRefresh()
  }

  public hasSession(): boolean { return this.getSessionToken() !== null }

  public getMetadata(): SessionMetadata | undefined { return this.session?.metadata }

  public getCredential(): string | undefined { return this.getSessionToken() ?? undefined }

  public async status(): Promise<Response> {
    const generation = this.generation
    const revision = this.tokenRevision
    const response = await this.performRequest('/auth/status', { headers: { Accept: 'application/json' }, cache: 'no-store' }, false, false)
    if (!response.ok) return response
    const value = await response.json() as SessionMetadata & { authenticated?: boolean; transport?: string }
    if (generation !== this.generation || revision !== this.tokenRevision) throw new DOMException('Session invalidated', 'AbortError')
    if (!value.authenticated) this.clear()
    else {
      if (!this.session || value.transport !== 'header'
        || ![value.tokenExpiresAt, value.tokenRefreshAt, value.idleExpiresAt, value.absoluteExpiresAt].every(v => Number.isSafeInteger(v) && v > 0)
        || value.tokenRefreshAt > value.tokenExpiresAt) {
        throw new Error('Invalid session status')
      }
      this.captureTokens(response)
      if (!this.session) throw new Error('Expired session status')
      this.session.metadata = { tokenExpiresAt: value.tokenExpiresAt, tokenRefreshAt: value.tokenRefreshAt,
        idleExpiresAt: value.idleExpiresAt, absoluteExpiresAt: value.absoluteExpiresAt }
      this.persist()
      this.scheduleRefresh()
    }
    return response
  }

  public async request(path: string, init: RequestInit = {}, onDispatch?: () => void): Promise<Response> {
    if (this.loggingOut) throw new DOMException('Logout pending', 'AbortError')
    if (path === '/auth/refresh') {
      if (this.refreshing) return this.refreshing
      const pending = this.queueRequest(path, { ...init, method: 'POST' })
      this.refreshing = pending
      try { return await pending } finally { if (this.refreshing === pending) this.refreshing = null }
    }
    return this.queueRequest(path, init, onDispatch)
  }

  private async queueRequest(path: string, init: RequestInit, onDispatch?: () => void): Promise<Response> {
    if (path === '/auth/refresh' || (path.startsWith('/config/') && init.method === 'POST')) {
      const generation = this.generation
      const pending = this.authQueue.then(async () => {
        if (generation !== this.generation) throw new DOMException('Session invalidated', 'AbortError')
        this.tokenRevision++
        this.authUpdating = true
        try {
          return await this.performRequest(path, init, true)
        } finally {
          this.authUpdating = false
        }
      })
      this.authQueue = pending.catch(() => {})
      return pending
    }
    return this.performRequest(path, init, false, true, onDispatch)
  }

  public async stopGeneration(threadId: string, generationId: string): Promise<string> {
    const response = await this.request('/brain/stop', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ threadId, generationId }),
    })
    if (!response.ok) throw new Error(`HTTP ${response.status}`)
    const result = await response.json() as { status?: unknown }
    if (typeof result.status !== 'string'
      || !['queued', 'running', 'stopped', 'succeeded', 'rolled_back'].includes(result.status)) {
      throw new Error('Invalid stop status')
    }
    return result.status
  }

  private async performRequest(path: string, init: RequestInit, authUpdate = false, capture = true, onDispatch?: () => void): Promise<Response> {
    if (this.destroyed) throw new DOMException('Session destroyed', 'AbortError')
    if (this.loggingOut) throw new DOMException('Logout pending', 'AbortError')
    this.getSessionToken()
    const generation = this.generation
    let revision = this.tokenRevision
    const controller = new AbortController()
    const abort = () => controller.abort(init.signal?.reason)
    if (init.signal?.aborted) abort()
    else init.signal?.addEventListener('abort', abort, { once: true })
    this.requests.add(controller)
    try {
      const headers = new Headers(init.headers)
      const url = new URL(this.absolute(path))
      if (url.origin !== new URL(this.baseUrl || window.location.origin, window.location.href).origin) {
        throw new Error('Authenticated requests must target the Claire origin')
      }
      if (path !== '/auth/status' && path !== '/logout' && this.normalMode && this.getSessionToken() === null) {
        const restored = await this.remember()
        if (!restored.ok) return restored
        revision = this.tokenRevision
      }
      const token = this.getSessionToken()
      headers.delete(AUTH_HEADER)
      if (token !== null) headers.set(AUTH_HEADER, `Bearer ${token}`)
      controller.signal.throwIfAborted()
      const send = this.normalMode ? fetchWithTransportError : window.fetch.bind(window)
      onDispatch?.()
      const response = await send(url.toString(), {
        ...init, headers, signal: controller.signal, redirect: 'error', credentials: 'omit',
      })
      controller.signal.throwIfAborted()
      if (generation !== this.generation) throw new DOMException('Session invalidated', 'AbortError')
      if (revision === this.tokenRevision && token === this.getSessionToken() && (authUpdate || !this.authUpdating)) {
        if (response.status === 401) this.clear()
        else if (capture) this.captureTokens(response)
      }
      return response
    } finally {
      this.requests.delete(controller)
      init.signal?.removeEventListener('abort', abort)
    }
  }

  public async protectedResource(path: string): Promise<{ url: string; renewAt: number | null }> {
    const generation = this.resourceGeneration
    const url = new URL(this.absolute(path))
    const base = new URL(this.baseUrl || window.location.origin, window.location.href)
    const prefix = `${base.pathname.replace(/\/$/, '')}/files/serve/`
    if (url.origin !== base.origin || !url.pathname.startsWith(prefix)) return { url: url.toString(), renewAt: null }
    const encodedFileId = url.pathname.slice(prefix.length)
    if (encodedFileId.includes('/')) return { url: url.toString(), renewAt: null }
    const fileId = decodeURIComponent(encodedFileId)
    if (!fileId) return { url: url.toString(), renewAt: null }
    const capability = await this.resourceToken({ type: 'file', fileId })
    if (generation !== this.resourceGeneration || this.destroyed) throw new DOMException('Resource invalidated', 'AbortError')
    // Match the server's RFC 3986 resource path, including persisted @@GENERATED@@ IDs.
    url.pathname = prefix + encodeURIComponent(fileId).replace(/[!'()*]/g,
      character => `%${character.charCodeAt(0).toString(16).toUpperCase()}`)
    url.searchParams.set('token', capability.token)
    return { url: url.toString(), renewAt: capability.renewAt }
  }

  public invalidateResources(): void {
    this.resourceGeneration++
    this.resources.clear()
    this.resourceBatch = null
  }

  public async resourceToken(resource: ResourceScope): Promise<ResourceToken> {
    const generation = this.resourceGeneration
    const key = JSON.stringify(resource)
    const cached = this.resources.get(key)
    if (cached) {
      const value = await cached
      if (generation !== this.resourceGeneration || this.destroyed) throw new DOMException('Resource invalidated', 'AbortError')
      if (value.renewAt > Date.now()) return value
      if (this.resources.get(key) !== cached) return this.resourceToken(resource)
      // Renew the same explicit scope together, including native links with separate timers.
      for (const scope of value.resources) {
        const scopeKey = JSON.stringify(scope)
        if (this.resources.get(scopeKey) === cached) this.resources.delete(scopeKey)
      }
      const renewal = value.resources.map(scope => this.resourceToken(scope))
      const values = await Promise.all(renewal)
      return values[value.resources.findIndex(scope => JSON.stringify(scope) === key)]
    }
    // Stream admission always needs a fresh capability, independently of file caches.
    let batch = resource.type === 'stream' ? null : this.resourceBatch
    const scopes = [...(batch?.resources ?? []), resource]
    // JSON's ASCII representation also bounds the signed claim size on the server.
    const size = JSON.stringify(scopes).replace(/[^\x00-\x7f]/g,
      character => `\\u${character.charCodeAt(0).toString(16).padStart(4, '0')}`).replace(/\//g, '\\/').length
    if (batch === null || scopes.length > 32 || size > 4000) {
      const resources: ResourceScope[] = []
      const promise = Promise.resolve().then(async () => {
        if (this.resourceBatch?.resources === resources) this.resourceBatch = null
        if (generation !== this.resourceGeneration || this.destroyed) throw new DOMException('Resource invalidated', 'AbortError')
        const response = await this.request('/auth/resource-token', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ resources }),
        })
        if (!response.ok) throw new SessionHttpError(response.status)
        if (generation !== this.resourceGeneration || this.destroyed) throw new DOMException('Resource invalidated', 'AbortError')
        const value = await response.json() as StoredToken
        if (generation !== this.resourceGeneration || this.destroyed) throw new DOMException('Resource invalidated', 'AbortError')
        if (typeof value.token !== 'string' || !value.token || !Number.isFinite(value.expiresAt)
          || value.expiresAt * 1000 <= Date.now()) throw new Error('Invalid resource capability')
        const expiresAt = value.expiresAt * 1000
        const renewAt = expiresAt - Math.min(5000, (expiresAt - Date.now()) / 2)
        return { token: value.token, expiresAt, renewAt, resources }
      })
      batch = { resources, promise }
      if (resource.type !== 'stream') this.resourceBatch = batch
    }
    batch.resources.push(resource)
    const pending = batch.promise
    if (resource.type !== 'stream') this.resources.set(key, pending)
    try {
      const value = await pending
      if (generation !== this.resourceGeneration || this.destroyed) throw new DOMException('Resource invalidated', 'AbortError')
      return value
    } catch (error) {
      if (this.resources.get(key) === pending) this.resources.delete(key)
      throw error
    }
  }

  public clear(): void {
    this.invalidate()
    this.session = null
    if (this.normalMode) { try { sessionStorage.removeItem(SESSION_KEY) } catch { /* Memory cleanup remains effective. */ } }
  }

  public destroy(): void {
    this.destroyed = true
    this.invalidate()
    this.session = null
  }

  private invalidate(): void {
    this.generation++
    this.tokenRevision++
    this.refreshing = null
    this.remembering = null
    this.invalidateResources()
    for (const controller of this.requests) controller.abort()
    this.requests.clear()
    if (this.refreshTimer !== null) window.clearTimeout(this.refreshTimer)
    this.refreshTimer = null
    if (this.expiryTimer !== null) window.clearTimeout(this.expiryTimer)
    this.expiryTimer = null
  }

  private absolute(path: string): string {
    const base = new URL(this.baseUrl || window.location.origin, window.location.href)
    if (/^(?:[a-z][a-z\d+.-]*:|\/\/)/i.test(path)) return new URL(path, base).toString()
    return new URL(`${base.toString().replace(/\/$/, '')}${path.startsWith('/') ? path : `/${path}`}`).toString()
  }

  private getSessionToken(): string | null {
    const metadata = this.session?.metadata
    if (metadata && Math.min(metadata.tokenExpiresAt, metadata.idleExpiresAt, metadata.absoluteExpiresAt) * 1000 <= Date.now()) this.clear()
    return this.session?.token ?? null
  }

  private persist(): void {
    if (this.normalMode && this.session) {
      try { sessionStorage.setItem(SESSION_KEY, JSON.stringify(this.session)) } catch { /* Keep the credential in memory. */ }
    }
  }

  private captureTokens(response: Response): void {
    const sessionToken = response.headers.get(TOKEN_HEADER)
    const metadata = responseMetadata(response)
    if (!metadata) return
    if (sessionToken !== null && metadata) {
      this.session = { token: sessionToken, metadata }
      this.tokenRevision++
    } else if (this.session && metadata) {
      this.session.metadata = metadata
    }
    this.persist()
    this.scheduleRefresh()
  }

  private scheduleRefresh(): void {
    if (this.refreshTimer !== null) window.clearTimeout(this.refreshTimer)
    this.refreshTimer = null
    if (this.expiryTimer !== null) window.clearTimeout(this.expiryTimer)
    this.expiryTimer = null
    if (this.destroyed) return
    const metadata = this.session?.metadata
    if (!metadata) return
    const deadline = Math.min(metadata.tokenExpiresAt, metadata.idleExpiresAt, metadata.absoluteExpiresAt) * 1000
    if (deadline <= Date.now()) { this.clear(); return }
    this.expiryTimer = window.setTimeout(() => this.scheduleRefresh(), Math.min(deadline - Date.now(), 2147483647))
    const delay = Math.max(
      this.refreshMinInterval * 1000,
      metadata.tokenRefreshAt * 1000 - Date.now(),
    )
    this.refreshTimer = window.setTimeout(() => void this.refresh(), Math.min(delay, 2147483647))
  }

  private async refresh(): Promise<void> {
    this.refreshTimer = null
    try {
      await this.request('/auth/refresh', {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      })
    } catch { /* No reconnect loop; expiry remains independently scheduled. */ }
  }
}
