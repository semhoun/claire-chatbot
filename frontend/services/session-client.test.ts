// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { SessionClient, SESSION_KEY } from './session-client'

function metadata(seconds = 3600) {
  return { tokenExpiresAt: Math.floor(Date.now() / 1000) + seconds,
    tokenRefreshAt: Math.floor(Date.now() / 1000) + Math.min(seconds, 1),
    idleExpiresAt: Math.floor(Date.now() / 1000) + 86400, absoluteExpiresAt: Math.floor(Date.now() / 1000) + 604800 }
}

function headers(credential = token()): Record<string, string> {
  const value = metadata()
  return { 'X-Claire-Token': credential, 'X-Session-Token-Expires-At': String(value.tokenExpiresAt),
    'X-Session-Token-Refresh-At': String(value.tokenRefreshAt),
    'X-Session-Idle-Expires-At': String(value.idleExpiresAt), 'X-Session-Absolute-Expires-At': String(value.absoluteExpiresAt) }
}

function token(audience = 'session'): string {
  const payload = btoa(JSON.stringify({ aud: audience, exp: Math.floor(Date.now() / 1000) + 3600 }))
    .replace(/=/g, '')
    .replace(/\+/g, '-')
    .replace(/\//g, '_')
  return `header.${payload}.signature`
}

describe('SessionClient', () => {
  it.each(['refresh-first', 'logout-first'])('gives logout priority over an in-flight refresh (%s)', async order => {
    let refreshResponse!: (response: Response) => void
    let logoutResponse!: (response: Response) => void
    const fetchMock = vi.fn((url: string) => new Promise<Response>(resolve => {
      if (url.endsWith('/auth/refresh')) refreshResponse = resolve
      else logoutResponse = resolve
    }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient(window.location.origin, 3600, 30, true)
    client.initialize('original', metadata())
    const refresh = client.request('/auth/refresh').catch(error => error)
    await vi.waitFor(() => expect(refreshResponse).toBeTypeOf('function'))
    const logout = client.remember(true)
    const concurrentLogout = client.remember(true)
    await expect(client.request('/auth/refresh')).rejects.toMatchObject({ name: 'AbortError' })
    if (order === 'refresh-first') {
      refreshResponse(new Response(null, { headers: headers('renewed') }))
      expect(await refresh).toMatchObject({ name: 'AbortError' })
      expect(client.getCredential()).toBe('original')
    }
    logoutResponse(new Response(null, { status: 204 }))
    expect((await logout).status).toBe(204)
    expect((await concurrentLogout).status).toBe(204)
    if (order === 'logout-first') {
      refreshResponse(new Response(null, { headers: headers('renewed') }))
      expect(await refresh).toMatchObject({ name: 'AbortError' })
    }
    expect(client.hasSession()).toBe(false)
    expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
    expect(fetchMock).toHaveBeenCalledTimes(2)
    client.destroy()
  })

  it('drops a rejected logout credential without claiming revocation and permits explicit cookie cleanup', async () => {
    const fetchMock = vi.fn().mockResolvedValueOnce(new Response(null, { status: 401 }))
      .mockResolvedValueOnce(new Response(null, { status: 204 }))
    vi.stubGlobal('fetch', fetchMock)
    sessionStorage.setItem('host-draft', 'keep')
    const client = new SessionClient(window.location.origin, 3600, 30, true)
    client.initialize('revoked', metadata())

    expect((await client.remember(true)).status).toBe(401)
    expect(client.hasSession()).toBe(false)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect((await client.remember(true)).status).toBe(204)
    const first = new Headers(fetchMock.mock.calls[0][1].headers)
    const second = new Headers(fetchMock.mock.calls[1][1].headers)
    expect(first.get('X-Claire-Auth')).toBe('Bearer revoked')
    expect(second.has('X-Claire-Auth')).toBe(false)
    expect(second.get('X-Claire-Remember')).toBe('1')
    expect(sessionStorage.getItem('host-draft')).toBe('keep')
    client.destroy()
  })

  it('coalesces concurrent refreshes as one POST and never replays business requests', async () => {
    let release!: (response: Response) => void
    const fetchMock = vi.fn((url: string) => url.endsWith('/auth/refresh')
      ? new Promise<Response>(resolve => { release = resolve })
      : Promise.resolve(new Response(null, { status: 409 })))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 3600, 30)
    client.initialize('opaque')
    const first = client.request('/auth/refresh')
    const second = client.request('/auth/refresh')
    await Promise.resolve()
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(fetchMock.mock.calls[0][0]).toBe('https://claire.test/auth/refresh')
    release(new Response(null, { headers: headers('rotated') }))
    expect(await first).toBe(await second)
    expect((fetchMock.mock.calls as unknown as Array<[string, RequestInit]>)[0][1].method).toBe('POST')
    expect((await client.request('/brain', { method: 'POST' })).status).toBe(409)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    client.destroy()
  })

  it('plans only from server deadlines and never from a JWT payload', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 503 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 3600, 1)
    client.initialize(token())
    await vi.advanceTimersByTimeAsync(5000)
    expect(fetchMock).not.toHaveBeenCalled()
    client.initialize('opaque', metadata(3601))
    await vi.advanceTimersByTimeAsync(1000)
    expect(fetchMock).toHaveBeenCalledOnce()
    await vi.advanceTimersByTimeAsync(30000)
    expect(fetchMock).toHaveBeenCalledOnce()
    client.destroy()
  })

  it.each(['bootstrap', 'status', 'headers'])('uses the authoritative refresh time from %s without expiring the session', async source => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-11-11T12:00:00Z'))
    const now = Date.now() / 1000
    const value = { ...metadata(86400), tokenRefreshAt: now + 43200 }
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 503 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 86399, 30)
    client.initialize('opaque', source === 'bootstrap' ? value : undefined)
    if (source === 'status') {
      fetchMock.mockResolvedValueOnce(Response.json({ authenticated: true, transport: 'header', ...value }))
      await client.status()
    } else if (source === 'headers') {
      fetchMock.mockResolvedValueOnce(new Response(null, { headers: {
        ...headers('opaque'), 'X-Session-Token-Expires-At': String(value.tokenExpiresAt),
        'X-Session-Token-Refresh-At': String(value.tokenRefreshAt),
      } }))
      await client.request('/history/count')
    }
    fetchMock.mockClear()
    expect(client.getMetadata()).toEqual(value)
    await vi.advanceTimersByTimeAsync(43200000 - 1)
    expect(fetchMock).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(fetchMock.mock.calls[0][0]).toBe('https://claire.test/auth/refresh')
    expect(client.getCredential()).toBe('opaque')
    await vi.advanceTimersByTimeAsync(43200000 - 1)
    expect(client.hasSession()).toBe(true)
    expect(fetchMock).toHaveBeenCalledOnce()
    await vi.advanceTimersByTimeAsync(1)
    expect(client.hasSession()).toBe(false)
    expect(vi.getTimerCount()).toBe(0)
    client.destroy()
  })

  it('clamps an overdue refresh to the minimum interval without treating it as expiry', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-11-11T12:00:00Z'))
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 503 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 3600, 30)
    client.initialize('opaque', { ...metadata(), tokenRefreshAt: Date.now() / 1000 - 10 })
    expect(client.hasSession()).toBe(true)
    await vi.advanceTimersByTimeAsync(29999)
    expect(fetchMock).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(client.hasSession()).toBe(true)
    client.destroy()
  })

  it.each([undefined, null, 0, -1, 1.5, 'tomorrow', Number.MAX_SAFE_INTEGER])(
    'rejects invalid status refresh timestamp %s', async tokenRefreshAt => {
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({
        authenticated: true, transport: 'header', ...metadata(), tokenRefreshAt,
      })))
      const client = new SessionClient('https://claire.test', 3600, 30)
      client.initialize('original')
      await expect(client.status()).rejects.toThrow('Invalid session status')
      expect(client.getMetadata()).toBeUndefined()
      expect(client.getCredential()).toBe('original')
      client.destroy()
    },
  )

  it.each([null, '0', '-1', '1.5', 'tomorrow', String(Number.MAX_SAFE_INTEGER)])(
    'does not promote credentials with invalid refresh header %s', async refreshAt => {
      const responseHeaders = new Headers(headers('replacement'))
      if (refreshAt === null) responseHeaders.delete('X-Session-Token-Refresh-At')
      else responseHeaders.set('X-Session-Token-Refresh-At', refreshAt)
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { headers: responseHeaders })))
      const client = new SessionClient('https://claire.test', 3600, 30)
      client.initialize('original')
      await client.request('/history/count')
      expect(client.getCredential()).toBe('original')
      expect(client.getMetadata()).toBeUndefined()
      client.destroy()
    },
  )

  it.each([409, 503])('does not loop after refresh HTTP %s and expires independently', async code => {
    vi.useFakeTimers()
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: code }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 3600, 1)
    client.initialize('opaque', metadata(10))
    await vi.advanceTimersByTimeAsync(10000)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(client.hasSession()).toBe(false)
    expect(vi.getTimerCount()).toBe(0)
    client.destroy()
  })

  it('does not promote replacement credentials without all deadline headers', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { headers: { 'X-Claire-Token': 'unbounded' } })))
    const client = new SessionClient('https://claire.test', 3600, 30)
    client.initialize('original')
    await client.request('/history/count')
    expect(client.getCredential()).toBe('original')
    expect(client.getMetadata()).toBeUndefined()
    client.destroy()
  })

  it('keeps widgets independent and leaves all host storage unchanged on 401/teardown', async () => {
    const stored = JSON.stringify({ token: 'normal' })
    sessionStorage.setItem(SESSION_KEY, stored)
    sessionStorage.setItem('host-draft', 'keep')
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 401 }))
    vi.stubGlobal('fetch', fetchMock)
    const first = new SessionClient('https://claire.test', 3600, 30)
    const second = new SessionClient('https://claire.test', 3600, 30)
    first.initialize('widget-one')
    second.initialize('widget-two')
    await first.request('/history/count')
    expect(first.hasSession()).toBe(false)
    expect(second.getCredential()).toBe('widget-two')
    first.destroy()
    second.destroy()
    expect(sessionStorage.getItem(SESSION_KEY)).toBe(stored)
    expect(sessionStorage.getItem('host-draft')).toBe('keep')
  })

  it('does not read or touch inaccessible storage for widgets', async () => {
    const access = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked') })
    const client = new SessionClient('https://claire.test', 3600, 30)
    client.initialize('widget')
    client.clear()
    client.destroy()
    expect(access).not.toHaveBeenCalled()
  })

  it('restores a suspended normal client without sending the expired credential', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn(async (url: string) => url.endsWith('/auth/remember')
      ? new Response(null, { headers: headers('restored') }) : new Response('0'))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient(window.location.origin, 3600, 30, true)
    client.initialize('expired', metadata(1))
    vi.setSystemTime(Date.now() + 2000)
    await client.request('/history/count')
    expect(new Headers((fetchMock.mock.calls as unknown as Array<[string, RequestInit]>)[0][1].headers).has('X-Claire-Auth')).toBe(false)
    expect(new Headers((fetchMock.mock.calls as unknown as Array<[string, RequestInit]>)[1][1].headers).get('X-Claire-Auth')).toBe('Bearer restored')
    client.destroy()
  })

  it('cannot apply a status body completed after replacement', async () => {
    let release!: (value: unknown) => void
    const response = new Response()
    vi.spyOn(response, 'json').mockImplementation(() => new Promise(resolve => { release = resolve }))
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response))
    const client = new SessionClient('https://claire.test', 3600, 30)
    client.initialize('old')
    const pending = client.status()
    await vi.waitFor(() => expect(release).toBeTypeOf('function'))
    client.initialize('new')
    release({ authenticated: false, transport: 'header' })
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    expect(client.getCredential()).toBe('new')
    client.destroy()
  })

  it('cannot apply a remember response completed after explicit replacement', async () => {
    let release!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(resolve => { release = resolve })))
    const client = new SessionClient(window.location.origin, 3600, 30, true)
    const pending = client.remember()
    client.initialize('new')
    release(new Response(null, { headers: headers('old') }))
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    expect(client.getCredential()).toBe('new')
    client.destroy()
  })

  it('renews once for concurrent normal requests after background expiry', async () => {
    const fetchMock = vi.fn(async (url: string) => new URL(url).pathname === '/auth/remember'
      ? new Response(null, { status: 204, headers: headers() })
      : new Response('0'))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient(window.location.origin, 120, 30, true)
    try {
      client.initialize()
      await Promise.all([client.request('/history/count'), client.request('/files/count')])
      expect(fetchMock.mock.calls.filter(([url]) => new URL(url).pathname === '/auth/remember')).toHaveLength(1)
      expect(fetchMock).toHaveBeenCalledTimes(3)
    } finally { client.destroy() }
  })

  it('does not send remember cookies or renew for an embed session', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 401 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient(window.location.origin, 120, 30)
    try {
      await client.request('/auth/refresh')
      expect(fetchMock).toHaveBeenCalledOnce()
      expect(fetchMock.mock.calls[0][1].credentials).toBe('omit')
      await expect(client.remember()).rejects.toThrow('origin')
    } finally { client.destroy() }
  })

  it('revokes before clearing local credentials and keeps them when logout fails', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(new Response(null, { status: 503 }))
      .mockResolvedValueOnce(new Response(null, { status: 204 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient(window.location.origin, 120, 30, true)
    try {
      client.initialize(token())
      expect((await client.remember(true)).status).toBe(503)
      expect(sessionStorage.getItem(SESSION_KEY)).not.toBeNull()
      expect((await client.remember(true)).status).toBe(204)
      expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
      expect(new URL(fetchMock.mock.calls[1][0]).pathname).toBe('/logout')
      expect(new Headers(fetchMock.mock.calls[1][1].headers).get('X-Claire-Auth')).toBe(`Bearer ${token()}`)
    } finally { client.destroy() }
  })

  it('can revoke the normal remember cookie after the header credential expires', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 204 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient(window.location.origin, 3600, 30, true)
    client.initialize('expired', metadata(1))
    vi.setSystemTime(Date.now() + 2000)
    expect((await client.remember(true)).ok).toBe(true)
    expect(fetchMock.mock.calls[0][1].credentials).toBe('same-origin')
    expect(new Headers(fetchMock.mock.calls[0][1].headers).has('X-Claire-Auth')).toBe(false)
    client.destroy()
  })

  it('cannot restore a late remember response after logout clears the client', async () => {
    let release!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(resolve => { release = resolve })))
    const client = new SessionClient(window.location.origin, 120, 30, true)
    const pending = client.remember()
    client.clear()
    release(new Response(null, { status: 204, headers: { 'X-Claire-Token': token() } }))
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
    client.destroy()
  })

  it('batches 17 files independently of fresh stream capabilities, including renewal', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => new Response(JSON.stringify({
      token: `batch-${fetchMock.mock.calls.length}`, expiresAt: Date.now() / 1000 + 10,
    })))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    try {
      const files = Array.from({ length: 17 }, (_, index) => `/files/serve/file-${index}`)
      const stream = { type: 'stream' as const, threadId: 'thread', sessionId: 'tab' }
      const [urls, capability] = await Promise.all([
        Promise.all(files.map(path => client.protectedResource(path))), client.resourceToken(stream),
      ])
      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(JSON.parse(fetchMock.mock.calls[0][1].body as string).resources).toHaveLength(17)
      expect(JSON.parse(fetchMock.mock.calls[1][1].body as string).resources).toEqual([stream])
      expect(urls.every(({ url }) => new URL(url).searchParams.get('token') === 'batch-1')).toBe(true)
      expect(capability.token).toBe('batch-2')
      expect((await client.resourceToken(stream)).token).toBe('batch-3')
      await vi.advanceTimersByTimeAsync(5000)
      const renewed = await client.protectedResource(files[0])
      expect(fetchMock).toHaveBeenCalledTimes(4)
      for (const path of files) expect((await client.protectedResource(path)).url).toContain('token=batch-4')
      expect(renewed.url).toContain('token=batch-4')
      expect((await client.resourceToken(stream)).token).toBe('batch-5')
      expect(fetchMock).toHaveBeenCalledTimes(5)
    } finally { client.destroy() }
  })

  it('splits large batches and retries failed batches without retaining rejected promises', async () => {
    const fetchMock = vi.fn(async () => new Response(JSON.stringify({ token: 'batch', expiresAt: Date.now() / 1000 + 60 })))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    try {
      await Promise.all(Array.from({ length: 33 }, (_, index) => client.protectedResource(`/files/serve/${index}`)))
      expect(fetchMock).toHaveBeenCalledTimes(2)
      client.invalidateResources()
      fetchMock.mockResolvedValueOnce(new Response(null, { status: 404 }))
      const failed = await Promise.allSettled(['a', 'b'].map(id => client.protectedResource(`/files/serve/${id}`)))
      expect(failed.every(result => result.status === 'rejected')).toBe(true)
      await client.protectedResource('/files/serve/a')
      expect(fetchMock).toHaveBeenCalledTimes(4)
    } finally { client.destroy() }
  })

  it('bounds serialized claims even for long identifiers', async () => {
    const fetchMock = vi.fn(async (_url: string, init: RequestInit) => {
      expect(JSON.stringify(JSON.parse(init.body as string).resources).length).toBeLessThanOrEqual(4000)
      return new Response(JSON.stringify({ token: 'batch', expiresAt: Date.now() / 1000 + 60 }))
    })
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    try {
      await Promise.all(Array.from({ length: 17 }, (_, index) =>
        client.protectedResource(`/files/serve/${'a'.repeat(250)}${index}`)))
      expect(fetchMock).toHaveBeenCalledTimes(2)
    } finally { client.destroy() }
  })

  it('discards queued scopes before dispatch when the context changes', async () => {
    const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => new Response(JSON.stringify({
      token: 'new', expiresAt: Date.now() / 1000 + 60,
    })))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    try {
      const old = client.protectedResource('/files/serve/old')
      const rejected = expect(old).rejects.toMatchObject({ name: 'AbortError' })
      client.invalidateResources()
      await client.protectedResource('/files/serve/new')
      await rejected
      expect(fetchMock).toHaveBeenCalledOnce()
      expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toEqual({
        resources: [{ type: 'file', fileId: 'new' }],
      })
    } finally { client.destroy() }
  })

  it.each(['@@GENERATED@@artifact@@', '%40%40GENERATED%40%40artifact%40%40'])(
    'canonicalizes generated file identifiers for resource authorization: %s', async encodedId => {
      const fetchMock = vi.fn(async (_input: string, _init: RequestInit) => new Response(JSON.stringify({
        token: 'file-only', expiresAt: Math.floor(Date.now() / 1000) + 60,
      })))
      vi.stubGlobal('fetch', fetchMock)
      const client = new SessionClient('https://claire.test', 120, 30)
      client.initialize(token())
      try {
        const resource = await client.protectedResource(`/files/serve/${encodedId}`)
        const url = new URL(resource.url)
        expect(url.pathname).toBe('/files/serve/%40%40GENERATED%40%40artifact%40%40')
        expect(url.searchParams.get('token')).toBe('file-only')
        expect(JSON.parse(fetchMock.mock.calls[0][1].body as string))
          .toEqual({ resources: [{ type: 'file', fileId: '@@GENERATED@@artifact@@' }] })
      } finally { client.destroy() }
    },
  )

  it('does not mint a capability for additional path segments', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    try {
      expect(await client.protectedResource('/files/serve/file-1/unrelated'))
        .toEqual({ url: 'https://claire.test/files/serve/file-1/unrelated', renewAt: null })
      expect(fetchMock).not.toHaveBeenCalled()
    } finally { client.destroy() }
  })

  it('leaves unrelated and legacy storage untouched in widget mode', async () => {
    sessionStorage.setItem('claire_mini_token', JSON.stringify({ token: token('minitoken'), expiresAt: Date.now() + 60000 }))
    vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { headers: { 'X-Claire-Minitoken': token('minitoken') } })))
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())
    expect(sessionStorage.getItem('claire_mini_token')).not.toBeNull()
    await client.request('/history/count')
    expect(sessionStorage.getItem('claire_mini_token')).not.toBeNull()
    client.destroy()
  })

  it('does not capture token headers from a request started before a setting mutation', async () => {
    let release!: (response: Response) => void
    const updated = token().replace('signature', 'setting')
    vi.stubGlobal('fetch', vi.fn(async (url: string) => url.endsWith('/slow')
      ? new Promise<Response>(resolve => { release = resolve })
      : new Response(null, { headers: headers(updated) })))
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())
    const pending = client.request('/slow')
    await client.request('/config/audio', { method: 'POST' })
    release(new Response(null, { headers: { 'X-Claire-Token': token() } }))
    await pending
    expect(client.getCredential()).toBe(updated)
    client.destroy()
  })

  it.each([
    { token: '', expiresAt: 9999999999 },
    { token: 'scoped', expiresAt: 0 },
    { token: 'scoped', expiresAt: '9999999999' },
    { token: 'scoped', expiresAt: null },
  ])('rejects malformed or expired resource capabilities: %j', async (payload) => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(payload))))
    const client = new SessionClient('https://claire.test', 120, 30)
    await expect(client.protectedResource('/files/serve/a')).rejects.toThrow('Invalid resource capability')
    client.destroy()
  })

  it.each([200, 401, 403])('ignores obsolete refresh status %s after session replacement', async (status) => {
    let resolve!: (value: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(done => { resolve = done })))
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())
    const pending = client.request('/auth/refresh')
    await Promise.resolve()
    const replacement = token().replace('signature', 'replacement')
    client.initialize(replacement)
    resolve(new Response(null, { status, headers: { 'X-Claire-Token': token() } }))
    await pending
    expect(client.getCredential()).toBe(replacement)
    client.destroy()
  })

  it('serializes settings with refresh and sends the latest JWT to each mutation', async () => {
    const releases: Array<(value: Response) => void> = []
    const fetchMock = vi.fn(() => new Promise<Response>(resolve => releases.push(resolve)))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())
    const refresh = client.request('/auth/refresh')
    const first = client.request('/config/audio', { method: 'POST' })
    const second = client.request('/config/layout_mode', { method: 'POST' })
    await Promise.resolve()
    expect(fetchMock).toHaveBeenCalledTimes(1)
    const refreshed = token().replace('signature', 'refreshed')
    releases[0](new Response(null, { headers: headers(refreshed) }))
    await refresh
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2))
    const audioToken = token().replace('signature', 'audio')
    releases[1](new Response(null, { headers: headers(audioToken) }))
    await first
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3))
    const calls = fetchMock.mock.calls as unknown as Array<[string, RequestInit]>
    expect(new Headers(calls[1][1].headers).get('X-Claire-Auth')).toBe(`Bearer ${refreshed}`)
    expect(new Headers(calls[2][1].headers).get('X-Claire-Auth')).toBe(`Bearer ${audioToken}`)
    releases[2](new Response())
    await second
    client.destroy()
  })

  it('rejects external authenticated requests without interpreting opaque credentials', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize('opaque-server-validated-token')
    await expect(client.request('//external.test/private')).rejects.toThrow('Claire origin')
    expect(fetchMock).not.toHaveBeenCalled()
    client.destroy()
  })

  it('shares early file renewal and invalidates cached capabilities on context changes', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn(async () => new Response(JSON.stringify({ token: `scoped-${fetchMock.mock.calls.length}`, expiresAt: Date.now() / 1000 + 10 })))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    const [first, concurrent] = await Promise.all([client.protectedResource('/files/serve/a'), client.protectedResource('/files/serve/a')])
    expect(first).toEqual(concurrent)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(first.renewAt).toBe(Date.now() + 5000)
    await vi.advanceTimersByTimeAsync(4999)
    expect(await client.protectedResource('/files/serve/a')).toEqual(first)
    expect(fetchMock).toHaveBeenCalledOnce()
    await vi.advanceTimersByTimeAsync(1)
    const [renewed, shared] = await Promise.all([client.protectedResource('/files/serve/a'), client.protectedResource('/files/serve/a')])
    expect(renewed.url).not.toBe(first.url)
    expect(shared).toEqual(renewed)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    client.invalidateResources()
    await client.protectedResource('/files/serve/a')
    expect(fetchMock).toHaveBeenCalledTimes(3)
    client.destroy()
  })

  it.each(['invalidateResources', 'clear', 'destroy'] as const)('rejects a resource body completed after %s', async (action) => {
    let resolve!: (value: unknown) => void
    const response = new Response()
    vi.spyOn(response, 'json').mockImplementation(() => new Promise(done => { resolve = done }))
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response))
    const client = new SessionClient('https://claire.test', 120, 30)
    const pending = client.protectedResource('/files/serve/a')
    const rejected = expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    await vi.waitFor(() => expect(resolve).toBeTypeOf('function'))
    client[action]()
    resolve({ token: 'late', expiresAt: Date.now() / 1000 + 60 })
    await rejected
    client.destroy()
  })

  beforeEach(() => sessionStorage.clear())
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it.each(['clear', 'destroy'] as const)('invalidates deferred HTTP on %s without restoring tokens or timers', async (action) => {
    vi.useFakeTimers()
    let resolve!: (response: Response) => void
    const fetchMock = vi.fn(() => new Promise<Response>((done) => { resolve = done }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())
    const pending = client.request('/slow')
    const rejected = expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    client[action]()
    const stored = sessionStorage.getItem(SESSION_KEY)
    expect((fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1].signal?.aborted).toBe(true)
    resolve(new Response(null, { headers: { 'X-Claire-Token': token(), 'X-Claire-Minitoken': token('minitoken') } }))
    await rejected
    // Flush jsdom's zero-delay storage events, not session refresh timers.
    await vi.advanceTimersByTimeAsync(0)
    expect(sessionStorage.getItem(SESSION_KEY)).toBe(stored)
    expect(sessionStorage.getItem('claire_mini_token')).toBeNull()
    expect(vi.getTimerCount()).toBe(0)
    if (action === 'destroy') {
      client.initialize(token())
      await expect(client.request('/later')).rejects.toMatchObject({ name: 'AbortError' })
      expect(vi.getTimerCount()).toBe(0)
    } else {
      client.initialize(token())
      await vi.advanceTimersByTimeAsync(0)
      expect(vi.getTimerCount()).toBe(0)
    }
    client.destroy()
  })

  it.each(['clear', 'destroy'] as const)('does not retry a deferred refresh after %s', async (action) => {
    vi.useFakeTimers()
    let reject!: (error: Error) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((_, fail) => { reject = fail })))
    const client = new SessionClient('https://claire.test', 3600, 1)
    client.initialize(token(), metadata())
    await vi.advanceTimersByTimeAsync(1000)
    client[action]()
    reject(new Error('network'))
    await vi.advanceTimersByTimeAsync(10000)
    expect(vi.getTimerCount()).toBe(0)
    client.destroy()
  })

  it('forwards caller cancellation and removes its listener after completion', async () => {
    const caller = new AbortController()
    const remove = vi.spyOn(caller.signal, 'removeEventListener')
    let resolve!: (response: Response) => void
    const fetchMock = vi.fn((_url: string, _init: RequestInit) => new Promise<Response>((done) => { resolve = done }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    const pending = client.request('/slow', { signal: caller.signal })
    const rejected = expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    caller.abort()
    expect(fetchMock.mock.calls[0][1].signal?.aborted).toBe(true)
    resolve(new Response())
    await rejected
    expect(remove).toHaveBeenCalledWith('abort', expect.any(Function))
    client.destroy()
  })

  it('keeps only the expiry timer when another response arrives during a failed refresh', async () => {
    vi.useFakeTimers()
    let reject!: (error: Error) => void
    vi.stubGlobal('fetch', vi.fn((url: string) => url.endsWith('/auth/refresh')
      ? new Promise<Response>((_, fail) => { reject = fail })
      : Promise.resolve(new Response())))
    const client = new SessionClient('https://claire.test', 3600, 1)
    client.initialize(token(), metadata())
    await vi.advanceTimersByTimeAsync(1000)
    await client.request('/other')
    reject(new Error('offline'))
    await vi.advanceTimersByTimeAsync(0)
    expect(vi.getTimerCount()).toBe(1)
    client.destroy()
    expect(vi.getTimerCount()).toBe(0)
  })

  it('adds the session header only to its own requests', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 204 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())

    await client.request('/history/count')

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(new Headers(init.headers).get('X-Claire-Auth')).toContain('header.')
    client.destroy()
  })

  it('mints a scoped token only for protected local file URLs', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ token: 'file-capability', expiresAt: Date.now() / 1000 + 60 })))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    client.initialize(token())

    expect((await client.protectedResource('/files/serve/file-1')).url).toContain('token=file-capability')
    expect((await client.protectedResource('/history/list')).url).not.toContain('token=')
    expect((await client.protectedResource('https://external.test/files/serve/file-1')).url).not.toContain('token=')
    expect((await client.protectedResource('//external.test/files/serve/file-1')).url).not.toContain('token=')
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ resources: [{ type: 'file', fileId: 'file-1' }] })
    client.destroy()
  })

  it('clears an expired server session after a rejected refresh', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 401 }))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 3590, 1)
    client.initialize(token(), metadata())

    await vi.advanceTimersByTimeAsync(11000)

    expect(fetchMock).toHaveBeenCalledWith(
      'https://claire.test/auth/refresh',
      expect.objectContaining({
        headers: expect.any(Headers),
      }),
    )
    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(new Headers(init.headers).get('Accept')).toBe('application/json')
    expect(client.hasSession()).toBe(false)
    expect(sessionStorage.getItem('claire_mini_token')).toBeNull()
    client.destroy()
  })
})
