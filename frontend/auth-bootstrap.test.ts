// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { completeAuthCallback, loadNormalBootstrap } from './services/page-bootstrap'
import { SESSION_KEY } from './services/session-client'
import PublicApp from './components/PublicApp.vue'
import { ping } from './services/connection'

const theme = { preset: 'light', tokens: { '--claire-accent': '#005c9f' }, variants: { controls: 'solid', effects: 'none' } }
const config = { mode: 'normal', threadId: 'thread', sessionId: 'tab', brainInfo: { name: 'Claire', description: '', avatar: '', theme }, brains: [] }
function status(authenticated = true, credential?: string): Response {
  const metadata = { tokenExpiresAt: Math.floor(Date.now() / 1000) + 3600,
    tokenRefreshAt: Math.floor(Date.now() / 1000) + 1800,
    idleExpiresAt: Math.floor(Date.now() / 1000) + 86400, absoluteExpiresAt: Math.floor(Date.now() / 1000) + 604800 }
  return Response.json({ authenticated, transport: 'header', ...metadata }, { headers: credential ? {
    'X-Claire-Token': credential, 'X-Session-Token-Expires-At': String(metadata.tokenExpiresAt),
    'X-Session-Token-Refresh-At': String(metadata.tokenRefreshAt),
    'X-Session-Idle-Expires-At': String(metadata.idleExpiresAt), 'X-Session-Absolute-Expires-At': String(metadata.absoluteExpiresAt),
  } : {} })
}

beforeEach(() => { sessionStorage.clear(); window.history.replaceState({}, '', '/') })
afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); vi.unstubAllGlobals(); sessionStorage.clear() })

