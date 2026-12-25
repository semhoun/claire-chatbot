<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import type { SessionClient } from '../services/session-client'
import { assistantTypes, type AssistantType, type ClaireBootstrap } from '../types'
import ClaireIcon from './ClaireIcon.vue'
import MarkdownField from './MarkdownField.vue'
import ThemeEditor from './ThemeEditor.vue'
import { validateTheme, type ThemeDefinition, type ThemeDraft } from './themeEditor'

type Family = 'brain' | 'workflow'
interface Metadata {
  id: string
  version: number
  slug: string
  active: boolean
}
interface Addon extends Metadata {
  family: Family
  definition: {
    type?: AssistantType
    name?: string; description?: string; avatar?: string; theme?: string
    welcomes?: string[]; instruction?: string; label?: string; workflow?: string
  }
}
interface Theme extends Metadata {
  definition: ThemeDefinition
  usages: { slug: string; active: boolean; default: boolean }[]
}
interface Catalog { addons: Addon[]; themes: string[]; shared: Theme[] }
type Draft = ReturnType<typeof editor> | (Partial<Pick<Metadata, 'id' | 'version'>> & {
  family: 'theme'; slug: string; active: boolean; theme: ThemeDraft
})

const props = defineProps<{ config: ClaireBootstrap; client: Pick<SessionClient, 'request'> }>()
const emit = defineEmits<{ changed: [] }>()
const families = { brain: 'Assistants', workflow: 'Workflows ComfyUI' }
const titles = { brain: 'Assistant', workflow: 'Workflow ComfyUI', theme: 'Thème partagé' }
const createTitles = { brain: 'Nouvel assistant', workflow: 'Nouveau workflow', theme: 'Nouveau thème' }
const deleteTitles = { brain: 'Supprimer cet assistant ?', workflow: 'Supprimer ce workflow ?', theme: 'Supprimer ce thème ?' }
const dialog = ref<HTMLDialogElement>()
const deleteDialog = ref<HTMLDialogElement>()
const discardDialog = ref<HTMLDialogElement>()
const avatarDialog = ref<HTMLDialogElement>()
const enlargedAvatar = ref('')
const closeAfterDiscard = ref(false)
const catalog = ref<Catalog>()
const draft = ref<Draft>()
const conflict = ref(false)
const currentTheme = computed(() => catalog.value?.shared.find(item => item.id === draft.value?.id))
const protectedTheme = computed(() => draft.value?.family === 'theme' && !!draft.value.id &&
  (!currentTheme.value || draft.value.slug === 'cyberpunk' || currentTheme.value.usages.length > 0))
const blocked = computed(() => {
  const d = draft.value
  if (!d || conflict.value || expired.value || busy.value || !catalog.value) return true
  if (d.family === 'theme') return !!d.theme.error || (protectedTheme.value && !d.active && !!currentTheme.value)
  return d.family === 'brain' && (d.confirmTheme || (!!d.theme && !catalog.value.themes.includes(d.theme)))
})
let initial = ''
const confirmation = ref('')
const busy = ref(false)
const notice = ref('')
const failure = ref('')
const errors = ref<Record<string, string>>({})
const deadline = (props.config.adminExpiresAt ?? 0) * 1000
const expired = ref(props.config.admin !== true || Date.now() >= deadline)
const storageKey = `claire-addon-draft:${props.config.baseUrl}`
const subject = props.config.adminSubject
let timer: number | undefined

const workflowMirror = ref<HTMLElement>()
function syncWorkflowScroll(event: Event) {
  const field = event.target as HTMLTextAreaElement
  if (workflowMirror.value) workflowMirror.value.scrollTop = field.scrollTop
}

const workflowTokens = computed(() => {
  const d = draft.value
  if (d?.family !== 'workflow') return []
  return d.workflow.match(/"(?:\\.|[^"\\])*"|\{\{SEED\}\}|[^\s"{}\[\],:]+|\s+|\S/g) ?? []
})

const highlightedWorkflow = computed(() => {
  const tokens = workflowTokens.value
  return tokens.flatMap((text, i) => {
    const next = tokens[i + 1]?.trim() || tokens[i + 2]
    const kind = text.startsWith('"') ? (next === ':' ? 'property' : 'string')
      : /^-?\d/.test(text) ? 'number' : /^(true|false|null)$/.test(text) ? 'literal' : 'punctuation'
    if (!text.includes('{{')) return [{ text, kind }]
    return text.split(/(\{\{(?:PROMPT|SEED)\}\})/).map((part, index) => ({
      text: part, kind: index % 2 ? 'variable' : kind,
    }))
  })
})

const formattedWorkflow = computed(() => {
  const d = draft.value
  if (d?.family !== 'workflow' || !d.workflow.trim()) return ''
  try {
    JSON.parse(d.workflow.replaceAll('{{SEED}}', '0'))
  } catch {
    return null
  }

  // Only change whitespace: preserve large seeds, key order and template strings verbatim.
  const tokens = workflowTokens.value.filter(token => token.trim())
  let depth = 0
  const newline = () => '\n' + '  '.repeat(Math.min(depth, 64))
  return tokens.map((token, i) => {
    if (token === '{') {
      depth++
      return tokens[i + 1] === '}' ? '{' : '{' + newline()
    }
    if (token === '}') {
      depth--
      return tokens[i - 1] === '{' ? '}' : newline() + '}'
    }
    if (token === ':') return ': '
    if (token === ',') return ',' + (tokens[i - 1] === '}' || tokens[i + 2] === ':' ? newline() : ' ')
    return token
  }).join('')
})

