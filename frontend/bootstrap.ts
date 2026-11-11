import type { ClaireBootstrap } from './types'

export function parseBootstrap(value: unknown, baseUrl: string): ClaireBootstrap {
  if (!value || typeof value !== 'object') throw new Error('Configuration frontend Claire absente')
  const config = value as ClaireBootstrap
  if (!['normal', 'embed'].includes(config.mode) || typeof config.threadId !== 'string'
    || typeof config.sessionId !== 'string' || !config.brainInfo || !Array.isArray(config.brains)) {
    throw new Error('Configuration frontend Claire invalide')
  }
  config.baseUrl = baseUrl.replace(/\/$/, '')
  return config
}

export function readTokensFromUrl(): { sessionToken?: string } {
  const url = new URL(window.location.href)
  const sessionToken = url.searchParams.get('token') || undefined
  const miniToken = url.searchParams.get('minitoken') || undefined
  if (sessionToken || miniToken) {
    url.searchParams.delete('token')
    url.searchParams.delete('minitoken')
    window.history.replaceState({}, document.title, `${url.pathname}${url.search}${url.hash}`)
  }
  if (miniToken || sessionToken) {
    throw new Error('Session credentials in URLs are not supported. Authenticate through SSO.')
  }
  return sessionToken ? { sessionToken } : {}
}
