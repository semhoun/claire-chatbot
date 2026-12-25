// @vitest-environment jsdom
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AddonAdmin from './AddonAdmin.vue'
import ThemeEditor from './ThemeEditor.vue'
import type { ClaireBootstrap } from '../types'

const config = {
  mode: 'normal', baseUrl: 'https://claire.test', admin: true, adminSubject: 'alice',
  adminExpiresAt: Math.floor(Date.now() / 1000) + 600,
} as ClaireBootstrap
const brain = { id: 'a/b', version: 3, family: 'brain', slug: 'coach', active: true,
  definition: { name: 'Coach', description: '', avatarId: null, theme: 'neon', welcomes: ['Hi\nthere'], instruction: 'Help' } }
const workflow = { id: 'w', version: 5, family: 'workflow', slug: 'graph', active: false,
  definition: { label: 'Graph', workflow: '{"text":"{{PROMPT}}"}' } }
const catalog = { addons: [brain, workflow], themes: ['cyberpunk', 'light', 'neon'] }
const neon = { id: 'n/e', slug: 'neon', active: true, version: 6,
  definition: { tokens: { '--claire-accent': '#abcdef' }, variants: { effects: 'glow' } },
  usages: [{ slug: 'coach', active: true, default: false }] }
const cyberpunk = { ...neon, id: 'c', slug: 'cyberpunk', definition: { tokens: {}, variants: {} },
  usages: [{ slug: 'legacy', active: false, default: true }, { slug: 'agent', active: true, default: false }] }
const light = { ...neon, id: 'l', slug: 'light', usages: [] }
const shared = { themes: [neon, cyberpunk, light] }
const storageKey = `claire-addon-draft:${config.baseUrl}`
const request = vi.fn(async (path: string, _init?: RequestInit) => Response.json(path === '/admin/themes' ? shared : catalog))
const body = (index = 2) => JSON.parse(String(request.mock.calls[index][1]?.body))
enableAutoUnmount(afterEach)
beforeEach(() => {
  HTMLDialogElement.prototype.showModal = vi.fn()
  HTMLDialogElement.prototype.close = vi.fn()
})
afterEach(() => {
  request.mockReset()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  sessionStorage.clear()
  vi.useRealTimers()
})

async function setup(restore = false) {
  const wrapper = mount(AddonAdmin, { attachTo: document.body, props: { config, client: { request } },
    global: { stubs: { ThemePreview: true, ThemeValue: true } } })
  if (!restore) wrapper.vm.open()
  await flushPromises()
  return wrapper
}

