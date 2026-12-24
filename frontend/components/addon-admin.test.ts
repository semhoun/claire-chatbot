// @vitest-environment jsdom
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AddonAdmin from './AddonAdmin.vue'
import type { ClaireBootstrap } from '../types'

const config = {
  mode: 'normal', baseUrl: 'https://claire.test', admin: true, adminSubject: 'alice',
  adminExpiresAt: Math.floor(Date.now() / 1000) + 600,
} as ClaireBootstrap
const brain = { id: 'a/b', version: 3, family: 'brain', slug: 'coach', active: true,
  definition: { name: 'Coach', description: '', avatar: '', theme: { preset: 'neon' }, welcomes: ['Hi\nthere'], instruction: 'Help' } }
const catalog = { addons: [brain], themes: ['light', 'neon'] }
const request = vi.fn(async (_path: string, _init?: RequestInit) => Response.json(catalog))
enableAutoUnmount(afterEach)
afterEach(() => {
  request.mockClear()
  sessionStorage.clear()
  vi.useRealTimers()
})

async function setup() {
  const wrapper = mount(AddonAdmin, { attachTo: document.body, props: { config, client: { request } } })
  wrapper.get<HTMLDialogElement>('dialog').element.showModal = vi.fn()
  wrapper.vm.open()
  await flushPromises()
  return wrapper
}

describe('instance addon editor', () => {
  it('previews Markdown and saves source text and theme overrides', async () => {
    const wrapper = await setup()
    await wrapper.get('.row').trigger('click')
    const theme = wrapper.get<HTMLSelectElement>('select[name=theme]')
    expect(theme.element.value).toBe('neon')
    await theme.setValue('light')
    await wrapper.get('[name=overrides]').setValue('{"variants":{"effects":"none"}}')
    await wrapper.get('[name=instruction]').setValue('## Rôle')
    await wrapper.get('[name=welcome-0]').setValue('**Bonjour**')
    for (const button of wrapper.findAll('.markdown-field button')) await button.trigger('click')
    expect(wrapper.get('.preview h2').text()).toBe('Rôle')
    expect(wrapper.get('.preview strong').text()).toBe('Bonjour')
    await wrapper.get('form').trigger('submit')
    expect(JSON.parse(String(request.mock.calls[1][1]?.body)).definition).toMatchObject({
      instruction: '## Rôle', welcomes: ['**Bonjour**'], theme: { preset: 'light', variants: { effects: 'none' } },
    })
  })

  it('defaults legacy assistants to agent and retains the edited type and version on conflict', async () => {
    const wrapper = await setup()
    expect(wrapper.findAll('.row')).toHaveLength(1)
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
    expect(request.mock.calls[1][0]).toBe('/admin/addons/a%2Fb')
    expect(request.mock.calls[1][1]?.method).toBe('PUT')
    expect(JSON.parse(String(request.mock.calls[1][1]?.body))).toEqual({ version: 3, active: false, definition: { ...brain.definition, type: 'rag' } })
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
    request.mockResolvedValueOnce(Response.json({})).mockResolvedValueOnce(Response.json({ addons: [{ ...guide, id: '2', version: 1 }] }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(request.mock.calls[1][1]?.method).toBe('POST')
    expect(JSON.parse(String(request.mock.calls[1][1]?.body))).toMatchObject(guide)
    expect(wrapper.get('.row').text()).toContain('Assistant documentaire')
    await wrapper.get('.row').trigger('click')
    expect(wrapper.get<HTMLSelectElement>('[name=type]').element.value).toBe('rag')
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
    expect(wrapper.get('[name=workflow] + small').text()).toBe('Graphe invalide')
    expect(request.mock.calls[1][1]?.method).toBe('POST')
    expect(JSON.parse(String(request.mock.calls[1][1]?.body))).toEqual({ family: 'workflow', slug: 'graph', active: false, definition: { workflow, label: 'Graph' } })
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
    expect(request).toHaveBeenCalledTimes(1)
  })

  it.each([{ adminSubject: 'bob' }, { admin: false, adminExpiresAt: null }])('discards drafts for changed authorization %o', changes => {
    sessionStorage.setItem(`claire-addon-draft:${config.baseUrl}`, JSON.stringify({ subject: 'alice', saved: Date.now(), draft: { family: 'brain', welcomes: [] } }))
    const wrapper = mount(AddonAdmin, { props: { config: { ...config, ...changes }, client: { request } } })
    expect(sessionStorage.length).toBe(0)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(request).not.toHaveBeenCalled()
  })
})
