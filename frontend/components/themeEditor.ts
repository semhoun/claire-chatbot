import contract from '../../config/themes/contract.json'
import foundations from '../styles/foundations.css?raw'

export type ThemeDefinition = { tokens: Record<string, string>, variants: Record<string, string> }
export type ThemeDraft = { definition: ThemeDefinition, mode: 'form' | 'json', raw: string, error: string }

const functions = new Set([
  'var', 'rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color', 'color-mix',
  'light-dark', 'calc', 'min', 'max', 'clamp', 'linear-gradient', 'radial-gradient', 'conic-gradient',
  'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient',
])

export function safeThemeValue(value: string): boolean {
  if (!value.trim() || [...value].length > 1024 || /[^\p{L}0-9 _#%.(),+*/'"-]|\/\*|\*\/|\.[a-z_]/iu.test(value)) return false
  let depth = 0
  for (const match of value.matchAll(/([\p{L}0-9_-]*)\(|\)/gu)) {
    if (match[0] === ')') {
      if (--depth < 0) return false
      continue
    }
    depth++
    const name = match[1].toLowerCase()
    if (!functions.has(name)) return false
    if (name === 'var') {
      const key = value.slice(match.index + match[0].length).match(/^ *(--[a-z0-9-]+) *[,)]/)
      if (!key || !contract.tokens.includes(key[1])) return false
    }
  }
  return depth === 0
}

function record(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

export function validateTheme(value: unknown): string {
  if (!record(value) || !record(value.tokens) || !record(value.variants) || Object.keys(value).length !== 2) {
    return 'La définition doit contenir uniquement les deux objets « tokens » et « variants ».'
  }
  for (const [key, css] of Object.entries(value.tokens)) {
    if (!contract.tokens.includes(key)) return `Variable inconnue : ${key}.`
    if (typeof css !== 'string' || !safeThemeValue(css)) return `${key} : valeur CSS non autorisée (1 à 1 024 caractères).`
  }
  for (const [key, variant] of Object.entries(value.variants)) {
    if (!Object.hasOwn(contract.variants, key) || typeof variant !== 'string'
      || !contract.variants[key as keyof typeof contract.variants].includes(variant)) return `Variante invalide : ${key}.`
  }
  return ''
}

// Keep var() references and gradients as written, not the host application's computed values.
export const defaults = Object.fromEntries([...foundations.matchAll(/^\s*(--claire-[\w-]+):\s*([^;]+);/gm)]
  .filter(([, key]) => contract.tokens.includes(key)).map(([, key, value]) => [key, value]))

const field = (name: string, label: string, kind: 'css' | 'color' | 'background' | 'image' = 'color') =>
  ({ key: `--claire-${name}`, label, kind })
const bg = (name: string, label: string) => field(name, label, 'background')
const css = (name: string, label: string) => field(name, label, 'css')

export const groups = [
  { id: 'general', title: 'Page et conversation', fields: [
    bg('body-background', 'Fond de page'), bg('surface-chat', 'Fond de la conversation'),
    field('accent', 'Accent'), field('accent-light', 'Accent clair'), field('text-primary', 'Texte principal'),
    field('text-secondary', 'Texte secondaire'), field('border', 'Bordure'), field('border-strong', 'Bordure marquée'),
    field('focus-ring', 'Contour de sélection'), css('color-scheme', 'Mode de couleur du navigateur'),
  ] },
  { id: 'header', title: 'En-tête', fields: [bg('header-bg', 'Fond de l’en-tête')] },
  { id: 'avatar', title: 'Avatar', fields: [field('avatar-border', 'Bordure'), css('avatar-shadow', 'Ombre')] },
  { id: 'sent', title: 'Messages envoyés', fields: [
    bg('bubble-sent-background', 'Fond'), field('bubble-sent-text', 'Texte'), field('bubble-sent-meta', 'Métadonnées'),
  ] },
  { id: 'received', title: 'Messages reçus', fields: [
    bg('bubble-received-background', 'Fond'), field('bubble-received-text', 'Texte'), field('bubble-received-meta', 'Métadonnées'),
  ] },
  { id: 'bubbles', title: 'Bulles de message', fields: [
    field('bubble-border', 'Bordure'), css('bubble-shadow', 'Ombre'), css('bubble-radius', 'Arrondi'),
  ] },
  { id: 'code', title: 'Blocs de code', fields: [bg('surface-code', 'Fond'), css('font-mono', 'Police à chasse fixe')] },
  { id: 'controls', title: 'Boutons', fields: [
    bg('control-background', 'Fond'), field('control-text', 'Texte'), bg('control-hover', 'Fond au survol'),
    bg('control-primary-background', 'Fond du bouton principal'), field('control-primary-text', 'Texte du bouton principal'),
    bg('control-send-background', 'Fond du bouton d’envoi'), field('control-send-text', 'Icône d’envoi'), css('control-shadow', 'Ombre'),
  ] },
  { id: 'composer', title: 'Saisie et champs', fields: [
    bg('input-bar-bg', 'Fond de la barre de saisie'), bg('field-background', 'Fond du champ'), field('placeholder', 'Texte indicatif'),
    field('field-border', 'Bordure'), bg('field-focus-background', 'Fond à la sélection'), css('field-focus-shadow', 'Ombre à la sélection'),
  ] },
  { id: 'panel', title: 'Options et fenêtres', fields: [
    bg('panel-background', 'Fond du panneau'), bg('overlay-drawer', 'Voile derrière le panneau'), bg('dialog-background', 'Fond de fenêtre'),
    bg('overlay-dialog', 'Voile derrière la fenêtre'), css('dialog-shadow', 'Ombre de fenêtre'), bg('tooltip-bg', 'Info-bulles'),
    bg('surface-muted', 'Fond discret'), bg('surface-hover', 'Fond au survol'), bg('surface-active', 'Fond actif'), field('telegram-link', 'Lien Telegram'),
  ] },
  { id: 'effects', title: 'Effets et arrondis', fields: [
    css('effect-glow', 'Lueur'), field('effect-satin', 'Image satinée', 'image'), css('shadow', 'Ombre'),
    css('elevation-low', 'Ombre légère'), css('elevation-raised', 'Ombre portée'), css('radius', 'Arrondi principal'),
    css('radius-sm', 'Petit arrondi'), css('radius-md', 'Arrondi moyen'), css('radius-lg', 'Grand arrondi'),
  ] },
  { id: 'typography', title: 'Polices', fields: [css('font', 'Texte'), css('font-heading', 'Titres')] },
  { id: 'feedback', title: 'Alertes et confirmations', fields: [
    field('danger', 'Danger'), field('danger-text', 'Texte d’alerte'), field('danger-background', 'Fond et halo d’alerte'),
    field('danger-border', 'Bordure d’alerte'), field('danger-on', 'Texte sur fond de danger'), field('success', 'Succès'),
    field('success-text', 'Texte de confirmation'), bg('success-background', 'Fond de confirmation'), field('success-border', 'Bordure de confirmation'),
  ] },
  { id: 'scrollbar', title: 'Barre de défilement', fields: [
    field('scrollbar-track', 'Piste'), field('scrollbar-thumb', 'Curseur'), bg('scrollbar-hover', 'Curseur au survol'),
  ] },
]