describe('instance addon editor', () => {
  const avatar = { id: 'shared', name: 'Coach.png', width: 120, height: 100, usageCount: 2, activeCount: 1 }

  it('imports multipart, reuses public portraits and only saves the chosen id on submit', async () => {
    const wrapper = await setup()
    request.mockImplementation(async (path, init) => path === '/admin/avatars'
      ? Response.json(init?.method === 'POST' ? { avatar } : { avatars: [avatar] }) : new Response('png'))
    await wrapper.get('.row').trigger('click')
    await wrapper.get('.avatar-field button').trigger('click')
    await flushPromises()
    const file = new File(['png'], 'Coach.png', { type: 'image/png' })
    const input = wrapper.get('input[type=file]')
    Object.defineProperty(input.element, 'files', { value: [file] })
    await input.trigger('change')
    await flushPromises()
    const upload = request.mock.calls.find(([, init]) => init?.method === 'POST')![1]!
    expect((upload.body as FormData).get('file')).toBe(file)
    expect(upload.headers).toBeUndefined()
    expect(wrapper.findAll('.tiles button')).toHaveLength(1)
    expect(wrapper.get('.tiles').text()).toContain('2 usages')
    expect(wrapper.get('.gallery').text()).not.toMatch(/public|privé|actif/i)
    expect(wrapper.get('.gallery .preview').text()).toContain('120 × 100')
    expect(wrapper.find('.gallery .delete').exists()).toBe(false)
    await wrapper.get('.gallery .preview button').trigger('click')
    expect(request.mock.calls.some(([, init]) => init?.method === 'PUT')).toBe(false)
    await wrapper.get('form').trigger('submit')
    const index = request.mock.calls.findIndex(([, init]) => init?.method === 'PUT')
    expect(body(index).definition.avatarId).toBe('shared')
    expect(body(index).definition).not.toHaveProperty('avatar')
  })

  it('releases private catalog and draft blobs and falls back on decode failure', async () => {
    const revoke = vi.fn()
    vi.stubGlobal('URL', class extends URL {
      static createObjectURL = () => 'blob:private'
      static revokeObjectURL = revoke
    })
    request.mockResolvedValueOnce(Response.json({ ...catalog, addons: [{ ...brain, definition: { ...brain.definition, avatarId: 'shared' } }] }))
    const wrapper = await setup()
    expect(request.mock.calls[2][0]).toBe('/admin/avatars/shared')
    expect(wrapper.get('.row img').attributes('src')).toBe('blob:private')
    await wrapper.get('.row').trigger('click')
    await flushPromises()
    expect(revoke).toHaveBeenCalledWith('blob:private')
    await wrapper.get('.portrait img').trigger('error')
    expect(wrapper.find('.portrait img').exists()).toBe(false)
    await wrapper.get('.avatar-field button:last-of-type').trigger('click')
    expect(revoke).toHaveBeenCalledTimes(2)
  })

  it.each([false, true])('preserves pending imports unless explicitly removed: %s', async remove => {
    request.mockResolvedValueOnce(Response.json({ ...catalog, addons: [{ ...brain, avatarImportPending: true }] }))
    const wrapper = await setup()
    await wrapper.get('.row').trigger('click')
    expect(wrapper.get('.avatar-field').text()).toContain('non importé')
    if (remove) await wrapper.get('.avatar-field button:last-of-type').trigger('click')
    await wrapper.get('form').trigger('submit')
    if (remove) expect(body().definition.avatarId).toBeNull()
    else expect(body().definition).not.toHaveProperty('avatarId')
  })

  it('confirms deletion only for free portraits and retains the draft on conflict', async () => {
    const wrapper = await setup()
    await wrapper.get('.row').trigger('click')
    await wrapper.get('[name=name]').setValue('Draft')
    request.mockResolvedValueOnce(Response.json({ avatars: [{ ...avatar, usageCount: 0, activeCount: 0 }] }))
    await wrapper.get('.avatar-field button').trigger('click')
    await flushPromises()
    await wrapper.get('.tiles button').trigger('click')
    await flushPromises()
    vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValue(true)
    const del = wrapper.get('.gallery .delete')
    await del.trigger('click')
    expect(request.mock.calls.some(([, init]) => init?.method === 'DELETE')).toBe(false)
    request.mockResolvedValueOnce(Response.json({}, { status: 409 }))
    await del.trigger('click')
    await flushPromises()
    expect(body(request.mock.calls.length - 1)).toEqual({ confirm: 'shared' })
    expect(wrapper.get('.gallery [role=alert]').text()).toContain('utilisé')
    expect(wrapper.get<HTMLInputElement>('[name=name]').element.value).toBe('Draft')
  })

  it('scopes each thumbnail to its validated theme without extra requests', async () => {
    request.mockResolvedValueOnce(Response.json(catalog)).mockResolvedValueOnce(Response.json({ themes: [
      neon, { ...light, active: false, definition: { tokens: { '--claire-accent': 'url(x)' }, variants: {} } },
    ] }))
    const wrapper = await setup()
    const thumbs = wrapper.findAll<HTMLElement>('.theme-thumb')
    expect(thumbs).toHaveLength(2)
    expect(thumbs[0].element.style.getPropertyValue('--claire-accent')).toBe('#abcdef')
    expect(thumbs[1].attributes('style')).toBeUndefined()
    expect(wrapper.get('.themes').attributes('style')).toBeUndefined()
    expect(request).toHaveBeenCalledTimes(2)
  })

  it('previews Markdown and saves source text and only the selected slug', async () => {
    const wrapper = await setup()
    await wrapper.get('.row').trigger('click')
    const theme = wrapper.get<HTMLSelectElement>('select[name=theme]')
    expect(theme.element.value).toBe('neon')
    await theme.setValue('light')
    expect(wrapper.find('[name=overrides], .theme-editor, .custom-theme').exists()).toBe(false)
    await wrapper.get('[name=instruction]').setValue('## Rôle')
    await wrapper.get('[name=welcome-0]').setValue('**Bonjour**')
    for (const button of wrapper.findAll('.markdown-field button')) await button.trigger('click')
    expect(wrapper.get('.preview h2').text()).toBe('Rôle')
    expect(wrapper.get('.preview strong').text()).toBe('Bonjour')
    await wrapper.get('form').trigger('submit')
    expect(body().definition).toMatchObject({
      instruction: '## Rôle', welcomes: ['**Bonjour**'], theme: 'light',
    })
  })

  it('defaults legacy assistants to agent and retains the edited type and version on conflict', async () => {
    const wrapper = await setup()
    expect(wrapper.get('.row').text()).toContain('Assistant polyvalent')
    await wrapper.get('.row').trigger('click')
    const type = wrapper.get<HTMLSelectElement>('[name=type]')
    expect(type.element.value).toBe('agent')
    await type.setValue('rag')
    expect(wrapper.get('[name=slug]').attributes('readonly')).toBeDefined()
    await wrapper.get('input[type=checkbox]').setValue(false)
    request.mockResolvedValueOnce(Response.json({ message: 'Version différente' }, { status: 409 }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(request.mock.calls[2][0]).toBe('/admin/addons/a%2Fb')
    expect(request.mock.calls[2][1]?.method).toBe('PUT')
    expect(body()).toEqual({ version: 3, active: false, definition: { ...brain.definition, type: 'rag' } })
    expect(type.element.value).toBe('rag')
    expect(wrapper.get('[role=alert]').text()).toContain('Version différente')
    expect(wrapper.get<HTMLInputElement>('input[type=checkbox]').element.checked).toBe(false)
    expect(wrapper.emitted('changed')).toBeUndefined()
  })

  it('creates a documentary assistant and reads its type back from the catalog', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Créer un assistant"]').trigger('click')
    expect(wrapper.get<HTMLSelectElement>('[name=type]').element.value).toBe('agent')
    await wrapper.get('[name=type]').setValue('rag')
    await wrapper.get('[name=name]').setValue('Guide')
    await wrapper.get('[name=slug]').setValue('guide')
    await wrapper.get('[name=instruction]').setValue('Aider')
    const guide = { family: 'brain', slug: 'guide', active: false, definition: { type: 'rag', name: 'Guide', instruction: 'Aider' } }
    request.mockResolvedValueOnce(Response.json({})).mockResolvedValueOnce(Response.json({ ...catalog, addons: [{ ...guide, id: '2', version: 1 }] }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(request.mock.calls[2][1]?.method).toBe('POST')
    expect(body()).toMatchObject(guide)
    expect(body().definition).not.toHaveProperty('theme')
    expect(wrapper.get('.row').text()).toContain('Assistant documentaire')
    await wrapper.get('.row').trigger('click')
    expect(wrapper.get<HTMLSelectElement>('[name=type]').element.value).toBe('rag')
  })

  it('highlights incomplete workflow templates as plain text and follows scrolling', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Créer un workflow"]').trigger('click')
    const field = wrapper.get<HTMLTextAreaElement>('[name=workflow]')
    const source = '{\n  "text" : "<img> {{PROMPT}}", "seed": {{SEED}}, "steps": 20,\n'
    await field.setValue(source)
    const mirror = wrapper.get('.workflow-editor pre')
    expect(mirror.element.textContent).toBe(source)
    expect(mirror.find('img').exists()).toBe(false)
    expect(mirror.get('.property').text()).toBe('"text"')
    expect(mirror.get('.number').text()).toBe('20')
    expect(mirror.findAll('.variable').map(item => item.text())).toEqual(['{{PROMPT}}', '{{SEED}}'])
    field.element.scrollTop = 42
    await field.trigger('scroll')
    expect(mirror.element.scrollTop).toBe(42)
  })

  it('formats workflow JSON without changing seeds, prompts or node links', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Créer un workflow"]').trigger('click')
    const field = wrapper.get<HTMLTextAreaElement>('[name=workflow]')
    const format = wrapper.get<HTMLButtonElement>('.graph-tools button')
    await field.setValue('{')
    expect(format.element.disabled).toBe(true)
    expect(wrapper.get('#workflow-error').text()).toContain('invalide')
    await field.setValue('{"7":{"seed":{{SEED}},"fixed":9007199254740993,"text":"a,  {{PROMPT}}","model":["4",0]}}')
    await format.trigger('click')
    expect(field.element.value).toBe(`{
  "7": {
    "seed": {{SEED}},
    "fixed": 9007199254740993,
    "text": "a,  {{PROMPT}}",
    "model": ["4", 0]
  }
}`)
    expect(format.element.disabled).toBe(true)
  })

  it('sends workflow templates verbatim and shows field errors before explicit retry', async () => {
    const wrapper = await setup()
    await wrapper.findAll('section .actions button')[1].trigger('click')
    const workflow = '{"seed":{{SEED}},"text":"{{PROMPT}}"}'
    await wrapper.get('[name=workflow]').setValue(workflow)
    await wrapper.get('[name=slug]').setValue('graph')
    await wrapper.get('[name=label]').setValue('Graph')
    request.mockResolvedValueOnce(Response.json({ message: 'Invalide', errors: { workflow: 'Graphe invalide' } }, { status: 422 }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('#workflow-error').text()).toBe('Graphe invalide')
    expect(request.mock.calls[2][1]?.method).toBe('POST')
    expect(body()).toEqual({ family: 'workflow', slug: 'graph', active: false, definition: { workflow, label: 'Graph' } })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.find('form').exists()).toBe(false)
  })

  it('stops writes when the local deadline passes', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
    const wrapper = await setup()
    await wrapper.get('.row').trigger('click')
    await vi.advanceTimersByTimeAsync(601000)
    expect(wrapper.get('a').attributes('href')).toBe(`${config.baseUrl}/auth/sso?reauth=1`)
    await wrapper.get('form').trigger('submit')
    expect(request).toHaveBeenCalledTimes(2)
  })

  it.each([{ adminSubject: 'bob' }, { admin: false, adminExpiresAt: null }])('discards drafts for changed authorization %o', changes => {
    sessionStorage.setItem(`claire-addon-draft:${config.baseUrl}`, JSON.stringify({ subject: 'alice', saved: Date.now(), draft: { family: 'brain', welcomes: [] } }))
    const wrapper = mount(AddonAdmin, { props: { config: { ...config, ...changes }, client: { request } } })
    expect(sessionStorage.length).toBe(0)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(request).not.toHaveBeenCalled()
  })

  it.each([{ theme: 'neon', customTheme: true, overrides: '{' }, { theme: '{"preset":"neon"}' }])('requires explicit legacy draft confirmation %o', async old => {
    const draft = { family: 'brain', ...brain.definition, ...old, slug: 'old' }
    sessionStorage.setItem(storageKey, JSON.stringify({ subject: 'alice', saved: Date.now(), draft }))
    const wrapper = await setup(true)
    expect(wrapper.get('[role=alert]').text()).toContain('obsolètes')
    expect(wrapper.get<HTMLSelectElement>('[name=theme]').element.value).toBe('neon')
    await wrapper.get('form').trigger('submit')
    expect(request).toHaveBeenCalledTimes(2)
    await wrapper.get('[role=alert] button').trigger('click')
    await wrapper.get('form').trigger('submit')
    expect(body().definition).toEqual({ ...brain.definition, type: 'agent' })
  })
})

