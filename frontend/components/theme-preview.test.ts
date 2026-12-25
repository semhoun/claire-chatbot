// @vitest-environment jsdom
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ThemePreview from './ThemePreview.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

async function preview() {
  const definition = { tokens: { '--claire-accent': '#ab1234' }, variants: { effects: 'glow' } }
  const wrapper = mount(ThemePreview, { props: { definition, slug: 'neon', selectable: true, selected: 'sent' } })
  await nextTick()
  const shadow = wrapper.get('.theme-preview-frame').element.shadowRoot!
  const get = (selector: string) => shadow.querySelector<HTMLElement>(selector)!
  return { wrapper, get, shadow }
}

describe('theme preview', () => {
  it('updates and resets only the isolated application, without a session or send form', async () => {
    const fetch = vi.fn()
    vi.stubGlobal('fetch', fetch)
    const { wrapper, get, shadow } = await preview()
    const app = get('.claire-app')
    expect(app.dataset).toMatchObject({ theme: 'neon', themeEffects: 'glow', mode: 'normal' })
    expect(app.style.getPropertyValue('--claire-accent')).toBe('#ab1234')
    expect(wrapper.find('.claire-app').exists()).toBe(false)
    expect(shadow.querySelector('form, button:not([type=button])')).toBeNull()
    expect(get('code').textContent).toContain('Bonjour')
    await wrapper.setProps({ definition: { tokens: {}, variants: {} } })
    expect(app.style.getPropertyValue('--claire-accent')).toBe('')
    expect(app.dataset.themeEffects).toBeUndefined()
    expect(fetch).not.toHaveBeenCalled()
  })

  it.each(['normal', 'embed'])('maps clicks and keyboard input to the nearest group in %s', async mode => {
    const { wrapper, get, shadow } = await preview()
    if (mode === 'embed') await wrapper.get('button:last-child').trigger('click')
    expect(get('.claire-app').dataset.mode).toBe(mode)
    expect(get('[data-group=sent]').getAttribute('aria-pressed')).toBe('true')
    get('.claire-message--sent time').click()
    for (const key of ['Enter', ' ']) {
      const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, key })
      get('[data-group=received]').dispatchEvent(event)
      expect(event.defaultPrevented).toBe(true)
    }
    get('[aria-label=Options]').click()
    await nextTick()
    get('[data-group=panel]').click()
    expect(wrapper.emitted('select')).toEqual([['sent'], ['received'], ['received'], ['panel']])
    await wrapper.setProps({ selectable: false })
    expect(shadow.querySelector('[data-group]')).toBeNull()
    get('.claire-message--sent time').click()
    await wrapper.get('button:last-child').trigger('click')
    get('[aria-label=Réduire]').click()
    await nextTick()
    expect(get('.claire-embed').classList.contains('is-collapsed')).toBe(true)
    get('[aria-label=Agrandir]').click()
    await nextTick()
    expect(get('.claire-embed').classList.contains('is-collapsed')).toBe(false)
    expect(wrapper.emitted('select')).toHaveLength(4)
  })
})