function editor(family: Family, addon?: Addon) {
  const d = addon?.definition
  return {
    family, id: addon?.id, version: addon?.version, slug: addon?.slug ?? '', active: addon?.active ?? false,
    type: d?.type ?? 'agent', name: d?.name ?? '', description: d?.description ?? '', avatar: d?.avatar ?? '',
    theme: d?.theme ?? '', confirmTheme: false,
    welcomes: [...(d?.welcomes ?? [])], instruction: d?.instruction ?? '',
    label: d?.label ?? '', workflow: d?.workflow ?? '',
  }
}

function reset() {
  conflict.value = false
  errors.value = {}
  failure.value = notice.value = ''
}

function copySlug(slug: string, siblings: Metadata[]) {
  const taken = new Set(siblings.map(item => item.slug))
  for (let i = 1; ; i++) {
    const suffix = i === 1 ? '-copie' : `-copie-${i}`
    const candidate = slug.slice(0, 64 - suffix.length) + suffix
    if (!taken.has(candidate)) return candidate
  }
}

function editTheme(item?: Theme, clone = false) {
  const themes = catalog.value!.shared
  const source = item ?? themes.find(t => t.slug === 'cyberpunk')
  if (!source || validateTheme(source.definition)) {
    failure.value = 'Définition du thème indisponible ou invalide.'
    return
  }
  const raw = JSON.stringify(source.definition, null, 2)
  edit({
    family: 'theme', slug: item?.slug ?? '', active: item?.active ?? false, id: item?.id, version: item?.version,
    theme: { mode: 'form', raw, error: '', definition: JSON.parse(raw) },
  }, clone)
}

function edit(value: Draft, clone = false) {
  reset()
  confirmation.value = ''
  if (clone) {
    const { shared, addons } = catalog.value!
    value.slug = copySlug(value.slug, value.family === 'theme' ? shared : addons.filter(a => a.family === value.family))
    value.id = value.version = undefined
    value.active = false
  }
  initial = JSON.stringify(value)
  draft.value = value
  void nextTick(() => {
    if (!dialog.value) return
    dialog.value.scrollTop = 0
    dialog.value.querySelector<HTMLInputElement>('.identity input:not([readonly]):not(:disabled), .identity input[name=slug]')?.focus({ preventScroll: true })
  })
}

function open() {
  dialog.value?.showModal()
  if (!busy.value) void refresh()
}
defineExpose({ open })

function leave(close = false) {
  if (busy.value) return
  if (draft.value && (conflict.value || initial !== JSON.stringify(draft.value))) {
    closeAfterDiscard.value = close
    discardDialog.value?.showModal()
    return
  }
  finishLeaving(close)
}

function finishLeaving(close: boolean) {
  discardDialog.value?.close()
  if (!close && conflict.value) { void refresh(true); return }
  draft.value = undefined
  reset()
  if (dialog.value) dialog.value.scrollTop = 0
  if (close) dialog.value?.close()
  else if (!catalog.value) void refresh()
}

function expire() {
  if (discardDialog.value?.open) discardDialog.value.close()
  if (deleteDialog.value?.open) deleteDialog.value.close()
  expired.value = true
  catalog.value = undefined
  confirmation.value = ''
  if (dialog.value) dialog.value.scrollTop = 0
}

function reauthorize(event: MouseEvent) {
  try {
    if (!subject && draft.value) throw new Error()
    sessionStorage.setItem(storageKey, JSON.stringify({ subject, draft: draft.value, saved: Date.now() }))
  } catch {
    if (draft.value) {
      event.preventDefault()
      failure.value = 'Impossible de conserver le brouillon dans cet onglet. Copiez vos modifications avant de quitter le formulaire.'
    }
  }
}

function restore(value: Draft & { customTheme?: boolean; overrides?: string }): Draft | undefined {
  if (value.family === 'theme') {
    const { theme, slug, active, id, version } = value
    if (!theme || !['form', 'json'].includes(theme.mode) || typeof theme.raw !== 'string' ||
        typeof slug !== 'string' || typeof active !== 'boolean' || validateTheme(theme.definition) ||
        (id !== undefined && (!id || typeof id !== 'string' || !Number.isInteger(version)))) return
    try {
      const parsed = JSON.parse(theme.raw)
      theme.error = validateTheme(parsed)
      if (!theme.error) theme.definition = parsed
    } catch { theme.error = 'JSON invalide.' }
    return { family: 'theme', theme, slug, active, id, version }
  }
  if (!['brain', 'workflow'].includes(value.family) || !Array.isArray(value.welcomes)) return
  const { customTheme, overrides, ...fields } = value
  const restored = { ...editor(value.family), ...fields }
  if (value.family === 'brain') {
    let theme: unknown = restored.theme
    if (typeof theme === 'string' && theme.trim().startsWith('{')) {
      try { theme = JSON.parse(theme) } catch { theme = null }
    }
    if (customTheme || overrides?.trim() || typeof theme !== 'string') {
      restored.confirmTheme = true
      if (theme && typeof theme === 'object' && 'preset' in theme) theme = theme.preset
      restored.theme = typeof theme === 'string' ? theme : ''
    }
  }
  return restored
}

