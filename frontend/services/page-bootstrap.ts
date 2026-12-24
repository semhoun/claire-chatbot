import { parseBootstrap } from '../bootstrap'
import type { ClaireBootstrap, PageData } from '../types'
import { SessionClient } from './session-client'

export async function loadNormalBootstrap(baseUrl: string, sessionToken?: string, signal?: AbortSignal): Promise<ClaireBootstrap | null> {
  const target = new URL(`${baseUrl}/`, window.location.origin)
  if (target.origin !== window.location.origin) throw new Error('Invalid bootstrap origin')
  const client = new SessionClient(baseUrl, 3600, 30, true)
  const abort = () => client.destroy()
  signal?.addEventListener('abort', abort, { once: true })
  try {
    signal?.throwIfAborted()
    client.initialize(sessionToken)
    let response = await client.status()
    if (response.status === 401 || (response.ok && !client.hasSession())) {
      const restored = await client.remember()
      if (!restored.ok && ![401, 403].includes(restored.status)) throw new Error(`HTTP ${restored.status}`)
      response = restored
    }
    if ([401, 403].includes(response.status)) { client.clear(); return null }
    if (!response.ok) throw new Error(`HTTP ${response.status}`)
    const token = client.getCredential()
    if (token && response.headers.get('X-Claire-Admin-Check') === '1') {
      try {
        const check = await fetch(new URL('auth/admin-check', target), {
          method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal,
          headers: { 'X-Claire-Auth': `Bearer ${token}`, 'X-Claire-Remember': '1', Accept: 'application/json' },
        })
        if (check.status === 200) {
          const url = new URL((await check.json()).url)
          signal?.throwIfAborted()
          if (url.protocol === 'https:' && url.searchParams.get('prompt') === 'none') {
            window.location.replace(url.href)
            return null
          }
        }
      } catch {
        // An optional permission check must not block an authenticated chat.
        signal?.throwIfAborted()
      }
    }
    response = await client.request('/', { headers: { Accept: 'application/json' }, cache: 'no-store' })
    if ([401, 403].includes(response.status)) { client.clear(); return null }
    if (!response.ok) throw new Error(`HTTP ${response.status}`)
    const config = parseBootstrap(await response.json(), baseUrl)
    signal?.throwIfAborted()
    config.sessionMetadata = client.getMetadata()
    config.sessionToken = client.getCredential()
    return config
  } finally {
    signal?.removeEventListener('abort', abort)
    client.destroy()
  }
}

export async function completeAuthCallback(data: PageData, signal?: AbortSignal): Promise<string> {
  const target = new URL(data.redirectUrl || '/', window.location.origin)
  if (target.origin !== window.location.origin) throw new Error('Invalid redirect origin')
  if (!data.sessionToken) throw new Error('Invalid callback session')
  const client = new SessionClient(window.location.origin, 3600, 30)
  const abort = () => client.destroy()
  signal?.addEventListener('abort', abort, { once: true })
  try {
    signal?.throwIfAborted()
    client.initialize(data.sessionToken)
    const status = await client.status()
    if (!status.ok || !client.hasSession()) {
      client.clear()
      throw new Error('Expired callback session')
    }
    signal?.throwIfAborted()
    const persistent = new SessionClient(window.location.origin, 3600, 30, true)
    persistent.initialize(client.getCredential(), client.getMetadata())
    persistent.destroy()
  } finally { signal?.removeEventListener('abort', abort); client.destroy() }
  return target.pathname + target.search + target.hash
}
