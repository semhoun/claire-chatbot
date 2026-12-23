export class TransportError extends Error {}

export async function fetchWithTransportError(url: string, init: RequestInit): Promise<Response> {
  try {
    return await window.fetch(url, init)
  } catch (error) {
    if (init.signal?.aborted || (error as Error)?.name === 'AbortError') throw error
    throw new TransportError(error instanceof Error ? error.message : 'Network error')
  }
}

type Reachability = 'reachable' | 'unexpected' | 'unreachable'
const pending = new Map<string, Promise<Reachability>>()

async function probe(url: string, signal: AbortSignal): Promise<Reachability> {
  try {
    const response = await window.fetch(url, {
      credentials: 'omit', cache: 'no-store', redirect: 'manual', mode: 'same-origin', referrerPolicy: 'no-referrer', signal,
    })
    if (response.status !== 200 || response.redirected) return 'unexpected'
    return await response.text() === 'pong' ? 'reachable' : 'unexpected'
  } catch { return 'unreachable' }
}

export function ping(baseUrl: string): Promise<Reachability> {
  const base = new URL(baseUrl || '/', window.location.origin)
  if (base.origin !== window.location.origin) return Promise.resolve('unexpected')
  const url = `${base.origin}${base.pathname.replace(/\/$/, '')}/ping`
  const existing = pending.get(url)
  if (existing) return existing
  const controller = new AbortController()
  let timer: number
  const timeout = new Promise<Reachability>(resolve => {
    timer = window.setTimeout(() => { controller.abort(); resolve('unreachable') }, 5000)
  })
  const result = Promise.race([probe(url, controller.signal), timeout]).finally(() => {
    window.clearTimeout(timer)
    pending.delete(url)
  })
  pending.set(url, result)
  return result
}

export function connectionMessage(result: Reachability): string {
  if (result === 'unreachable') return 'Impossible de joindre Claire. Vérifiez votre connexion, puis réessayez.'
  if (result === 'unexpected') return 'Claire ne répond pas comme prévu.'
  return ''
}