onMounted(() => {
  if (!expired.value) timer = window.setTimeout(expire, deadline - Date.now())
  try {
    const raw = sessionStorage.getItem(storageKey)
    if (!raw) return
    sessionStorage.removeItem(storageKey)
    const saved = JSON.parse(raw)
    const age = Date.now() - saved?.saved
    if (expired.value || !subject || saved?.subject !== subject || !(age >= 0 && age < 1800000)) return
    if (saved.draft) {
      draft.value = restore(saved.draft)
      if (!draft.value) return
      notice.value = 'Brouillon restauré. Vérifiez vos modifications avant de les enregistrer.'
    }
    open()
  } catch { /* Storage may be unavailable, or contain an obsolete draft. */ }
})
onBeforeUnmount(() => window.clearTimeout(timer))

async function request(resource: 'themes' | 'addons', method = 'GET', id?: string, body?: object) {
  if (expired.value || Date.now() >= deadline) { expire(); return }
  busy.value = true
  try {
    const response = await props.client.request(`/admin/${resource}${id ? `/${encodeURIComponent(id)}` : ''}`, {
      method, cache: 'no-store', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    })
    if ([401, 403].includes(response.status)) { expire(); return }
    if (response.ok) return method === 'GET' ? await response.json() : true
    const result = await response.json()
    failure.value = result.message || `Erreur ${response.status}`
    errors.value = result.errors ?? {}
    if (id && response.status === 409) {
      if (resource === 'themes' && currentTheme.value && result.usages?.length) {
        currentTheme.value.usages = result.usages
      } else conflict.value = true
    }
  } catch {
    failure.value = method === 'GET' ? 'Chargement impossible.' : 'Résultat inconnu. Vérifiez la liste avant de réessayer.'
  } finally {
    busy.value = false
    if (failure.value) void nextTick(() => dialog.value?.querySelector<HTMLElement>('[role="alert"]')?.focus())
  }
}

async function refresh(discard = false) {
  failure.value = ''
  catalog.value = undefined
  const addons = await request('addons')
  if (!addons) return
  const themes = await request('themes')
  if (!themes || expired.value) return
  catalog.value = { addons: addons.addons, themes: addons.themes, shared: themes.themes }
  if (discard) {
    reset()
    draft.value = undefined
  }
  if (dialog.value) dialog.value.scrollTop = 0
}

async function submit(remove = false) {
  const d = draft.value
  if (!d || busy.value || expired.value || conflict.value || !catalog.value) return
  if (!remove && blocked.value) return
  reset()
  const { family, slug, active, id, version } = d
  let body: object
  if (remove) {
    if (!id || protectedTheme.value || confirmation.value !== slug) return
    deleteDialog.value?.close()
    body = { version, confirm: slug }
  } else {
    let definition: object
    if (d.family === 'theme') {
      definition = d.theme.definition
      failure.value = validateTheme(definition)
      if (failure.value) return
    } else {
      const { type, name, description, avatar, welcomes, instruction, theme, label, workflow } = d
      definition = family === 'brain'
        ? { type, name, description, avatar, welcomes, instruction, theme: theme || undefined }
        : { label, workflow }
    }
    body = id ? { version, active, definition } : { family: family === 'theme' ? undefined : family, slug, active, definition }
  }
  if (await request(family === 'theme' ? 'themes' : 'addons', remove ? 'DELETE' : id ? 'PUT' : 'POST', id, body)) {
    emit('changed')
    draft.value = undefined
    await refresh()
    notice.value = `${slug} : ${remove ? 'suppression effectuée' : 'modifications enregistrées'}.`
  }
}
</script>

