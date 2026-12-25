// @vitest-environment jsdom
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ThemeValue from './ThemeValue.vue'
import { parseGradient } from './themePaint'

enableAutoUnmount(afterEach)
const neon = 'linear-gradient(115deg, #32f4df, #65dcff 55%, #74baff)'
const mix = 'color-mix(in srgb, var(--claire-accent-light) 9%, transparent)'

function editor(modelValue: string, gradient = true, color = true) {
  const wrapper = mount(ThemeValue, { attachTo: document.body, props: {
    modelValue, gradient, color, accent: '#ff3cac',
    'onUpdate:modelValue': (value: string) => { void wrapper.setProps({ modelValue: value }) },
  } })
  const css = wrapper.get<HTMLInputElement>('input[type=text]')
  const button = (text: string) => wrapper.findAll('button').find(b => b.text() === text)!
  return { wrapper, css, button, stops: () => wrapper.findAll('[role=slider]') }
}

describe('ThemeValue', () => {
  it('keeps free-form fields text-only and emits incomplete input verbatim', async () => {
    const { wrapper, css } = editor('0 0 2px #fff', false, false)
    expect(wrapper.findAll('input,button')).toHaveLength(1)
    await css.setValue(' 0 0 3px rgba(')
    expect(wrapper.emitted('update:modelValue')).toEqual([[' 0 0 3px rgba(']])
  })

  it('syncs CSS, picker and opacity on input without offering gradients on a color', async () => {
    const { wrapper, css } = editor('#abc', false)
    expect(wrapper.find('button').exists()).toBe(false)
    const picker = wrapper.get<HTMLInputElement>('input[type=color]')
    const alpha = wrapper.get<HTMLInputElement>('[aria-label="Opacité"]')
    expect(picker.element.value).toBe('#aabbcc')
    await css.setValue('rgb(32 64 128 / 25%)')
    expect(alpha.element.value).toBe('25')
    expect(picker.element.value).toBe('#204080')
    picker.element.value = '#ff00aa'
    await picker.trigger('input')
    expect(css.element.value).toBe('rgba(255, 0, 170, 0.25)')
    await alpha.setValue('100')
    expect(css.element.value).toBe('#ff00aa')
  })

  it('seeds with the accent once and keeps both exact drafts', async () => {
    const { css, button } = editor('var(--claire-text-primary)')
    await button('Dégradé').trigger('click')
    expect(css.element.value).toBe('linear-gradient(135deg, var(--claire-text-primary), #ff3cac)')
    await css.setValue(neon)
    await button('Couleur unie').trigger('click')
    expect(css.element.value).toBe('var(--claire-text-primary)')
    await css.setValue('#abc8')
    await button('Dégradé').trigger('click')
    expect(css.element.value).toBe(neon)
    await button('Couleur unie').trigger('click')
    expect(css.element.value).toBe('#abc8')
    await css.setValue(neon)
    await button('Couleur unie').trigger('click')
    expect(css.element.value).toBe('#abc8')
  })

  it('edits neon, adds and removes a point, then reopens the emitted CSS', async () => {
    const { wrapper, stops, css, button } = editor(neon)
    await stops()[1].trigger('click')
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
    await wrapper.get('input[type=color]').setValue('#112233')
    await wrapper.get('[aria-label="Opacité"]').setValue('45')
    await button('Ajouter un point').trigger('click')
    expect(stops()).toHaveLength(4)
    await button('Retirer le point').trigger('click')
    await wrapper.get('[aria-label="Angle"]').setValue('90')
    await wrapper.get('[aria-label="Angle en degrés"]').setValue('78')
    expect(css.element.value).toBe('linear-gradient(78deg, #32f4df 0%, rgba(17, 34, 51, 0.45) 55%, #74baff 100%)')
    const reopened = editor(css.element.value)
    expect(reopened.stops().map(s => s.attributes('aria-valuenow'))).toEqual(['0', '55', '100'])
    await reopened.stops()[1].trigger('keydown', { key: 'Delete' })
    expect(reopened.button('Retirer le point').attributes('disabled')).toBeDefined()
  })

  it('distributes implicit stops between anchors and preserves nested expressions', async () => {
    const gradient = parseGradient(`linear-gradient(#fff, ${mix}, transparent 60%, blue, red)`)
    expect(gradient?.stops.map(s => s.position)).toEqual([0, 30, 60, 80, 100])
    const { css, wrapper, stops } = editor(`linear-gradient(115deg, transparent, ${mix} 48%, transparent 75%)`, true, false)
    expect(wrapper.find('[aria-pressed]').exists()).toBe(false)
    await stops()[1].trigger('keydown', { key: 'ArrowRight' })
    expect(css.element.value).toBe(`linear-gradient(115deg, transparent 0%, ${mix} 49%, transparent 75%)`)
    await wrapper.get('[aria-label="Angle"]').setValue('220')
    expect(css.element.value).toContain(`${mix} 49%`)
    await wrapper.get('input[type=color]').setValue('#123456')
    expect(css.element.value).toBe('linear-gradient(220deg, transparent 0%, #123456 49%, transparent 75%)')
  })

  it.each(['mouse', 'touch'])('supports click insertion and captured %s drag across stops', async pointerType => {
    const { wrapper, stops, css } = editor(neon)
    const bar = wrapper.get('.bar')
    vi.spyOn(bar.element, 'getBoundingClientRect').mockReturnValue(new DOMRect(10, 0, 200, 30))
    await bar.trigger('click', { clientX: 60 })
    expect(stops()[1].attributes('aria-valuenow')).toBe('25')
    const pointer = { pointerType, pointerId: 7 }
    const capture = vi.spyOn(stops()[1].element, 'setPointerCapture').mockImplementation(() => {})
    await stops()[1].trigger('pointerdown', pointer)
    expect(capture).toHaveBeenCalledWith(7)
    await bar.trigger('pointermove', { ...pointer, clientX: 170 })
    await bar.trigger('pointercancel', pointer)
    await bar.trigger('pointermove', { ...pointer, clientX: 40 })
    expect(css.element.value).toContain('#65dcff 55%, #ff3cac 80%')
    await stops()[2].trigger('keydown', { key: 'Home' })
    expect(css.element.value).toContain('#ff3cac 0%')
    expect(document.activeElement).toBe(stops()[1].element)
  })

  it.each(['radial-gradient(red, blue)', 'linear-gradient(red 10px, blue)', 'linear-gradient(red, url(x))'])
    ('keeps unrepresentable or unsafe values out of the bar: %s', value => {
      const { wrapper, css } = editor(value)
      expect(wrapper.find('.bar').exists()).toBe(false)
      expect(css.element.value).toBe(value)
      expect(wrapper.emitted('update:modelValue')).toBeUndefined()
    })
})