describe('normal server-backed authentication bootstrap', () => {
  it('diagnoses a disconnected shell anonymously and retries bootstrap on demand', async () => {
    sessionStorage.setItem(SESSION_KEY, JSON.stringify({ token: 'opaque' }))
    const fetchMock = vi.fn().mockRejectedValueOnce(new TypeError('offline')).mockRejectedValueOnce(new TypeError('offline'))
      .mockResolvedValueOnce(status()).mockResolvedValueOnce(Response.json(config))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(PublicApp, { props: { data: { page: 'app', baseUrl: '/chat/' } }, global: { stubs: { ClaireApp: true } } })
    await flushPromises()
    expect(fetchMock.mock.calls[1][0]).toBe(`${location.origin}/chat/ping`)
    expect(fetchMock.mock.calls[1][1]).toMatchObject({ credentials: 'omit', cache: 'no-store', redirect: 'manual' })
    expect(fetchMock.mock.calls[1][1].headers).toBeUndefined()
    expect(wrapper.text()).toContain('Impossible de joindre Claire. Vérifiez votre connexion, puis réessayez.')
    expect(wrapper.text()).not.toContain('500')
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.find('claire-app-stub').exists()).toBe(true)
    wrapper.unmount()
  })

  it.each([new Response('pong', { status: 503 }), new Response('<html>login</html>'),
    Object.defineProperty(new Response('pong'), 'redirected', { value: true })])('rejects unexpected ping responses %#', async response => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response))
    expect(await ping('')).toBe('unexpected')
  })

  it('shares the five-second deadline through body reading and releases it afterwards', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.fn().mockResolvedValueOnce({ status: 200, text: () => new Promise(() => {}) }).mockResolvedValueOnce(new Response('pong'))
    vi.stubGlobal('fetch', fetchMock)
    const pending = ping('')
    expect(ping('/')).toBe(pending)
    await vi.advanceTimersByTimeAsync(5000)
    expect(await pending).toBe('unreachable')
    expect(fetchMock.mock.calls[0][1].signal.aborted).toBe(true)
    expect(await ping('')).toBe('reachable')
  })

  it.each([new Response('', { status: 503 }), new Response('invalid JSON'), new DOMException('cancelled', 'AbortError')])('does not probe application errors or cancellation %#', async result => {
    const fetchMock = vi.fn(async () => { if (result instanceof DOMException) throw result; return result })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(PublicApp, { props: { data: { page: 'app', baseUrl: '' } } })
    await flushPromises()
    expect(fetchMock).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('checks status before bootstrap and transfers authoritative theme and deadlines', async () => {
    sessionStorage.setItem(SESSION_KEY, JSON.stringify({ token: 'opaque' }))
    const fetchMock = vi.fn().mockResolvedValueOnce(status()).mockResolvedValueOnce(Response.json({ ...config, layoutMode: 'compact' }))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(PublicApp, { props: { data: { page: 'app', baseUrl: '' } }, global: {
      stubs: { ClaireApp: { name: 'ClaireApp', props: ['config'], template: '<div data-chat>Chat</div>' } },
    } })
    await flushPromises()
    expect(wrapper.find('[data-chat]').exists()).toBe(true)
    expect(wrapper.getComponent({ name: 'ClaireApp' }).props('config')).toMatchObject({ brainInfo: { theme }, layoutMode: 'compact', sessionToken: 'opaque',
      sessionMetadata: { tokenRefreshAt: expect.any(Number) } })
    expect(fetchMock.mock.calls.map(call => new URL(call[0]).pathname)).toEqual(['/auth/status', '/'])
    expect(new Headers(fetchMock.mock.calls[0][1].headers).get('X-Claire-Auth')).toBe('Bearer opaque')
    expect(fetchMock.mock.calls[0][1].credentials).toBe('omit')
    wrapper.unmount()
  })

  it('validates callback with status and never puts credentials in the redirect URL', async () => {
    sessionStorage.setItem('host-draft', 'keep')
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(status(true, 'finalized')))
    expect(await completeAuthCallback({ page: 'callback', baseUrl: '', sessionToken: 'callback', redirectUrl: '/chat?foo=bar' })).toBe('/chat?foo=bar')
    expect(JSON.parse(sessionStorage.getItem(SESSION_KEY)!)).toMatchObject({ token: 'finalized' })
    expect(sessionStorage.getItem('host-draft')).toBe('keep')
  })

  it('rejects foreign callback redirects without storing or sending credentials', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    await expect(completeAuthCallback({ page: 'callback', baseUrl: '', sessionToken: 'opaque', redirectUrl: '//evil.test' })).rejects.toThrow('origin')
    expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('rejects a callback not authenticated by the server', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(status(false)))
    await expect(completeAuthCallback({ page: 'callback', baseUrl: '', sessionToken: 'opaque' })).rejects.toThrow('callback')
    expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
  })

  it('does not persist a late callback after its page is unmounted', async () => {
    let release!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(resolve => { release = resolve })))
    const lifecycle = new AbortController()
    const pending = completeAuthCallback({ page: 'callback', baseUrl: '', sessionToken: 'callback' }, lifecycle.signal)
    expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
    lifecycle.abort()
    release(status(true, 'late'))
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    expect(sessionStorage.getItem(SESSION_KEY)).toBeNull()
  })

  it('ignores the old storage key and restores without an expired Bearer credential', async () => {
    sessionStorage.setItem('claire_session_token', 'old')
    const fetchMock = vi.fn().mockResolvedValueOnce(status(false)).mockResolvedValueOnce(status(true, 'restored')).mockResolvedValueOnce(Response.json(config))
    vi.stubGlobal('fetch', fetchMock)
    expect(await loadNormalBootstrap('')).toMatchObject(config)
    expect(fetchMock.mock.calls.map(call => new URL(call[0]).pathname)).toEqual(['/auth/status', '/auth/remember', '/'])
    const remember = fetchMock.mock.calls[1][1]
    expect(remember).toMatchObject({ method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error' })
    expect(new Headers(remember.headers).has('X-Claire-Auth')).toBe(false)
    expect(new Headers(remember.headers).get('X-Claire-Remember')).toBe('1')
    expect(new Headers(fetchMock.mock.calls[2][1].headers).get('X-Claire-Auth')).toBe('Bearer restored')
    expect(sessionStorage.getItem('claire_session_token')).toBe('old')
  })

  it('restores a server-rejected cached credential once without replaying bootstrap', async () => {
    sessionStorage.setItem(SESSION_KEY, JSON.stringify({ token: 'rejected' }))
    const fetchMock = vi.fn().mockResolvedValueOnce(new Response(null, { status: 401 }))
      .mockResolvedValueOnce(status(true, 'new')).mockResolvedValueOnce(Response.json(config))
    vi.stubGlobal('fetch', fetchMock)
    expect(await loadNormalBootstrap('')).toMatchObject(config)
    expect(fetchMock.mock.calls.map(call => new URL(call[0]).pathname)).toEqual(['/auth/status', '/auth/remember', '/'])
  })

  it.each([409, 503])('does not reconnect or retry on status %s', async code => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: code }))
    vi.stubGlobal('fetch', fetchMock)
    await expect(loadNormalBootstrap('')).rejects.toThrow(String(code))
    expect(fetchMock).toHaveBeenCalledOnce()
  })

  it('shows SSO when status is absent and remember fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(status(false)).mockResolvedValueOnce(new Response(null, { status: 401 })))
    const wrapper = mount(PublicApp, { props: { data: { page: 'app', baseUrl: '' } } })
    await flushPromises()
    expect(wrapper.get('#claire-sso-panel').text()).toContain('Bienvenue')
    wrapper.unmount()
  })

  it('rejects cross-origin bootstrap before sending credentials', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    await expect(loadNormalBootstrap('https://evil.test')).rejects.toThrow('origin')
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('does not accept HTML as status', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('<html>login</html>')))
    await expect(loadNormalBootstrap('')).rejects.toThrow()
  })

  it('renders error details as text and does not authenticate error pages', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(PublicApp, { props: { data: {
      page: 'error', baseUrl: '', code: 403, title: '<img src=x onerror=alert(1)>', details: { message: '<script>alert(1)</script>' },
    } } })
    await flushPromises()
    expect(wrapper.find('script').exists()).toBe(false)
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.text()).toContain('<script>alert(1)</script>')
    expect(fetchMock).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
