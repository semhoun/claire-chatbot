// @vitest-environment jsdom
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, expect, it } from 'vitest'
import contract from '../../config/themes/contract.json'
import ThemeEditor from './ThemeEditor.vue'
import { defaults, groups, validateTheme, type ThemeDraft } from './themeEditor'

enableAutoUnmount(afterEach)
const sent = '--claire-bubble-sent-background'
const neon = 'linear-gradient(115deg, #32f4df, #65dcff 55%, #74baff)'
const accent = '--claire-accent'

async function setup(tokens: Record<string, string> = {}) {
  const definition = { tokens, variants: {} }
  const modelValue: ThemeDraft = { definition, mode: 'form', raw: JSON.stringify(definition), error: '' }
  const wrapper = mount(ThemeEditor, { attachTo: document.body, props: {
    slug: 'neon', modelValue, 'onUpdate:modelValue': (value: ThemeDraft) => { void wrapper.setProps({ modelValue: value }) },
  } })
  await nextTick()
  const shadow = wrapper.get('.theme-preview-frame').element.shadowRoot!
  const preview = (key: string) => shadow.querySelector<HTMLElement>('.claire-app')!.style.getPropertyValue(key)
  const token = (key: string) => wrapper.get(`[data-token="${key}"]`)
  const [form, json] = wrapper.findAll('.modes button')
  return { wrapper, shadow, preview, token, form, json, draft: () => wrapper.props('modelValue') }
}

it('covers every public variable exactly once with its original CSS default', () => {
  const keys = groups.flatMap(group => group.fields.map(field => field.key))
  expect(keys.sort()).toEqual([...contract.tokens].sort())
  expect(Object.keys(defaults).sort()).toEqual(keys)
  expect(validateTheme({ tokens: defaults, variants: { controls: 'outline', effects: 'glow' } })).toBe('')
})

it('rejects malformed, unknown and unsafe fields, including nested external loads', () => {
  for (const input of [null, {}, { tokens: {}, variants: [] }, { tokens: {}, variants: {}, slug: 'x' },
    { tokens: { bad: 'red' }, variants: {} }, { tokens: {}, variants: { controls: 'bad' } },
    { tokens: {}, variants: { constructor: 'none' } }]) expect(validateTheme(input)).not.toBe('')
  for (const value of [null, 1, '', '  ', 'a'.repeat(1025), 'red;display:none', '.class', '{}', 'url(a)',
    'u/**/rl(a)', 'u\\72l(a)', 'IMAGE-SET("a")', 'var(--host)', 'var(--claire-accent, URL(a))', 'rgb(']) {
    expect(validateTheme({ tokens: { [accent]: value }, variants: {} })).toContain(accent)
  }
})

it('synchronizes form, JSON and preview on input, retaining invalid text until correction or restore', async () => {
  const { wrapper, preview, token, form, json, draft } = await setup()
  const css = token(accent).get<HTMLInputElement>('input[type=text]')
  expect(css.element.value).toBe(defaults[accent])
  expect(draft().definition.tokens).toEqual({})
  await token(accent).get('input[type=color]').setValue('#112233')
  expect(css.element.value).toBe('#112233')
  await css.setValue('url(a)')
  expect(draft().error).toContain(accent)
  expect(preview(accent)).toBe('#112233')
  await css.setValue('#234567')
  await wrapper.get('select').setValue('soft')
  await json.trigger('click')
  const text = wrapper.get('textarea')
  expect(JSON.parse(text.element.value)).toEqual({ tokens: { [accent]: '#234567' }, variants: { controls: 'soft' } })
  for (const raw of ['{', '{"tokens":{"--claire-accent":"url(x)"},"variants":{}}']) {
    await text.setValue(raw)
    expect(draft().raw).toBe(raw)
    expect(form.attributes('disabled')).toBeDefined()
    expect(preview(accent)).toBe('#234567')
  }
  const raw = ' { "tokens": {"--claire-accent":"#ff6600"}, "variants":{} } '
  await text.setValue(raw)
  expect(draft().raw).toBe(raw)
  expect(preview(accent)).toBe('#ff6600')
  await text.setValue('')
  await wrapper.get('[role=alert] button').trigger('click')
  expect(JSON.parse(text.element.value)).toEqual(JSON.parse(raw))
  await form.trigger('click')
  expect(css.element.value).toBe('#ff6600')
  await token(accent).get('.token button').trigger('click')
  expect(draft().definition.tokens).toEqual({})
  expect(preview(accent)).toBe('')
  expect(token(accent).get<HTMLInputElement>('input[type=text]').element.value).toBe(defaults[accent])
})

it('preserves alternate gradient settings through tab switches and discards them on reset', async () => {
  const { token, form, json, draft, preview } = await setup({ [sent]: neon })
  const buttons = () => token(sent).findAll('button[aria-pressed]')
  await buttons()[0].trigger('click')
  await token(sent).get('input[type=color]').setValue('#123456')
  await json.trigger('click')
  await form.trigger('click')
  await buttons()[1].trigger('click')
  expect(preview(sent)).toBe(neon)
  await buttons()[0].trigger('click')
  expect(draft().definition.tokens[sent]).toBe('#123456')
  await token(sent).get('.token button').trigger('click')
  await buttons()[0].trigger('click')
  expect(draft().definition.tokens[sent]).not.toBe('#123456')
})

it('focuses Messages envoyés in Chat and Widget without modifying the draft', async () => {
  const { wrapper, shadow, json, preview } = await setup({ [sent]: neon })
  const details = wrapper.get<HTMLDetailsElement>('details[data-group=sent]')
  for (const label of ['Chat', 'Widget']) {
    await wrapper.findAll('.preview button').find(button => button.text() === label)!.trigger('click')
    expect(preview(sent)).toBe(neon)
    const bubble = shadow.querySelector<HTMLElement>('[data-group=sent]')!
    if (label === 'Chat') bubble.click()
    else bubble.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await nextTick()
    expect(details.element.open).toBe(true)
    expect(document.activeElement).toBe(details.get('summary').element)
    expect(wrapper.get<HTMLDetailsElement>('details[data-group=received]').element.open).toBe(false)
    details.element.open = false
  }
  expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  await json.trigger('click')
  expect(shadow.querySelector('[data-group=sent]')).toBeNull()
})
