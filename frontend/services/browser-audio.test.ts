// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { BrowserAudio } from './browser-audio'
import { SessionClient } from './session-client'

describe('BrowserAudio', () => {
  it.each(['complete', 'stop', 'decode', 'reject'] as const)('plays ordered independent blobs on one element and handles %s', async outcome => {
    const players: Player[] = []
    let rejectSecond!: (error: Error) => void
    class Player {
      onended: (() => void) | null = null
      onerror: (() => void) | null = null
      pause = vi.fn()
      play = vi.fn(() => this.play.mock.calls.length === 2
        ? new Promise<void>((_, reject) => { rejectSecond = reject }) : Promise.resolve())
      constructor(public src: string) { players.push(this) }
    }
    vi.stubGlobal('Audio', Player)
    const create = vi.fn((blob: Blob) => `blob:${blob.size}`)
    const revoke = vi.fn()
    vi.stubGlobal('URL', class extends URL {
      static createObjectURL = create
      static revokeObjectURL = revoke
    })
    const client = new SessionClient('', 120, 30)
    const audio = new BrowserAudio(client, 300)
    const ended = vi.fn()
    const parts = [new Blob(['a']), new Blob(['bb']), new Blob(['ccc'])]
    await audio.playReady(parts, ended)
    expect(players).toHaveLength(1)
    expect(create.mock.calls.map(([blob]) => blob)).toEqual([parts[0]])
    const staleEnded = players[0].onended
    const staleError = players[0].onerror
    players[0].onended?.()
    expect(players[0].src).toBe('blob:2')
    expect(revoke).toHaveBeenCalledWith('blob:1')
    staleEnded?.()
    staleError?.()
    expect(create).toHaveBeenCalledTimes(2)
    expect(ended).not.toHaveBeenCalled()
    const secondEnded = players[0].onended
    const secondError = players[0].onerror
    if (outcome === 'stop') audio.stopPlayback()
    if (outcome === 'decode') secondError?.()
    if (outcome === 'reject') rejectSecond(new Error('denied'))
    if (outcome === 'complete') secondEnded?.()
    await Promise.resolve()
    if (outcome !== 'reject') rejectSecond(new Error('stale rejection'))
    await Promise.resolve()
    secondEnded?.()
    secondError?.()
    if (outcome === 'complete') {
      expect(players[0].src).toBe('blob:3')
      expect(create.mock.calls.map(([blob]) => blob)).toEqual(parts)
      expect(ended).not.toHaveBeenCalled()
      players[0].onended?.()
      expect(ended).toHaveBeenCalledExactlyOnceWith()
      expect(revoke.mock.calls.map(([url]) => url)).toEqual(['blob:1', 'blob:2', 'blob:3'])
    } else {
      expect(create).toHaveBeenCalledTimes(2)
      expect(revoke.mock.calls.map(([url]) => url)).toEqual(['blob:1', 'blob:2'])
      if (outcome === 'stop') expect(ended).not.toHaveBeenCalled()
      else expect(ended).toHaveBeenCalledExactlyOnceWith(expect.any(Error))
    }
    audio.destroy()
    client.destroy()
  })

  it.each(['AbortError', 'NotAllowedError'])('absorbs an old %s and ignores saved player callbacks', async (name) => {
    const players: Player[] = []
    let reject!: (error: Error) => void
    class Player {
      onended: (() => void) | null = null
      onerror: (() => void) | null = null
      pause = vi.fn()
      constructor(public src: string) { players.push(this) }
      play(): Promise<void> {
        return players.length === 1 ? new Promise((_, fail) => { reject = fail }) : Promise.resolve()
      }
    }
    vi.stubGlobal('Audio', Player)
    vi.stubGlobal('URL', class extends URL {
      static createObjectURL = vi.fn().mockReturnValue('blob:audio')
      static revokeObjectURL = vi.fn()
    })
    const client = new SessionClient('', 120, 30)
    const audio = new BrowserAudio(client, 300)
    const oldCallback = vi.fn()
    const callback = vi.fn()
    const pending = audio.playReady(new Blob(['old']), oldCallback)
    const ended = players[0].onended
    const error = players[0].onerror
    await audio.playReady(new Blob(['new']), callback)
    reject(new DOMException('superseded', name))
    await expect(pending).resolves.toBeUndefined()
    ended?.()
    error?.()
    expect(players[1].pause).not.toHaveBeenCalled()
    expect(oldCallback).not.toHaveBeenCalled()
    players[1].onended?.()
    expect(callback).toHaveBeenCalledOnce()
    audio.destroy()
    client.destroy()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })

  it('stops a microphone granted after destruction without creating a recorder', async () => {
    vi.useFakeTimers()
    let resolve!: (stream: MediaStream) => void
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn(() => new Promise<MediaStream>((done) => { resolve = done })) },
    })
    const recorder = vi.fn()
    vi.stubGlobal('MediaRecorder', recorder)
    const client = new SessionClient('', 120, 30)
    const audio = new BrowserAudio(client, 300)
    const finished = vi.fn()
    const pending = audio.startRecording(finished)
    audio.destroy()
    const stop = vi.fn()
    resolve({ getTracks: () => [{ stop }] } as unknown as MediaStream)
    await pending
    expect(stop).toHaveBeenCalledOnce()
    expect(recorder).not.toHaveBeenCalled()
    expect(finished).not.toHaveBeenCalled()
    expect(vi.getTimerCount()).toBe(0)
    await expect(audio.startRecording(finished)).rejects.toMatchObject({ name: 'AbortError' })
    client.destroy()
  })

  it('isolates overlapping permissions and delayed recorder callbacks', async () => {
    vi.useFakeTimers()
    const grants: Array<(stream: MediaStream) => void> = []
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn(() => new Promise<MediaStream>((resolve) => grants.push(resolve))) },
    })
    const recorders: Recorder[] = []
    class Recorder {
      static isTypeSupported(): boolean { return true }
      state = 'inactive'
      mimeType = 'audio/ogg'
      ondataavailable: ((event: { data: Blob }) => void) | null = null
      onstop: (() => void) | null = null
      constructor() { recorders.push(this) }
      start(): void { this.state = 'recording' }
      stop(): void { this.state = 'inactive' }
    }
    vi.stubGlobal('MediaRecorder', Recorder)
    const client = new SessionClient('', 120, 30)
    const audio = new BrowserAudio(client, 1)
    const oldFinished = vi.fn()
    const finished = vi.fn()
    const stops = [vi.fn(), vi.fn(), vi.fn()]
    const stream = (index: number) => ({ getTracks: () => [{ stop: stops[index] }] }) as unknown as MediaStream
    const first = audio.startRecording(oldFinished)
    const second = audio.startRecording(oldFinished)
    grants[1](stream(1))
    await second
    grants[0](stream(0))
    await first
    expect(stops[0]).toHaveBeenCalledOnce()
    expect(recorders).toHaveLength(1)
    const third = audio.startRecording(finished)
    grants[2](stream(2))
    await third
    recorders[0].ondataavailable?.({ data: new Blob(['stale']) })
    recorders[0].onstop?.()
    expect(stops[2]).not.toHaveBeenCalled()
    expect(vi.getTimerCount()).toBe(1)
    recorders[1].ondataavailable?.({ data: new Blob(['new']) })
    await vi.advanceTimersByTimeAsync(1000)
    recorders[1].onstop?.()
    expect(oldFinished).not.toHaveBeenCalled()
    expect(finished).toHaveBeenCalledWith(expect.objectContaining({ size: 3, type: 'audio/ogg' }), 'audio/ogg')
    expect(stops[1]).toHaveBeenCalledOnce()
    expect(stops[2]).toHaveBeenCalledOnce()
    expect(vi.getTimerCount()).toBe(0)
    audio.destroy()
    client.destroy()
  })

  it('sends an OpenAI-compatible multipart transcription request', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(
      JSON.stringify({ text: 'Bonjour Claire' }),
      { status: 200, headers: { 'Content-Type': 'application/json' } },
    ))
    vi.stubGlobal('fetch', fetchMock)
    const client = new SessionClient('https://claire.test', 120, 30)
    const audio = new BrowserAudio(client, 300)

    const text = await audio.transcribe(
      new Blob(['audio'], { type: 'audio/webm' }),
      'audio/webm',
      'voxtral-mini-latest',
    )

    expect(text).toBe('Bonjour Claire')
    expect(fetchMock.mock.calls[0][0]).toBe('https://claire.test/v1/audio/transcriptions')
    const body = (fetchMock.mock.calls[0][1] as RequestInit).body as FormData
    expect(body.get('model')).toBe('voxtral-mini-latest')
    expect(body.get('response_format')).toBe('json')
    expect(body.get('file')).toBeInstanceOf(File)
    audio.destroy()
    client.destroy()
  })

  it('reports a rejected microphone permission', async () => {
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockRejectedValue(new Error('denied')) },
    })
    vi.stubGlobal('MediaRecorder', class {
      public static isTypeSupported(): boolean { return true }
    })
    const client = new SessionClient('', 120, 30)
    const audio = new BrowserAudio(client, 300)

    await expect(audio.startRecording(() => {})).rejects.toThrow('denied')
    audio.destroy()
    client.destroy()
  })

  it('unlocks playback before waiting for speech generation', async () => {
    const events: string[] = []
    const play = vi.fn()
      .mockImplementationOnce(() => {
        events.push('play')
        return Promise.reject(new Error('unlock rejected'))
      })
      .mockImplementation(() => {
        events.push('play')
        return Promise.resolve()
      })
    const pause = vi.fn()
    class AudioMock {
      public currentTime = 0
      public onended: (() => void) | null = null
      public onerror: (() => void) | null = null
      public src: string

      public constructor(src = '') {
        this.src = src
        events.push(`audio:${src.startsWith('data:audio/wav') ? 'unlock' : 'other'}`)
      }

      public play = play
      public pause = pause
    }
    vi.stubGlobal('Audio', AudioMock)
    vi.stubGlobal('fetch', vi.fn().mockImplementation(async () => {
      events.push('fetch')
      return new Response(new Blob(['mp3']), {
        status: 200,
        headers: { 'Content-Type': 'audio/mpeg' },
      })
    }))
    vi.stubGlobal('URL', class extends URL {
      static createObjectURL = vi.fn().mockReturnValue('blob:audio')
      static revokeObjectURL = vi.fn()
    })
    const client = new SessionClient('https://claire.test', 120, 30)
    const audio = new BrowserAudio(client, 300)

    await audio.play('Bonjour', 'voxtral-mini-tts-latest', 'fr_marie_neutral', () => {})

    expect(events.slice(0, 3)).toEqual(['audio:unlock', 'play', 'fetch'])
    expect(play).toHaveBeenCalledTimes(2)
    audio.destroy()
    client.destroy()
  })

  it('does not report an error when playback ends or is stopped', async () => {
    const players: AudioMock[] = []
    class AudioMock {
      public currentTime = 0
      public onended: (() => void) | null = null
      public onerror: (() => void) | null = null
      private source: string

      public constructor(src = '') {
        this.source = src
        players.push(this)
      }

      public get src(): string { return this.source }

      public set src(value: string) {
        this.source = value
        if (value === '') this.onerror?.()
      }

      public play(): Promise<void> { return Promise.resolve() }
      public pause(): void {}
    }
    vi.stubGlobal('Audio', AudioMock)
    vi.stubGlobal('URL', {
      createObjectURL: vi.fn().mockReturnValue('blob:audio'),
      revokeObjectURL: vi.fn(),
    })
    const client = new SessionClient('', 120, 30)
    const audio = new BrowserAudio(client, 300)
    const onEnded = vi.fn()

    await audio.playReady(new Blob(['mp3']), onEnded)
    players[0].onended?.()

    expect(onEnded).toHaveBeenCalledOnce()
    expect(onEnded).toHaveBeenCalledWith()

    await audio.playReady(new Blob(['mp3']), onEnded)
    audio.stopPlayback()

    expect(onEnded).toHaveBeenCalledOnce()
    audio.destroy()
    client.destroy()
  })
})