<template>
  <dialog v-if="config.admin === true || config.adminExpiresAt" ref="dialog" class="addon-admin" :class="{ wide: draft?.family === 'theme' }" aria-labelledby="addon-title" @keydown.stop @cancel.self.prevent="leave(true)">
    <header>
      <div>
        <p class="context">{{ draft ? titles[draft.family] : 'Administration' }}</p>
        <h2 id="addon-title">{{ !draft ? 'Addons de l’instance' : draft.id ? draft.slug : createTitles[draft.family] }}</h2>
      </div>
      <button class="icon" aria-label="Fermer l’administration" :disabled="busy" @click="leave(true)"><ClaireIcon name="close" /></button>
    </header>
    <div v-if="expired" role="alert">
      Accès administrateur expiré. <a :href="`${config.baseUrl}/auth/sso?reauth=1`" @click="reauthorize">Se reconnecter via SSO</a>
      <p v-if="draft">Le brouillon sera conservé dans cet onglet pendant 30 minutes.</p>
    </div>
    <div v-if="failure" role="alert" tabindex="-1">{{ failure }}
      <p v-for="(error, field) in errors" :key="field">{{ field }} : {{ error }}</p>
      <p v-if="conflict">Copiez vos modifications avant de recharger la liste. Votre brouillon ne sera pas enregistré.</p>
      <button v-if="!catalog && draft && !conflict && !expired" class="add" @click="refresh()">Réessayer</button>
    </div>
    <p v-if="notice || busy" role="status">{{ busy ? 'Opération en cours…' : notice }}</p>
    <form v-if="draft" @submit.prevent="submit()">
      <fieldset :disabled="busy" :class="draft.family">
        <section class="identity">
          <h3 v-if="draft.family === 'brain'">Profil</h3>
          <label v-if="draft.family === 'brain'">Nom <input v-model="draft.name" name="name" required><small>{{ errors.name }}</small></label>
          <label v-else-if="draft.family === 'workflow'">Libellé <input v-model="draft.label" name="label" required><small>{{ errors.label }}</small></label>
          <label>Slug <span>{{ draft.id ? 'Non modifiable' : 'Identifiant unique' }}</span>
            <input v-model="draft.slug" name="slug" :readonly="!!draft.id" :placeholder="draft.family === 'brain' ? 'mon-assistant' : draft.family === 'theme' ? 'mon-theme' : 'mon-workflow'" autocapitalize="none" required>
            <small>{{ errors.slug }}</small>
          </label>
          <template v-if="draft.family === 'brain'">
            <label>Description <textarea v-model="draft.description" name="description" rows="3" /><small>{{ errors.description }}</small></label>
            <div class="avatar-field">
              <span class="portrait">
                <img v-if="draft.avatar && /^(https?:\/\/|data:image\/)/i.test(draft.avatar)" :key="draft.avatar"
                  :src="draft.avatar" alt="Aperçu de l’avatar" referrerpolicy="no-referrer"
                  @error="($event.target as HTMLImageElement).hidden = true">
                <b aria-hidden="true">{{ (draft.name || draft.slug).slice(0, 1) }}</b>
                <button type="button" aria-label="Agrandir l’avatar" aria-haspopup="dialog"
                  @click="enlargedAvatar = draft.avatar; avatarDialog?.showModal()" />
              </span>
              <label>Avatar <span>URL ou image en base64</span><input v-model="draft.avatar" name="avatar" placeholder="https://…"><small>{{ errors.avatar }}</small></label>
            </div>
            <div>
              <label>Thème
                <select v-model="draft.theme" name="theme">
                  <option value="">Par défaut</option>
                  <option v-if="draft.theme && !catalog?.themes?.includes(draft.theme)" :value="draft.theme" disabled>{{ draft.theme }} (indisponible)</option>
                  <option v-for="preset in catalog?.themes" :key="preset" :value="preset">{{ preset }}</option>
                </select>
              </label>
              <div v-if="draft.confirmTheme" role="alert" class="info">
                Les réglages personnalisés de cet ancien brouillon sont obsolètes et ne seront pas enregistrés.
                <button type="button" class="add" @click="draft.confirmTheme = false">Confirmer le thème choisi</button>
              </div>
              <small>{{ errors.theme }}</small>
            </div>
          </template>
          <label class="switch"><input v-model="draft.active" type="checkbox" :disabled="protectedTheme && draft.active"> Actif pour toute l’instance</label>
        </section>
        <template v-if="draft.family === 'theme'">
          <div class="info">
            <p v-if="!draft.id">Aucun assistant affecté. Activez le thème pour le proposer dans la liste des assistants.</p>
            <template v-else-if="currentTheme">
              <p v-if="!currentTheme.usages.length">Aucun assistant affecté.</p>
              <template v-else>
                <strong>Assistants concernés au prochain chargement</strong>
                <ul>
                  <li v-for="usage in currentTheme.usages" :key="usage.slug">
                    <code>{{ usage.slug }}</code> · {{ usage.active ? 'actif' : 'inactif' }} · {{ usage.default ? 'par défaut' : 'choix explicite' }}
                  </li>
                </ul>
              </template>
              <p v-if="draft.slug === 'cyberpunk'">Le thème par défaut doit rester actif et ne peut pas être supprimé.</p>
              <p v-else-if="protectedTheme">Réaffectez ces assistants avant de désactiver ou supprimer ce thème.</p>
              <p v-if="protectedTheme && !draft.active">Cochez « Actif pour toute l’instance » pour enregistrer vos modifications.</p>
              <p>Pour créer une variante, clonez le thème depuis la liste avant de le modifier.</p>
            </template>
            <p v-else-if="!busy">Thème indisponible.</p>
          </div>
          <ThemeEditor v-model="draft.theme" :slug="draft.slug" />
        </template>
        <section v-else-if="draft.family === 'brain'">
          <h3>Conversation</h3>
          <label>Type d’assistant
            <select v-model="draft.type" name="type" required aria-describedby="assistant-help">
              <option v-for="(title, type) in assistantTypes" :key="type" :value="type">{{ title }}</option>
            </select>
            <small>{{ errors.type }}</small>
            <span id="assistant-help">{{ draft.type === 'rag' ? 'Recherche automatiquement dans les documents actifs de l’utilisateur avant de répondre.' : 'Choisit les outils à utiliser selon les besoins de la conversation.' }}</span>
          </label>
          <div>
            <MarkdownField v-model="draft.instruction" name="instruction" label="Instructions · Markdown" :rows="10" placeholder="Décrivez le rôle de l’assistant et sa façon de répondre…" />
            <small>{{ errors.instruction }}</small>
          </div>
          <div v-for="(_, index) in draft.welcomes" :key="index" class="welcome">
            <MarkdownField v-model="draft.welcomes[index]" :name="`welcome-${index}`" :label="`Accueil ${index + 1} · Markdown`" :rows="4" />
            <button type="button" class="icon" :aria-label="`Retirer l’accueil ${index + 1}`" @click="draft.welcomes.splice(index, 1)"><ClaireIcon name="delete" /></button>
          </div>
          <small v-if="errors.welcomes">{{ errors.welcomes }}</small>
          <button type="button" class="add" @click="draft.welcomes.push('')"><ClaireIcon name="plus" />Ajouter un accueil</button>
        </section>
        <section v-else>
          <div class="actions graph-tools">
            <label for="workflow-json">Graphe ComfyUI (format API)</label>
            <button type="button" class="add" :disabled="!formattedWorkflow || formattedWorkflow === draft.workflow"
              @click="draft.workflow = formattedWorkflow ?? draft.workflow">Formater le JSON</button>
          </div>
          <p id="workflow-help" v-pre>Utilisez <code>{{PROMPT}}</code> dans une chaîne et, si nécessaire, <code>{{SEED}}</code> sans guillemets.</p>
          <div class="workflow-editor">
            <pre ref="workflowMirror" aria-hidden="true"><span v-for="(token, i) in highlightedWorkflow" :key="i" :class="token.kind">{{ token.text }}</span></pre>
            <textarea id="workflow-json" v-model="draft.workflow" name="workflow" rows="16" spellcheck="false" required
              autocapitalize="off" autocorrect="off" @scroll="syncWorkflowScroll"
              aria-describedby="workflow-help workflow-error" placeholder="Collez le JSON exporté depuis ComfyUI…" />
          </div>
          <small id="workflow-error">{{ errors.workflow || (formattedWorkflow === null ? 'JSON incomplet ou invalide.' : '') }}</small>
        </section>
      </fieldset>
      <footer class="actions">
        <button v-if="draft.id && !expired" type="button" class="claire-btn danger" :disabled="busy || conflict || protectedTheme || !catalog" aria-haspopup="dialog" @click="confirmation = ''; deleteDialog?.showModal()">
          <ClaireIcon name="delete" />Supprimer
        </button>
        <button class="claire-btn claire-btn--secondary" type="button" :disabled="busy" @click="leave()">{{ conflict ? 'Recharger' : 'Annuler' }}</button>
        <button class="claire-btn claire-btn--primary" :disabled="blocked"><ClaireIcon name="check" />Enregistrer</button>
      </footer>
    </form>
    <dialog v-if="draft?.family === 'brain'" ref="avatarDialog" class="confirm-dialog avatar-dialog"
      aria-label="Avatar agrandi" @click="avatarDialog?.close()" @close="enlargedAvatar = ''">
      <button type="button" class="icon" aria-label="Fermer l’aperçu"><ClaireIcon name="close" /></button>
      <img v-if="enlargedAvatar" :src="enlargedAvatar" :alt="`Avatar de ${draft.name || draft.slug}`" referrerpolicy="no-referrer">
    </dialog>

    <dialog v-if="draft" ref="discardDialog" class="confirm-dialog" aria-labelledby="discard-title" aria-describedby="discard-description">
      <div class="discard-content">
        <h3 id="discard-title">Abandonner ce brouillon ?</h3>
        <p id="discard-description">Les modifications non enregistrées seront perdues.</p>
        <div class="actions">
          <button type="button" class="claire-btn claire-btn--secondary" autofocus @click="discardDialog?.close()">Continuer la modification</button>
          <button type="button" class="claire-btn danger" @click="finishLeaving(closeAfterDiscard)">{{ conflict && !closeAfterDiscard ? 'Abandonner et recharger' : 'Abandonner' }}</button>
        </div>
      </div>
    </dialog>
    <dialog v-if="draft?.id && !expired" ref="deleteDialog" class="confirm-dialog delete-dialog" aria-labelledby="delete-title">
      <form @submit.prevent="submit(true)">
        <h3 id="delete-title">{{ deleteTitles[draft.family] }}</h3>
        <p>Cette suppression est définitive pour toute l’instance.</p>
        <label>Pour confirmer, saisissez <code>{{ draft.slug }}</code>
          <input v-model="confirmation" name="confirm" autocomplete="off" autocapitalize="none" spellcheck="false" autofocus required>
        </label>
        <div class="actions">
          <button type="button" class="claire-btn claire-btn--secondary" @click="deleteDialog?.close()">Annuler</button>
          <button class="claire-btn danger" :disabled="busy || confirmation !== draft.slug">Supprimer définitivement</button>
        </div>
      </form>
    </dialog>
    <div v-if="catalog && !draft && !expired" class="catalog">
      <section v-for="(title, family) in families" :key="family">
        <div class="actions"><h3>{{ title }}</h3>
          <button class="add" :aria-label="family === 'brain' ? 'Créer un assistant' : 'Créer un workflow'" @click="edit(editor(family))"><ClaireIcon name="plus" />Créer</button>
        </div>
        <div class="entries">
          <div v-for="addon in catalog.addons.filter(item => item.family === family)" :key="addon.id" class="entry">
          <button class="row" @click="edit(editor(family, addon))">
            <span v-if="family === 'brain'" class="portrait" aria-hidden="true">
              {{ (addon.definition.name || addon.slug).slice(0, 1) }}
              <img v-if="addon.definition.avatar" :src="addon.definition.avatar" alt="" referrerpolicy="no-referrer" @error="($event.target as HTMLImageElement).hidden = true">
            </span>
            <svg v-else class="graph" viewBox="0 0 40 40" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7">
              <path d="M13 20h3c7 0 1-10 9-10h2M16 20c7 0 1 10 9 10h2"/><circle cx="10" cy="20" r="3"/><rect x="27" y="7" width="6" height="6" rx="1"/><rect x="27" y="27" width="6" height="6" rx="1"/>
            </svg>
            <span>{{ addon.definition.name || addon.definition.label }} <code>{{ addon.slug }}</code>
              <small v-if="family === 'brain'">{{ assistantTypes[addon.definition.type ?? 'agent'] }}</small>
            </span>
            <strong :class="{ active: addon.active }">{{ addon.active ? 'Actif' : 'Inactif' }}</strong>
            <span class="modify">Modifier</span>
          </button>
          <button class="add" :aria-label="`Cloner ${addon.slug}`" @click="edit(editor(family, addon), true)">Cloner</button>
          </div>
          <p v-if="!catalog.addons.some(item => item.family === family)" class="empty">{{ family === 'brain' ? 'Aucun assistant' : 'Aucun workflow' }}</p>
        </div>
      </section>
      <section class="themes">
        <div class="actions"><h3>Thèmes</h3>
          <button class="add" aria-label="Créer un thème" @click="editTheme()"><ClaireIcon name="plus" />Créer</button>
        </div>
        <div class="entries">
          <div v-for="theme in catalog.shared" :key="theme.id" class="entry">
            <button class="row" :aria-label="`Modifier ${theme.slug}`" @click="editTheme(theme)">
              <span class="theme-thumb claire-app-base" aria-hidden="true"
                :style="validateTheme(theme.definition) ? undefined : theme.definition.tokens">
                <span class="received">Bonjour !</span>
                <span class="sent">Salut !</span>
              </span>
              <span>{{ theme.slug }} <small>{{ theme.usages.length }} assistant{{ theme.usages.length === 1 ? '' : 's' }}</small></span>
              <strong :class="{ active: theme.active }">{{ theme.active ? 'Actif' : 'Inactif' }}</strong>
              <span class="modify">Modifier</span>
            </button>
            <button class="add" :aria-label="`Cloner ${theme.slug}`" @click="editTheme(theme, true)">Cloner</button>
          </div>
        </div>
      </section>
    </div>
    <button v-else-if="!draft && !busy && !expired" class="claire-btn claire-btn--secondary" @click="refresh()">Réessayer</button>
  </dialog>
