// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest'
import { nextTick, reactive } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import ClaireApp from './ClaireApp.vue'
import ChatMessages from './ChatMessages.vue'
import MarkdownContent from './MarkdownContent'
import * as markdown from '../markdown'
import { BrowserAudio } from '../services/browser-audio'
import { SessionClient } from '../services/session-client'
import type { ChatMessage, ClaireBootstrap, DisplayMode } from '../types'

describe('safe Vue chat rendering', () => {
  const malformed = '@@GENERATED@@5829b4de-0ffe-45be-9883-c80d5f8d0a69@'
  const canonical = `${malformed}@`

  it.each(['pdf', 'image', 'audio'])('downloads a repaired UUID reference for %s without changing canonical rendering', async type => {
    const url = `/files/serve/${encodeURIComponent(canonical)}`
    const wrapper = mount(MarkdownContent, { props: {
      text: `Le Couloir des Ombres (${malformed})`, files: [],
    } })
    expect(wrapper.find('a, img, audio').exists()).toBe(false)
    await wrapper.setProps({ files: [{ id: canonical, name: 'couloir', type: 'pending', url: null }] })
    expect(wrapper.find('[role="status"]').exists()).toBe(true)
    expect(wrapper.find('a, img, audio').exists()).toBe(false)
    await wrapper.setProps({ files: [{ id: canonical, name: 'couloir', type, url }] })
    expect(wrapper.get('a[download]').attributes()).toMatchObject({ href: url, download: 'couloir' })
    expect(wrapper.text()).toBe('Le Couloir des Ombres (couloir Télécharger)')
    expect(wrapper.find('img, audio').exists()).toBe(false)
    await wrapper.setProps({ text: canonical })
    if (type === 'image' || type === 'audio') {
      expect(wrapper.get(type === 'image' ? 'img' : 'audio').attributes('data-protected-src')).toBe(url)
      expect(wrapper.find('a[download]').exists()).toBe(false)
    } else {
      expect(wrapper.get('a[download]').attributes('href')).toBe(url)
    }
    wrapper.unmount()
  })

  it('leaves partial UUIDs, non-UUID tags and code literals untouched', () => {
    const partial = '@@GENERATED@@5829b4de-0ffe-45be-9883-c80d5f8d0a6@'
    const text = `${partial} @@GENERATED@@file@ ${malformed}suffix`
    const wrapper = mount(MarkdownContent, { props: {
      text: `${text}\n\n\`${malformed}\`\n\n\`\`\`text\n${malformed}\n\`\`\`\n\n    ${malformed}`,
      files: [{ id: canonical, name: 'couloir', type: 'pdf', url: '/files/serve/authorized' }],
    } })
    expect(wrapper.get('p').text()).toBe(text)
    expect(wrapper.findAll('code').map(code => code.text())).toEqual([malformed, malformed, malformed])
    expect(wrapper.find('a, img, audio, .claire-generated-unresolved').exists()).toBe(false)
    wrapper.unmount()
  })

  it('defers Markdown image URLs to resource authorization without losing labels or titles', () => {
    const wrapper = mount(MarkdownContent, { props: {
      text: '![Photo](/files/serve/upload "Original")\n\n![Public](https://images.test/photo.png)', files: [],
    } })
    expect(wrapper.findAll('img').map(image => image.attributes('data-protected-src')))
      .toEqual(['/files/serve/upload', 'https://images.test/photo.png'])
    expect(wrapper.findAll('img[src]')).toHaveLength(0)
    expect(wrapper.get('img').attributes()).toMatchObject({ alt: 'Photo', title: 'Original' })
    wrapper.unmount()
  })

  it('renders the generated img syntax advertised by the brain without activating HTML attributes', () => {
    const id = '@@GENERATED@@83b00160-e9d9-4cae-b334-09f496c1f028@@'
    const wrapper = mount(MarkdownContent, { props: {
      text: `Avant <img alt="Vue &amp; profil" src="${id}" onerror="alert(1)"> apres\n\n\`<img src="${id}">\``,
      files: [{ id, name: 'image.png', type: 'image', url: `/files/serve/${encodeURIComponent(id)}` }],
    } })
    expect(wrapper.get('p').text()).toBe('Avant  apres')
    expect(wrapper.get('img').attributes('alt')).toBe('Vue & profil')
    expect(wrapper.find('[onerror]').exists()).toBe(false)
    expect(wrapper.get('code').text()).toBe(`<img src="${id}">`)
    wrapper.unmount()
  })

  it('does not request an incomplete generated image reference during streaming', async () => {
    const partial = '@@GENERATED@@3c45dfea-803d-4f08-98bd-28b41546792a@'
    const complete = `${partial}@`
    const wrapper = mount(MarkdownContent, { props: {
      text: `![Image en cours](${partial})`,
      files: [],
    } })
    expect(wrapper.find('img, a').exists()).toBe(false)
    expect(wrapper.text()).toContain(partial)

    await wrapper.setProps({
      text: `![Image générée](${complete})`,
      files: [{ id: complete, name: 'image.png', type: 'image', url: '/files/serve/image' }],
    })
    expect(wrapper.get('img').attributes()).toMatchObject({
      alt: 'Image générée',
      'data-protected-src': '/files/serve/image',
    })
    expect(wrapper.find('img[src]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('only parses the changing bubble during streaming', async () => {
    const render = vi.spyOn(markdown, 'renderMarkdown')
    const messages = reactive(Array.from({ length: 100 }, (_, index): ChatMessage => ({
      id: String(index), message: `Message ${index}`, sent: false, time: '', toolsCall: [], files: [],
    })))
    const wrapper = mount(ChatMessages, { props: { messages, loading: false, audioEnabled: false, playing: null, pending: new Set<string>(), ready: new Map<string, Blob[]>(), failed: new Set<string>() } })
    try {
      expect(render).toHaveBeenCalledTimes(100)
      render.mockClear()
      messages[99].message = '**Streaming**'
      await nextTick()
      expect(render).toHaveBeenCalledExactlyOnceWith('**Streaming**')
      render.mockClear()
      messages[99].toolsCall = [{ id: 'tool', name: 'tool', inputs: [], running: true, result: null }]
      await nextTick()
      expect(render).not.toHaveBeenCalled()
    } finally { wrapper.unmount(); render.mockRestore() }
  })

  it.each([
    '<script>alert(1)</script><img src=x onerror=alert(1)>',
    '[click](javascript:alert(1))',
    '[click](jav&#x61;script:alert(1))',
    '![image](data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+) ',
    '<svg><a xlink:href="javascript:alert(1)">click</a></svg>',
    '[click](vbscript:msgbox(1))',
    '```html\n<img src=x onerror=alert(1)>\n```',
    '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
  ])('does not create active markup from %s', text => {
    const wrapper = mount(MarkdownContent, { props: { text, files: [] } })
    const root = wrapper.element
    expect(root.querySelector('script, iframe, svg:not(.claire-icon), [onerror], [onload]')).toBeNull()
    for (const element of root.querySelectorAll('[href], [src]')) {
      expect(element.getAttribute('href') || element.getAttribute('src')).not.toMatch(/^(javascript|vbscript|data|file):/i)
    }
    wrapper.unmount()
  })

  it('keeps generated images in table cells and labeled links in ordered steps', () => {
    const image = '@@GENERATED@@picture@@'
    const pdf = '@@GENERATED@@document@@'
    const wrapper = mount(MarkdownContent, { props: {
      text: `Avant\n\n| Gauche | Droite |\n| - | - |\n| ![Vue de face](${image}) | ![Vue de profil](${image}) |\n\n1. Avant [**Lire le rapport**](${pdf}) après.\n2. Ensuite [le même rapport](${pdf}).\n\nAprès`,
      files: [{ id: image, name: 'picture.png', type: 'image', url: '/files/serve/picture' }, { id: pdf, name: 'document.pdf', type: 'pdf', url: '/files/serve/document' }],
    } })
    expect(wrapper.findAll('td img').map(image => image.attributes('alt'))).toEqual(['Vue de face', 'Vue de profil'])
    expect(wrapper.findAll('td img').every(image => !image.attributes('src'))).toBe(true)
    const steps = wrapper.findAll('li')
    expect(steps[0].get('a strong').text()).toBe('Lire le rapport')
    expect(steps[0].text()).toBe('Avant Lire le rapport après.')
    expect(steps[1].get('a').text()).toBe('le même rapport')
    expect(wrapper.findAll('a')).toHaveLength(2)
    expect(wrapper.findAll('a[download]')).toHaveLength(2)
    expect(steps[0].get('a').attributes()).toMatchObject({ href: '/files/serve/document', download: 'document.pdf' })
    expect(Array.from(wrapper.element.children as HTMLCollectionOf<Element>).map(element => element.tagName)).toEqual(['P', 'TABLE', 'OL', 'P'])
    wrapper.unmount()
  })

  it('resolves a pending labeled PDF to a single download button', async () => {
    const id = '@@GENERATED@@document@@'
    const wrapper = mount(MarkdownContent, { props: {
      text: `[Télécharger **mon histoire**](${id})`,
      files: [{ id, name: 'histoire.pdf', type: 'pending', url: null }],
    } })
    expect(wrapper.get('[role="status"]').text()).toBe('Télécharger mon histoire')
    expect(wrapper.find('a').exists()).toBe(false)
    await wrapper.setProps({ files: [{ id, name: 'histoire.pdf', type: 'pdf', url: '/files/serve/document' }] })
    expect(wrapper.findAll('a')).toHaveLength(1)
    expect(wrapper.get('a').text()).toBe('Télécharger mon histoire')
    expect(wrapper.get('a strong').text()).toBe('mon histoire')
    expect(wrapper.get('a').attributes()).toMatchObject({ href: '/files/serve/document', download: 'histoire.pdf' })
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('preserves inline, fenced and indented code literals without creating attachments', () => {
    const id = '@@GENERATED@@file@@'
    const literal = `[Exemple](${id}) ![Image](${id}) ${id}`
    const wrapper = mount(MarkdownContent, { props: {
      text: `\`${literal}\`\n\n\`\`\`markdown\n${literal}\n\`\`\`\n\n    ${literal}`,
      files: [{ id, name: 'file.png', type: 'image', url: '/files/serve/file' }],
    } })
    expect(wrapper.findAll('code').map(code => code.text())).toEqual([literal, literal, literal])
    expect(wrapper.find('img, a, audio, .claire-generated-resource').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps unresolved references and labels visible, and resolves them in place later', async () => {
    const id = '@@GENERATED@@missing@@'
    const wrapper = mount(MarkdownContent, { props: { text: `Avant [Lire ici](${id}) puis ![Aperçu](${id}) et ${id} après`, files: [] } })
    expect(wrapper.text()).toBe(`Avant Lire ici (${id}) puis Aperçu (${id}) et ${id} après`)
    expect(wrapper.find('a, img, audio').exists()).toBe(false)
    await wrapper.setProps({ files: [{ id, name: 'image.png', type: 'image', url: '/files/serve/image' }] })
    expect(wrapper.get('a').text()).toBe('Lire ici')
    expect(wrapper.findAll('img').map(image => image.attributes('alt'))).toEqual(['Aperçu', 'image.png'])
    expect(wrapper.find('.claire-generated-unresolved').exists()).toBe(false)
    wrapper.unmount()
  })

  it('does not present a returned tool error as success or offer speech for terminal errors', async () => {
    const entry: ChatMessage = { id: 'answer', sent: false, time: '', message: '', files: [],
      toolsCall: [{ id: 'tool', name: 'generate_pdf', inputs: [], running: false,
        result: JSON.stringify({ status: 'error', message: 'PDF unavailable' }) }],
    }
    const wrapper = mount(ChatMessages, { props: { messages: [entry], loading: false, audioEnabled: true,
      playing: null, pending: new Set<string>(), ready: new Map<string, Blob[]>(), failed: new Set<string>() } })
    expect(wrapper.find('.claire-tools-failed').exists()).toBe(true)
    expect(wrapper.find('.claire-toolcall__icon--done').exists()).toBe(false)
    expect(wrapper.find('.claire-tools-running-flag').exists()).toBe(false)
    await wrapper.setProps({ messages: [{ ...entry, id: 'generation-error', error: true, toolsCall: [], message: 'Failure' }] })
    expect(wrapper.get('[role="alert"]').text()).toContain('Failure')
    expect(wrapper.find('[data-audio-listen]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('renders Markdown, escaped tools, timestamps, pending resources and final attachments in Vue', async () => {
    const entry: ChatMessage = { id: 'answer', sent: false, time: '2026-09-12T12:30:00Z',
      message: '**Bonjour**\n\n| A | B |\n| - | - |\n| 1 | 2 |\n\n@@GENERATED@@file@@',
      files: [{ id: '@@GENERATED@@file@@', type: 'pending', name: 'Génération', url: null }],
      toolsCall: [{ id: 'tool', name: '<script>tool</script>', inputs: [{ name: 'x', value: { html: '<img onerror=alert(1)>' } }], running: true, result: null }],
    }
    const wrapper = mount(ChatMessages, { props: { messages: [entry], loading: true, audioEnabled: true, playing: null, pending: new Set<string>(), ready: new Map<string, Blob[]>(), failed: new Set<string>() } })
    expect(wrapper.get('strong').text()).toBe('Bonjour')
    expect(wrapper.find('table').exists()).toBe(true)
    expect(wrapper.find('script').exists()).toBe(false)
    expect(wrapper.find('[onerror]').exists()).toBe(false)
    expect(wrapper.find('.claire-tools-running-flag').exists()).toBe(true)
    expect(wrapper.find('.claire-generated-image-placeholder').exists()).toBe(true)
    expect(wrapper.find('a.claire-generated-file').exists()).toBe(false)
    expect(wrapper.get('.claire-message__meta').text()).toMatch(/\d{2}:\d{2}/)
    wrapper.get<HTMLDetailsElement>('details').element.open = true
    await wrapper.setProps({ loading: false, messages: [{ ...entry, toolsCall: [{ ...entry.toolsCall[0], running: false, result: '<img src=x onerror=alert(1)>' }], files: [{ id: '@@GENERATED@@file@@', type: 'pdf', name: 'result.pdf', url: '/files/serve/file' }] }] })
    expect(wrapper.find('.claire-tools-running-flag').exists()).toBe(false)
    expect(wrapper.get<HTMLDetailsElement>('details').element.open).toBe(true)
    expect(wrapper.get('pre.claire-toolcall__result').text()).toBe('<img src=x onerror=alert(1)>')
    expect(wrapper.get('a[download]').attributes('download')).toBe('result.pdf')
    expect(wrapper.find('.claire-typing-indicator').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe.each<DisplayMode>(['normal', 'embed'])('draft protection (%s)', mode => {
  let wrapper: ReturnType<typeof mount<typeof ClaireApp>>
  let request: MockInstance<SessionClient['request']>
  let stream: EventTarget
  let sessionSwitchStatus: number

  beforeEach(async () => {
    const brainInfo = { name: 'Coach', description: '', avatar: '', theme: { preset: 'cyberpunk', tokens: {}, variants: {} } }
    const config: ClaireBootstrap = {
      mode, baseUrl: 'https://claire.test', acceptedExt: '.txt', threadId: 'original', sessionId: 'session',
      brainInfo, currentBrain: 'coach', brains: [{ ...brainInfo, slug: 'coach' }], comfyuiEnabled: false, workflows: [], currentWorkflow: '',
      longTermMemoryEnabled: false, layoutMode: 'full', audioAvailable: true, audioEnabled: true,
      audioAutoGenerate: false, audioDictationMode: 'auto_send', audioVoice: '', audioVoices: [],
      audioTranscriptionModel: '', audioSpeechModel: '', audioMaxRecordingSeconds: 60,
      user: { id: 'user', displayName: 'User' }, refreshBeforeExpire: 120, refreshMinInterval: 30,
    }
    const date = '2026-09-12T12:00:00Z'
    sessionSwitchStatus = 200
    vi.stubGlobal('EventSource', class extends EventTarget {
      constructor() { super(); stream = this }
      close() {}
    })
    vi.spyOn(SessionClient.prototype, 'initialize').mockImplementation(() => {})
    vi.spyOn(SessionClient.prototype, 'resourceToken').mockImplementation(async scope => ({
      token: 'stream', expiresAt: Date.now() + 60_000, renewAt: Date.now() + 30_000,
      resources: Array.isArray(scope) ? scope : [scope],
    }))
    request = vi.spyOn(SessionClient.prototype, 'request').mockImplementation(async (path, init) => {
      if (path === '/history/list') return Response.json({ histories: [{ threadId: 'saved', title: 'Saved', summary: '', updatedAt: date }] })
      if (path === '/files/list') return Response.json({ acceptedExt: '.txt', files: [
        { fileId: 'stored', filename: 'stored.txt', mimeType: 'text/plain', sizeBytes: 1, createdAt: date },
      ] })
      if (path === '/history/new' || path.startsWith('/history/open/')) {
        return Response.json({ threadId: 'saved', sessionId: 'session' }, { status: sessionSwitchStatus })
      }
      if (path === '/history/exchange/last') return Response.json({ messages: [], removedMessage: 'Dernier message' })
      if (path === '/brain/messages') return Response.json({
        submissionId: (init?.body as FormData).get('submissionId'), messageId: 'generation',
      }, { status: 202 })
      return new Response('0')
    })
    wrapper = mount(ClaireApp, { attachTo: document.body, props: { config } })
    await flushPromises()
    if (mode === 'embed') await wrapper.get('.claire-embed-toolbar__left').trigger('click')
    else await wrapper.get('.claire-options-toggle').trigger('click')
  })

  afterEach(() => {
    wrapper.unmount()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  const input = () => wrapper.get<HTMLTextAreaElement>('[aria-label="Votre message"]')
  const confirm = () => wrapper.get('.claire-modal .claire-btn--primary').trigger('click')
  const cancel = () => wrapper.get('.claire-modal .claire-btn--secondary').trigger('click')
  const chips = () => wrapper.findAll('.claire-chat-chip').map(element => element.text())
  const submitted = () => request.mock.calls.filter(([path]) => path === '/brain/messages')

  async function attachLocal(name: string): Promise<void> {
    const upload = wrapper.get<HTMLInputElement>('#claire-chat-upload')
    Object.defineProperty(upload.element, 'files', { configurable: true, value: [new File(['test'], name)] })
    await upload.trigger('change')
  }

  async function attachStored(): Promise<void> {
    await wrapper.get('#claire-files-toggle').trigger('click')
    await flushPromises()
    await wrapper.get('[aria-label="Ajouter ce fichier à la conversation"]').trigger('click')
  }

  function newConversationButton() {
    return wrapper.findAll<HTMLButtonElement>('button').find(button =>
      button.attributes('aria-label') === 'Nouvelle conversation' || button.text() === 'Nouvelle conversation')!
  }

  it.each(['new', 'history'])('confirms %s before discarding drafts, including attachment-only drafts', async destination => {
    await attachLocal('local.txt')
    await attachStored()
    if (destination === 'history') {
      await input().setValue('Brouillon')
      await wrapper.get('#claire-history-toggle').trigger('click')
      await flushPromises()
    }
    const button = destination === 'new' ? newConversationButton() : wrapper.get<HTMLButtonElement>('[aria-label="Afficher la conversation"]')
    const path = destination === 'new' ? '/history/new' : '/history/open/saved?sessionId=session'
    button.element.focus()
    await button.trigger('click')
    const dialog = wrapper.get('.claire-modal[role="dialog"]')
    expect(dialog.attributes('aria-modal')).toBe('true')
    expect(dialog.text()).toContain('pièces jointes')
    expect(request.mock.calls.some(([called]) => called === path)).toBe(false)
    await dialog.get('.claire-modal__close').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('.claire-modal[role="dialog"]').exists()).toBe(false)
    expect(document.activeElement).toBe(button.element)
    expect(chips()).toEqual(['local.txt', 'stored.txt'])
    expect(input().element.value).toBe(destination === 'history' ? 'Brouillon' : '')
    await button.trigger('click')
    await confirm()
    await flushPromises()
    expect(request.mock.calls.filter(([called]) => called === path)).toHaveLength(1)
    expect(input().element.value).toBe('')
    expect(chips()).toEqual([])
  })

  it('retains the composer when confirmed navigation fails', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    sessionSwitchStatus = 500
    await input().setValue('Brouillon')
    await attachLocal('local.txt')
    await newConversationButton().trigger('click')
    await confirm()
    await flushPromises()
    expect(input().element.value).toBe('Brouillon')
    expect(chips()).toEqual(['local.txt'])
    expect(wrapper.text()).toContain('Une erreur est survenue.')
  })

  it('does not discard a revision that changed while the navigation confirmation was open', async () => {
    await input().setValue('Brouillon initial')
    await newConversationButton().trigger('click')
    await input().setValue('Brouillon modifié')
    await confirm()
    expect(request.mock.calls.some(([path]) => path === '/history/new')).toBe(false)
    expect(input().element.value).toBe('Brouillon modifié')
  })

  it('confirms undo before restoring over draft text and keeps its attachments', async () => {
    await input().setValue('Brouillon')
    await attachLocal('local.txt')
    const undo = wrapper.get('[aria-label="Annuler le dernier échange"]')
    await undo.trigger('click')
    await cancel()
    expect(request.mock.calls.some(([path]) => path === '/history/exchange/last')).toBe(false)
    expect(input().element.value).toBe('Brouillon')
    await undo.trigger('click')
    await confirm()
    await flushPromises()
    expect(input().element.value).toBe('Dernier message')
    expect(chips()).toEqual(['local.txt'])
  })

  it('does not replace a newer draft when restoring a rolled-back message without consent', async () => {
    await input().setValue('Original')
    await attachLocal('original.txt')
    await wrapper.get('#claire-brain-chat').trigger('submit')
    await flushPromises()
    const submissionId = (submitted()[0][1]?.body as FormData).get('submissionId')
    stream.dispatchEvent(new MessageEvent('chat.snapshot', { data: JSON.stringify({ responding: false, messages: [] }) }))
    await flushPromises()
    await input().setValue('Nouveau brouillon')
    await attachLocal('nouveau.txt')
    stream.dispatchEvent(new MessageEvent('chat.error', { data: JSON.stringify({
      submissionId, messageId: 'generation', turnStatus: 'rolled_back', rollbackConfirmed: true,
    }) }))
    await flushPromises()
    const restore = wrapper.findAll('button').find(button => button.text() === 'Restaurer le message et ses pièces jointes')!
    await restore.trigger('click')
    await cancel()
    expect(input().element.value).toBe('Nouveau brouillon')
    expect(chips()).toEqual(['nouveau.txt'])
    await restore.trigger('click')
    await confirm()
    expect(input().element.value).toBe('Original')
    expect(chips()).toEqual(['original.txt'])
  })

  it('does not send Enter used to confirm IME, including Safari keyCode 229', async () => {
    await input().setValue('Texte')
    for (const options of [{ isComposing: true }, { keyCode: 229 }]) {
      const event = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true, ...options })
      input().element.dispatchEvent(event)
      expect(event.defaultPrevented).toBe(false)
    }
    await input().trigger('compositionstart')
    await wrapper.get('#claire-brain-chat').trigger('submit')
    await input().trigger('compositionend')
    expect(submitted()).toHaveLength(0)
    await input().trigger('keydown', { key: 'Enter', shiftKey: true })
    expect(submitted()).toHaveLength(0)
    await input().trigger('keydown', { key: 'Enter' })
    expect(submitted()).toHaveLength(1)
  })

  it.each(['empty', 'existing', 'edited', 'composing'])('keeps auto-send safe when dictation meets an %s composer', async scenario => {
    let finish!: (audio: Blob, type: string) => void | Promise<void>
    let resolve!: (text: string) => void
    vi.spyOn(BrowserAudio.prototype, 'supported').mockReturnValue(true)
    vi.spyOn(BrowserAudio.prototype, 'startRecording').mockImplementation(async callback => { finish = callback })
    vi.spyOn(BrowserAudio.prototype, 'transcribe').mockImplementation(() => new Promise(done => { resolve = done }))
    if (scenario === 'existing') {
      await input().setValue('Brouillon')
      await attachLocal('local.txt')
    }
    await wrapper.get('[aria-label="Dicter un message"]').trigger('click')
    const pending = finish(new Blob(['audio']), 'audio/webm')
    if (scenario === 'edited') await input().setValue('Brouillon')
    if (scenario === 'composing') {
      await input().trigger('compositionstart')
      input().element.value = '変換'
      await input().trigger('input')
    }
    resolve('Dictée')
    await pending
    await flushPromises()

    if (scenario === 'empty') {
      expect(submitted()).toHaveLength(1)
      expect((submitted()[0][1]?.body as FormData).get('message')).toBe('Dictée')
      return
    }
    expect(submitted()).toHaveLength(0)
    if (scenario === 'composing') {
      expect(input().element.value).toBe('変換')
      await input().trigger('compositionend')
      expect(input().element.value).toBe('変換\nDictée')
    } else expect(input().element.value).toBe('Brouillon\nDictée')
    if (scenario === 'existing') expect(chips()).toEqual(['local.txt'])
  })
})