describe('catalog cloning', () => {
  it.each([brain, workflow, neon])('clones $slug independently, cancels and creates via POST', async source => {
    const theme = 'usages' in source
    const slug = `${source.slug}-copie`
    const taken = { ...source, slug, id: 'existing' }
    request.mockResolvedValueOnce(Response.json(theme ? catalog : { ...catalog, addons: [...catalog.addons, taken] }))
      .mockResolvedValueOnce(Response.json(theme ? { themes: [...shared.themes, taken] } : shared))
    const wrapper = await setup()
    const clone = `[aria-label="Cloner ${source.slug}"]`
    await wrapper.get(clone).trigger('click')
    expect(wrapper.get<HTMLInputElement>('[name=slug]').element.value).toBe(`${slug}-2`)
    expect(wrapper.get<HTMLInputElement>('.switch input').element.checked).toBe(false)
    expect(wrapper.find('footer .danger').exists()).toBe(false)
    if (theme) {
      expect(wrapper.get('.info').text()).not.toContain('coach')
      await wrapper.get('.modes button:last-child').trigger('click')
      await wrapper.get('.theme-editor textarea').setValue(JSON.stringify(cyberpunk.definition))
    } else await wrapper.get(source.family === 'brain' ? '[name=welcome-0]' : '[name=workflow]').setValue('changed')
    await wrapper.get('footer .claire-btn--secondary').trigger('click')
    const discard = wrapper.get('dialog[aria-labelledby="discard-title"]')
    await discard.get('button[autofocus]').trigger('click')
    expect(wrapper.find('form').exists()).toBe(true)
    await wrapper.get('footer .claire-btn--secondary').trigger('click')
    await discard.get('.danger').trigger('click')
    expect(request).toHaveBeenCalledTimes(2)
    await wrapper.get(clone).trigger('click')
    const definition = !theme && source.family === 'brain' ? { ...source.definition, type: 'agent' } : source.definition
    const payload = { slug: `${slug}-2`, active: false, definition, ...(theme ? {} : { family: source.family }) }
    request.mockResolvedValueOnce(Response.json({ message: 'Slug pris' }, { status: 409 }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(body()).toEqual(payload)
    expect(wrapper.get('[role=alert]').text()).toContain('Slug pris')
    await wrapper.get('[name=slug]').setValue('independent')
    const created = { ...payload, slug: 'independent', id: 'fresh', version: 1 }
    request.mockResolvedValueOnce(Response.json(created))
      .mockResolvedValueOnce(Response.json(theme ? catalog : { ...catalog, addons: [...catalog.addons, created] }))
      .mockResolvedValueOnce(Response.json(theme ? { themes: [...shared.themes, { ...created, usages: [] }] } : shared))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(request.mock.calls[3][0]).toBe(theme ? '/admin/themes' : '/admin/addons')
    expect(request.mock.calls[3][1]?.method).toBe('POST')
    expect(body(3)).toStrictEqual({ ...payload, slug: 'independent' })
    expect(wrapper.find(clone).exists()).toBe(true)
    await wrapper.findAll('.entry').find(entry => entry.find('[aria-label="Cloner independent"]').exists())!.get('.row').trigger('click')
    await wrapper.get('form').trigger('submit')
    expect(request.mock.calls[6][0]).toBe(theme ? '/admin/themes/fresh' : '/admin/addons/fresh')
    expect(body(6)).toEqual({ version: 1, definition, active: false })
  })

  it('reserves suffix space and checks only the selected family', async () => {
    const slug = 'a'.repeat(64)
    const copy = `${slug.slice(0, 58)}-copie`
    request.mockResolvedValueOnce(Response.json({ ...catalog, addons: [{ ...brain, slug }, { ...workflow, slug: copy }] }))
    const wrapper = await setup()
    await wrapper.get(`[aria-label="Cloner ${slug}"]`).trigger('click')
    expect(wrapper.get<HTMLInputElement>('[name=slug]').element.value).toBe(copy)
  })
})

describe('shared theme administration', () => {
  it('distinguishes default, explicit and inactive usages, protecting removal but not editing', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Modifier cyberpunk"]').trigger('click')
    expect(wrapper.get('.info').text()).toContain('legacy · inactif · par défaut')
    expect(wrapper.get('.info').text()).toContain('agent · actif · choix explicite')
    expect(wrapper.get('.switch input').attributes('disabled')).toBeDefined()
    expect(wrapper.get('footer .danger').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[aria-label^="Cloner"]').exists()).toBe(false)
    await wrapper.get('.modes button:last-child').trigger('click')
    await wrapper.get('.theme-editor textarea').setValue(JSON.stringify(neon.definition))
    await wrapper.get('form').trigger('submit')
    expect(request.mock.calls[2][0]).toBe('/admin/themes/c')
    expect(body()).toEqual({ active: true, version: 6, definition: neon.definition })
  })

  it('creates from cyberpunk and refreshes the active selector', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Créer un thème"]').trigger('click')
    await wrapper.get('[name=slug]').setValue('new')
    await wrapper.get('.switch input').setValue(true)
    request.mockResolvedValueOnce(Response.json({})).mockResolvedValueOnce(Response.json({ ...catalog, themes: [...catalog.themes, 'new'] }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(body()).toStrictEqual({ slug: 'new', active: true, definition: cyberpunk.definition })
    await wrapper.get('.row').trigger('click')
    expect(wrapper.get('[name=theme]').text()).toContain('new')
  })

  it('requires exact deletion confirmation and reports concurrent usage', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Modifier light"]').trigger('click')
    await wrapper.get('footer .danger').trigger('click')
    await wrapper.get('[name=confirm]').setValue('Light')
    await wrapper.get('.delete-dialog form').trigger('submit')
    expect(request).toHaveBeenCalledTimes(2)
    await wrapper.get('[name=confirm]').setValue('light')
    request.mockResolvedValueOnce(Response.json({ message: 'Utilisé', usages: neon.usages }, { status: 409 }))
    await wrapper.get('.delete-dialog form').trigger('submit')
    await flushPromises()
    expect(request.mock.calls[2][1]?.method).toBe('DELETE')
    expect(body()).toStrictEqual({ confirm: 'light', version: 6 })
    expect(wrapper.get('.info').text()).toContain('coach')
    expect(wrapper.get('footer .danger').attributes('disabled')).toBeDefined()
  })

  it('preserves pending deactivation when a concurrent assignment prevents saving', async () => {
    const wrapper = await setup()
    await wrapper.get('[aria-label="Modifier light"]').trigger('click')
    await wrapper.get('.switch input').setValue(false)
    request.mockResolvedValueOnce(Response.json({ message: 'Utilisé', usages: neon.usages }, { status: 409 }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(body().active).toBe(false)
    expect(wrapper.get<HTMLInputElement>('.switch input').element.checked).toBe(false)
    expect(wrapper.get('footer .claire-btn--primary').attributes('disabled')).toBeDefined()
    await wrapper.get('.switch input').setValue(true)
    expect(wrapper.get('footer .claire-btn--primary').attributes('disabled')).toBeUndefined()
  })

  it('restores invalid JSON once, retains valid preview and original version, confirms conflict reload', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
    const wrapper = await setup()
    await wrapper.get('[aria-label="Modifier neon"]').trigger('click')
    await wrapper.get('.modes button:last-child').trigger('click')
    const raw = ' { "tokens": '
    await wrapper.get('.theme-editor textarea').setValue(JSON.stringify(cyberpunk.definition))
    await wrapper.get('.theme-editor textarea').setValue(raw)
    await vi.advanceTimersByTimeAsync(601000)
    wrapper.get('a').element.addEventListener('click', event => event.preventDefault())
    await wrapper.get('a').trigger('click')
    expect(sessionStorage.getItem(storageKey)).toBeTruthy()
    vi.useRealTimers()
    const saved = JSON.parse(sessionStorage.getItem(storageKey)!)
    saved.saved = Date.now()
    sessionStorage.setItem(storageKey, JSON.stringify(saved))
    request.mockResolvedValueOnce(Response.json(catalog)).mockResolvedValueOnce(Response.json({ themes: [{ ...neon, version: 7 }] }))
    const restored = await setup(true)
    expect(sessionStorage.length).toBe(0)
    expect(restored.getComponent(ThemeEditor).props('modelValue')).toMatchObject({ raw, mode: 'json', definition: cyberpunk.definition })
    await restored.get('form').trigger('submit')
    expect(request).toHaveBeenCalledTimes(4)
    const corrected = JSON.stringify(cyberpunk.definition)
    await restored.get('.theme-editor textarea').setValue(corrected)
    request.mockResolvedValueOnce(Response.json({ message: 'Version différente' }, { status: 409 }))
    await restored.get('form').trigger('submit')
    await flushPromises()
    expect(request.mock.calls[4][0]).toBe('/admin/themes/n%2Fe')
    expect(body(4)).toStrictEqual({ version: 6, active: true, definition: cyberpunk.definition })
    expect(restored.get('footer .claire-btn--primary').attributes('disabled')).toBeDefined()
    await restored.get('footer .claire-btn--secondary').trigger('click')
    const discard = restored.get('dialog[aria-labelledby="discard-title"]')
    expect(discard.get('.danger').text()).toBe('Abandonner et recharger')
    await discard.get('button[autofocus]').trigger('click')
    expect(restored.get<HTMLTextAreaElement>('.theme-editor textarea').element.value).toBe(corrected)
    expect(request).toHaveBeenCalledTimes(5)
    await restored.get('footer .claire-btn--secondary').trigger('click')
    await discard.get('.danger').trigger('click')
    await flushPromises()
    expect(restored.find('.catalog').exists()).toBe(true)
  })

  it.each(['expired', 'other identity', 'unsafe preview'])('rejects %s theme storage', async reason => {
    const definition = reason === 'unsafe preview' ? { tokens: { '--claire-accent': 'url(x)' }, variants: {} } : neon.definition
    const draft = { family: 'theme', active: true, slug: 'x', theme: { mode: 'json', raw: '{', definition } }
    sessionStorage.setItem(storageKey, JSON.stringify({ draft, subject: reason === 'other identity' ? 'bob' : 'alice',
      saved: Date.now() - (reason === 'expired' ? 1800000 : 0) }))
    const wrapper = await setup(true)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(sessionStorage.length).toBe(0)
    expect(request).not.toHaveBeenCalled()
  })
})