</template>

<style scoped>
.addon-admin {
  --pad: clamp(16px, 3vw, 32px);
  --line: color-mix(in srgb, var(--claire-border) 62%, transparent);
  margin: auto; width: min(60rem, 94vw); max-height: 92dvh; padding: 0;
  box-shadow: var(--claire-dialog-shadow); scroll-padding-block: 100px;
  overflow: auto; font-size: .9375rem; line-height: 1.45;
  color: var(--claire-text-primary); background: var(--claire-dialog-background);
  border: 1px solid var(--claire-border); border-radius: var(--claire-dialog-radius);
  overflow-wrap: anywhere; overscroll-behavior: contain;
}
.addon-admin::backdrop { background: var(--claire-overlay-drawer); backdrop-filter: blur(6px); }
.wide { width: min(86rem, 96vw); }
.theme .identity { grid-template-columns: minmax(0, 25rem) auto; align-items: end; }
.info { display: grid; gap: 6px; background: var(--claire-surface-muted); padding: 12px 16px; border-radius: var(--claire-radius-md); font-size: .875rem; }
.info ul { margin: 0; padding-left: 18px; }
header, .actions, .add, .icon, .row strong { display: flex; align-items: center; gap: 8px; }
header, .actions { justify-content: space-between; }
header { position: sticky; top: 0; z-index: 2; background: inherit; padding: 18px var(--pad); border-bottom: 1px solid var(--line); }
h2, h3, p { margin: 0; }
h2, h3 { font-family: var(--claire-font-heading); line-height: 1.25; }
h2 { font-size: clamp(1.25rem, 3vw, 1.65rem); letter-spacing: -.025em; }
h3 { font-size: 1.05rem; }
.context { font-size: .72rem; color: var(--claire-accent-light); text-transform: uppercase; letter-spacing: .13em; font-weight: 700; margin-bottom: 4px; }
.catalog { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--pad); padding: var(--pad); }
.entries { margin-top: 12px; border: 1px solid var(--line); border-radius: var(--claire-radius-md); overflow: hidden; }
.row, .icon, .add { background: transparent; color: inherit; border: 0; font: inherit; font-weight: 600; }
.icon, .add { justify-content: center; min-height: 44px; border-radius: var(--claire-radius-md); }
.icon { flex: 0 0 44px; }
.icon :deep(svg), .add :deep(svg), footer :deep(svg) { width: 20px; height: 20px; flex: 0 0 20px; }
.add { overflow-wrap: normal; white-space: nowrap; }
.add { padding: 0 12px; font-size: .875rem; color: var(--claire-accent-light); background: var(--claire-surface-active); }
.row { width: 100%; display: grid; grid-template-columns: auto minmax(0, 1fr) auto auto; align-items: center; gap: 12px; padding: 14px; text-align: left; }
.themes { grid-column: 1 / -1; }
.theme-thumb {
  display: flex; flex-direction: column; gap: 4px; width: 108px; height: auto; overflow: hidden;
  padding: 7px; border-radius: 10px; border: 1px solid var(--claire-border);
  background: var(--claire-surface-chat); font: 600 11px/14px var(--claire-font);
}
.theme-thumb > span {
  padding: 3px 8px; border-radius: clamp(2px, var(--claire-bubble-radius), 10px); white-space: nowrap;
  box-shadow: inset 0 0 0 1px var(--claire-bubble-border);
}
.theme-thumb .received {
  align-self: flex-start;
  background: var(--claire-bubble-received-background); color: var(--claire-bubble-received-text);
  border-bottom-left-radius: 2px;
}
.theme-thumb .sent {
  align-self: flex-end; border-bottom-right-radius: 2px;
  background: var(--claire-bubble-sent-background); color: var(--claire-bubble-sent-text);
}
.entry { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; padding-right: 8px; }
.entry + .entry { border-top: 1px solid var(--line); }
.modify { color: var(--claire-accent-light); font-size: .875rem; }
.row:hover, .icon:hover, .add:hover { background: var(--claire-surface-muted); }
.row:focus-visible { outline-offset: -3px; }
.row code, .row small, .empty { display: block; font-size: .8125rem; color: var(--claire-text-secondary); font-weight: 400; }
.empty { padding: 24px; text-align: center; }
.row strong { font-size: .8rem; font-weight: 500; }
.row strong::before { content: ''; width: 7px; height: 7px; border-radius: 50%; border: 1px solid var(--claire-text-secondary); }
.row strong.active::before { background: var(--claire-success); border-color: var(--claire-success); }
.portrait, .graph { position: relative; display: grid; place-items: center; width: 42px; height: 42px; color: var(--claire-accent-light); background: var(--claire-surface-active); border-radius: 50%; overflow: hidden; }
.portrait img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.avatar-field { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: 12px; }
.avatar-field img:not([hidden]) + b { display: none; }
.avatar-field button { display: none; position: absolute; inset: 0; border: 0; background: transparent; cursor: zoom-in; }
.avatar-field img:not([hidden]) ~ button { display: block; }
.avatar-field .portrait:focus-within { outline: 2px solid currentColor; outline-offset: 3px; }
.graph { border-radius: var(--claire-radius-md); }
input:not([type=checkbox]), select, textarea {
  background: var(--claire-field-background); color: inherit; border: 1px solid var(--claire-border);
  border-radius: var(--claire-radius-md);
}
fieldset, fieldset section { display: grid; min-width: 0; align-content: start; gap: 18px; }
fieldset { margin: 0; padding: var(--pad); border: 0; gap: var(--pad); grid-template-columns: minmax(0, 1fr); }
.brain { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); }
.workflow .identity { grid-template-columns: repeat(2, minmax(0, 1fr)) auto; align-items: end; }
fieldset .add { justify-self: start; }
label { display: block; min-width: 0; font-size: .875rem; font-weight: 600; }
label span { color: var(--claire-text-secondary); font-size: .8rem; font-weight: 400; margin-left: 6px; }
.graph-tools { flex-wrap: wrap; }
#workflow-help { margin: 6px 0 10px; color: var(--claire-text-secondary); font-size: .8rem; line-height: 1.7; }
#workflow-help code { background: var(--claire-surface-active); color: var(--claire-accent-light); padding: 2px 4px; border-radius: 4px; }
input:not([type=checkbox]), select, textarea { display: block; width: 100%; margin-top: 6px; padding: 10px 12px; font: 400 1rem/1.45 var(--claire-font); }
textarea { resize: vertical; }
#assistant-help { display: block; margin: 6px 0 0; }
input[readonly] { opacity: .8; background: transparent; }
code, input[name=slug] { font-family: var(--claire-font-mono); }
.workflow-editor { position: relative; background: var(--claire-field-background); border-radius: var(--claire-radius-md); }
.workflow-editor :is(pre, textarea) {
  box-sizing: border-box; margin: 0; padding: 10px 12px; border: 1px solid var(--claire-border);
  font: 400 .9rem/1.65 var(--claire-font-mono); font-variant-ligatures: none; tab-size: 2;
  white-space: pre-wrap; overflow-wrap: break-word; scrollbar-gutter: stable;
}
.workflow-editor pre { position: absolute; inset: 0; overflow: hidden; pointer-events: none; border-color: transparent; }
.workflow-editor pre::after { content: '\200b'; }
.workflow-editor .property { color: var(--claire-accent-light); }
.workflow-editor .string { color: var(--claire-success-text); }
.workflow-editor .punctuation { color: var(--claire-text-secondary); }
.workflow-editor .literal, .workflow-editor .number { color: var(--claire-warning-text, var(--claire-text-primary)); }
.workflow-editor .variable { color: var(--claire-text-primary); background: var(--claire-surface-active); text-decoration: underline dotted var(--claire-accent-light); }
.workflow-editor textarea { position: relative; background: transparent; color: transparent; caret-color: var(--claire-text-primary); }
.workflow-editor textarea::placeholder { color: var(--claire-text-secondary); }
.workflow-editor textarea::selection { color: HighlightText; background: Highlight; }
@media (forced-colors: active) {
  .workflow-editor pre { display: none; }
  .workflow-editor textarea { color: CanvasText; }
}
.switch { min-height: 44px; cursor: pointer; display: flex; align-items: center; gap: 10px; }
.switch input { appearance: none; flex: 0 0 38px; margin: 0; padding: 3px; border-radius: 20px; background: var(--claire-surface-muted); border: 1px solid var(--claire-border); cursor: pointer; }
.switch input::before { content: ''; display: block; width: 16px; height: 16px; border-radius: 50%; background: var(--claire-text-secondary); }
.switch input:checked { background: var(--claire-accent); }
.switch input:checked::before { transform: translateX(14px); background: var(--claire-dialog-background); }
.welcome { display: flex; gap: 4px; align-items: center; }
.welcome button { margin-top: 24px; color: var(--claire-danger); }
footer.actions { position: sticky; bottom: 0; padding: 14px var(--pad); justify-content: flex-end; background: var(--claire-dialog-background); border-top: 1px solid var(--line); }
button { cursor: pointer; }
button:disabled, .switch input:disabled { cursor: not-allowed; opacity: .6; }
.confirm-dialog { margin: auto; width: min(28rem, 94vw); padding: var(--pad); color: inherit; background: var(--claire-dialog-background); border: 1px solid var(--claire-border); border-radius: var(--claire-radius-md); box-shadow: var(--claire-dialog-shadow); }
.confirm-dialog::backdrop { background: var(--claire-overlay-drawer); }
.avatar-dialog { width: min(40rem, 90vw); padding: 8px; cursor: zoom-out; }
.avatar-dialog .icon { width: 44px; margin-left: auto; }
.avatar-dialog img { display: block; width: 100%; max-height: 75dvh; object-fit: contain; }
.confirm-dialog form, .discard-content { display: grid; gap: 16px; }
.confirm-dialog .actions { justify-content: flex-end; flex-wrap: wrap; }
.danger { color: var(--claire-danger); border-color: currentColor; background: transparent; }
.danger:hover:not(:disabled) { background: color-mix(in srgb, var(--claire-danger) 12%, transparent); }
footer .danger { margin-right: auto; }
form small { color: var(--claire-danger); }
form small:not(:empty) { display: block; margin-top: 4px; }
.addon-admin > [role], .addon-admin > button { margin: 16px var(--pad); }
.addon-admin > [role] { padding: 12px; border-radius: var(--claire-radius-md); background: var(--claire-surface-muted); }
[role=alert] { border-left: 3px solid var(--claire-danger); }
a { color: var(--claire-accent-light); }
@media (max-width: 52rem) {
  .brain, .workflow .identity, .theme .identity { grid-template-columns: minmax(0, 1fr); }
  .brain section + section { padding-top: 20px; border-top: 1px solid var(--line); }
  .catalog { grid-template-columns: minmax(0, 1fr); gap: 24px; }
  .row { padding: 12px 10px; gap: 8px; }
}
@media (max-width: 34rem) {
  .row { grid-template-columns: minmax(0, 1fr) auto; }
  .themes .row { grid-template-columns: auto minmax(0, 1fr) auto; }
  .theme-thumb { width: 80px; padding: 5px; font-size: 10px; }
  .theme-thumb > span { padding: 2px 6px; }
  .theme-thumb + span { grid-row: span 2; }
  .row .portrait, .row .graph { display: none; }
  .row > span:first-of-type:not(.portrait), .row .portrait + span { grid-row: span 2; }
  .addon-admin { max-width: 100vw; width: 100%; max-height: 100dvh; height: 100dvh; border: 0; border-radius: 0; }
  header { padding-block: 12px; }
  footer.actions { padding-bottom: max(14px, env(safe-area-inset-bottom)); }
  footer .claire-btn { min-width: 0; padding-inline: 8px; font-size: .875rem; }
  footer :deep(svg) { display: none; }
  .confirm-dialog .claire-btn { width: 100%; }
}
@media (max-height: 28rem) { header, footer.actions { position: static; } }
</style>
