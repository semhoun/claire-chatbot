<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import type { SessionClient } from '../services/session-client'
import { assistantTypes, type AssistantType, type ClaireBootstrap } from '../types'
import ClaireIcon from './ClaireIcon.vue'
import MarkdownField from './MarkdownField.vue'

type Family = 'brain' | 'workflow'
interface Addon {
  id: string
  version: number
  family: Family
  slug: string
  active: boolean
  definition: {
    type?: AssistantType
    name?: string; description?: string; avatar?: string; theme?: string | object
    welcomes?: string[]; instruction?: string; label?: string; workflow?: string
  }
}
interface Catalog { addons: Addon[]; themes: string[] }

const props = defineProps<{ config: ClaireBootstrap; client: Pick<SessionClient, 'request'> }>()
const emit = defineEmits<{ changed: [] }>()
const families = { brain: 'Assistants', workflow: 'Workflows ComfyUI' }
const dialog = ref<HTMLDialogElement>()
const deleteDialog = ref<HTMLDialogElement>()
const catalog = ref<Catalog>()
const draft = ref<ReturnType<typeof editor>>()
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

function editor(family: Family, addon?: Addon) {
  const d = addon?.definition
  const { preset = '', ...overrides } = typeof d?.theme === 'object'
    ? d.theme as { preset?: string; tokens?: object; variants?: object } : { preset: d?.theme }
  return {
    family, id: addon?.id, version: addon?.version, slug: addon?.slug ?? '', active: addon?.active ?? false,
    type: d?.type ?? 'agent', name: d?.name ?? '', description: d?.description ?? '', avatar: d?.avatar ?? '',
    theme: preset, customTheme: typeof d?.theme === 'object',
    overrides: Object.keys(overrides).length ? JSON.stringify(overrides, null, 2) : '',
    welcomes: [...(d?.welcomes ?? [])], instruction: d?.instruction ?? '',
    label: d?.label ?? '', workflow: d?.workflow ?? '',
  }
}

function reset() {
  errors.value = {}
  failure.value = notice.value = ''
}

function edit(family: Family, addon?: Addon) {
  reset()
  confirmation.value = ''
  draft.value = editor(family, addon)
  void nextTick(() => {
    if (!dialog.value) return
    dialog.value.scrollTop = 0
    dialog.value.querySelector<HTMLInputElement>('input:not([readonly])')?.focus({ preventScroll: true })
  })
}

function open() {
  dialog.value?.showModal()
  if (!busy.value && !draft.value) void load()
  else if (!busy.value && draft.value?.family === 'brain' && !catalog.value) void request('GET')
}
defineExpose({ open })

function expire() {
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

onMounted(() => {
  if (!expired.value) timer = window.setTimeout(expire, deadline - Date.now())
  try {
    const raw = sessionStorage.getItem(storageKey)
    if (!raw) return
    sessionStorage.removeItem(storageKey)
    const saved = JSON.parse(raw)
    if (expired.value || !subject || saved?.subject !== subject || !(Date.now() - saved.saved < 1800000)) return
    if (saved.draft) {
      if (!['brain', 'workflow'].includes(saved.draft.family) || !Array.isArray(saved.draft.welcomes)) return
      if (saved.draft.theme?.trim().startsWith('{')) {
        const { preset, ...overrides } = JSON.parse(saved.draft.theme)
        Object.assign(saved.draft, { theme: preset ?? '', customTheme: true, overrides: JSON.stringify(overrides, null, 2) })
      }
      draft.value = { ...editor(saved.draft.family), ...saved.draft }
      notice.value = 'Brouillon restauré. Vérifiez vos modifications avant de les enregistrer.'
    }
    open()
  } catch { /* Storage may be unavailable, or contain an obsolete draft. */ }
})
onBeforeUnmount(() => window.clearTimeout(timer))

async function request(method: string, id?: string, body?: object) {
  if (expired.value || Date.now() >= deadline) { expire(); return }
  busy.value = true
  try {
    const response = await props.client.request(`/admin/addons${id ? `/${encodeURIComponent(id)}` : ''}`, {
      method, cache: 'no-store', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    })
    if ([401, 403].includes(response.status)) { expire(); return }
    if (response.ok) {
      if (method === 'GET' && !expired.value) catalog.value = await response.json()
      return true
    }
    const result = await response.json()
    failure.value = result.message || `Erreur ${response.status}`
    errors.value = result.errors ?? {}
  } catch {
    failure.value = method === 'GET' ? 'Chargement impossible.' : 'Résultat inconnu. Vérifiez la liste avant de réessayer.'
  } finally {
    busy.value = false
    if (failure.value) void nextTick(() => dialog.value?.querySelector<HTMLElement>('[role="alert"]')?.focus())
  }
}

async function load() {
  reset()
  draft.value = catalog.value = undefined
  confirmation.value = ''
  if (dialog.value) dialog.value.scrollTop = 0
  await request('GET')
}

async function submit(remove = false) {
  if (busy.value || !draft.value) return
  reset()
  const { family, slug, active, id, version, name, description, avatar, welcomes, instruction, label, workflow } = draft.value
  let body: object
  if (remove) {
    if (!id || confirmation.value !== slug) return
    deleteDialog.value?.close()
    body = { version, confirm: slug }
  } else {
    let theme: string | object = draft.value.theme.trim()
    if (family === 'brain' && (draft.value.overrides.trim() || draft.value.customTheme)) {
      try {
        const overrides = JSON.parse(draft.value.overrides.trim() || '{}')
        if (!overrides || typeof overrides !== 'object' || Array.isArray(overrides) || 'preset' in overrides) {
          errors.value.theme = 'Utilisez la liste pour le thème et un objet pour les personnalisations.'
          return
        }
        if (theme || Object.keys(overrides).length) theme = { ...overrides, ...(theme ? { preset: theme } : {}) }
      } catch { errors.value.theme = 'Objet JSON invalide.'; return }
    }
    const definition = family === 'brain'
      ? { type: draft.value.type, name, description, avatar, welcomes, instruction, theme: theme || undefined }
      : { label, workflow }
    body = id ? { version, active, definition } : { family, slug, active, definition }
  }
  if (await request(remove ? 'DELETE' : id ? 'PUT' : 'POST', id, body)) {
    emit('changed')
    await load()
    notice.value = `${slug} : ${remove ? 'suppression effectuée' : 'modifications enregistrées'}.`
  }
}
</script>

<template>
  <dialog v-if="config.admin === true || config.adminExpiresAt" ref="dialog" class="addon-admin" aria-labelledby="addon-title" @keydown.stop>
    <header>
      <div>
        <p class="context">{{ !draft ? 'Administration' : draft.family === 'brain' ? 'Assistant' : 'Workflow ComfyUI' }}</p>
        <h2 id="addon-title">{{ !draft ? 'Addons de l’instance' : draft.id ? draft.slug : draft.family === 'brain' ? 'Nouvel assistant' : 'Nouveau workflow' }}</h2>
      </div>
      <button class="icon" aria-label="Fermer l’administration" @click="dialog?.close()"><ClaireIcon name="close" /></button>
    </header>
    <div v-if="expired" role="alert">
      Accès administrateur expiré. <a :href="`${config.baseUrl}/auth/sso?reauth=1`" @click="reauthorize">Se reconnecter via SSO</a>
      <p v-if="draft">Le brouillon sera conservé dans cet onglet pendant 30 minutes.</p>
    </div>
    <div v-if="failure" role="alert" tabindex="-1">{{ failure }}
      <p v-for="(error, field) in errors" :key="field">{{ field }} : {{ error }}</p>
    </div>
    <p v-if="notice || busy" role="status">{{ busy ? 'Opération en cours…' : notice }}</p>
    <form v-if="draft" @submit.prevent="submit()">
      <fieldset :disabled="busy" :class="draft.family">
        <section class="identity">
          <h3 v-if="draft.family === 'brain'">Profil</h3>
          <label v-if="draft.family === 'brain'">Nom <input v-model="draft.name" name="name" required><small>{{ errors.name }}</small></label>
          <label v-else>Libellé <input v-model="draft.label" name="label" required><small>{{ errors.label }}</small></label>
          <label>Slug <span>{{ draft.id ? 'Non modifiable' : 'Identifiant unique' }}</span><input v-model="draft.slug" name="slug" :readonly="!!draft.id" :placeholder="draft.family === 'brain' ? 'mon-assistant' : 'mon-workflow'" required><small>{{ errors.slug }}</small></label>
          <template v-if="draft.family === 'brain'">
            <label>Description <textarea v-model="draft.description" name="description" rows="3" /><small>{{ errors.description }}</small></label>
            <label>Avatar <span>URL ou image en base64</span><input v-model="draft.avatar" name="avatar" placeholder="https://…"><small>{{ errors.avatar }}</small></label>
            <div>
              <label>Thème
                <select v-model="draft.theme" name="theme">
                  <option value="">Par défaut</option>
                  <option v-if="draft.theme && !catalog?.themes?.includes(draft.theme)" :value="draft.theme" disabled>{{ draft.theme }} (indisponible)</option>
                  <option v-for="preset in catalog?.themes" :key="preset" :value="preset">{{ preset }}</option>
                </select>
              </label>
              <details class="custom-theme" :open="!!errors.theme || undefined">
                <summary>Personnalisation avancée{{ draft.overrides ? ' (active)' : '' }}</summary>
                <label>Variables et variantes (JSON)<textarea v-model="draft.overrides" name="overrides" rows="5" spellcheck="false" /></label>
              </details>
              <small>{{ errors.theme }}</small>
            </div>
          </template>
          <label class="switch"><input v-model="draft.active" type="checkbox"> Actif pour toute l’instance</label>
        </section>
        <section v-if="draft.family === 'brain'">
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
          <label>Graphe ComfyUI (format API)
            <span v-pre>Utilisez <code>{{PROMPT}}</code> dans une chaîne et, si nécessaire, <code>{{SEED}}</code> sans guillemets.</span>
            <textarea v-model="draft.workflow" name="workflow" rows="14" spellcheck="false" required /><small>{{ errors.workflow }}</small>
          </label>
        </section>
      </fieldset>
      <footer class="actions">
        <button v-if="draft.id && !expired" type="button" class="claire-btn danger" :disabled="busy" aria-haspopup="dialog" @click="confirmation = ''; deleteDialog?.showModal()">
          <ClaireIcon name="delete" />Supprimer
        </button>
        <button class="claire-btn claire-btn--secondary" type="button" :disabled="busy" @click="load">Annuler</button>
        <button class="claire-btn claire-btn--primary" :disabled="expired || busy"><ClaireIcon name="check" />Enregistrer</button>
      </footer>
    </form>
    <dialog v-if="draft?.id && !expired" ref="deleteDialog" class="delete-dialog" aria-labelledby="delete-title">
      <form @submit.prevent="submit(true)">
        <h3 id="delete-title">{{ draft.family === 'brain' ? 'Supprimer cet assistant ?' : 'Supprimer ce workflow ?' }}</h3>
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
          <button class="add" :aria-label="family === 'brain' ? 'Créer un assistant' : 'Créer un workflow'" @click="edit(family)"><ClaireIcon name="plus" />Créer</button>
        </div>
        <div class="entries">
          <button v-for="addon in catalog.addons.filter(item => item.family === family)" :key="addon.id" class="row" @click="edit(family, addon)">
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
            <ClaireIcon class="arrow" name="chevron-down" />
          </button>
          <p v-if="!catalog.addons.some(item => item.family === family)" class="empty">{{ family === 'brain' ? 'Aucun assistant' : 'Aucun workflow' }}</p>
        </div>
      </section>
    </div>
    <button v-else-if="!draft && !busy && !expired" class="claire-btn claire-btn--secondary" @click="load">Réessayer</button>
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
.addon-admin :deep(svg:not(.graph)) { width: 20px; height: 20px; flex: 0 0 20px; }
.add { overflow-wrap: normal; white-space: nowrap; }
.add { padding: 0 12px; font-size: .875rem; color: var(--claire-accent-light); background: var(--claire-surface-active); }
.row { width: 100%; display: grid; grid-template-columns: auto minmax(0, 1fr) auto auto; align-items: center; gap: 12px; padding: 14px; text-align: left; }
.row + .row { border-top: 1px solid var(--line); }
.row:hover, .icon:hover, .add:hover { background: var(--claire-surface-muted); }
.row:focus-visible { outline-offset: -3px; }
.row code, .row small, .empty { display: block; font-size: .8125rem; color: var(--claire-text-secondary); font-weight: 400; }
.empty { padding: 24px; text-align: center; }
.row strong { font-size: .8rem; font-weight: 500; }
.row strong::before { content: ''; width: 7px; height: 7px; border-radius: 50%; border: 1px solid var(--claire-text-secondary); }
.row strong.active::before { background: var(--claire-success); border-color: var(--claire-success); }
.arrow { transform: rotate(-90deg); color: var(--claire-text-secondary); }
.portrait, .graph { position: relative; display: grid; place-items: center; width: 42px; height: 42px; color: var(--claire-accent-light); background: var(--claire-surface-active); border-radius: 50%; overflow: hidden; }
.portrait img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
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
.workflow section:last-child span { display: block; margin: 6px 0 10px; }
input:not([type=checkbox]), select, textarea { display: block; width: 100%; margin-top: 6px; padding: 10px 12px; font: 400 1rem/1.45 var(--claire-font); }
textarea { resize: vertical; }
#assistant-help { display: block; margin: 6px 0 0; }
input[readonly] { opacity: .8; background: transparent; }
code, input[name=slug], textarea[name=workflow], textarea[name=overrides] { font-family: var(--claire-font-mono); }
.workflow textarea { font-size: .9rem; line-height: 1.65; tab-size: 2; }
.switch { min-height: 44px; cursor: pointer; display: flex; align-items: center; gap: 10px; }
.switch input { appearance: none; flex: 0 0 38px; margin: 0; padding: 3px; border-radius: 20px; background: var(--claire-surface-muted); border: 1px solid var(--claire-border); cursor: pointer; }
.switch input::before { content: ''; display: block; width: 16px; height: 16px; border-radius: 50%; background: var(--claire-text-secondary); }
.switch input:checked { background: var(--claire-accent); }
.switch input:checked::before { transform: translateX(14px); background: var(--claire-dialog-background); }
.welcome { display: flex; gap: 4px; align-items: center; }
.custom-theme { border: none; margin: 0; padding: 0; }
.custom-theme summary { color: var(--claire-text-secondary); }
.welcome button { margin-top: 24px; color: var(--claire-danger); }
footer.actions { position: sticky; bottom: 0; padding: 14px var(--pad); justify-content: flex-end; background: var(--claire-dialog-background); border-top: 1px solid var(--line); }
summary, button { cursor: pointer; }
.delete-dialog { margin: auto; width: min(28rem, 94vw); padding: var(--pad); color: inherit; background: var(--claire-dialog-background); border: 1px solid var(--claire-border); border-radius: var(--claire-radius-md); box-shadow: var(--claire-dialog-shadow); }
.delete-dialog::backdrop { background: var(--claire-overlay-drawer); }
.delete-dialog form { display: grid; gap: 16px; }
.delete-dialog .actions { justify-content: flex-end; flex-wrap: wrap; }
.danger { color: var(--claire-danger); border-color: currentColor; background: transparent; }
.danger:hover:not(:disabled) { background: color-mix(in srgb, var(--claire-danger) 12%, transparent); }
footer .danger { margin-right: auto; }
summary { padding: 12px 0; font-size: .875rem; }
details label { margin: 6px 0 14px; max-width: 26rem; }
form small { color: var(--claire-danger); }
form small:not(:empty) { display: block; margin-top: 4px; }
.addon-admin > [role], .addon-admin > button { margin: 16px var(--pad); }
.addon-admin > [role] { padding: 12px; border-radius: var(--claire-radius-md); background: var(--claire-surface-muted); }
[role=alert] { border-left: 3px solid var(--claire-danger); }
a { color: var(--claire-accent-light); }
@media (max-width: 52rem) {
  .brain, .workflow .identity { grid-template-columns: minmax(0, 1fr); }
  .brain section + section { padding-top: 20px; border-top: 1px solid var(--line); }
  .catalog { grid-template-columns: minmax(0, 1fr); gap: 24px; }
  .row { padding: 12px 10px; gap: 8px; }
}
@media (max-width: 34rem) {
  .addon-admin { max-width: 100vw; width: 100%; max-height: 100dvh; height: 100dvh; border: 0; border-radius: 0; }
  header { padding-block: 12px; }
  footer.actions { padding-bottom: max(14px, env(safe-area-inset-bottom)); }
  footer .claire-btn { min-width: 0; padding-inline: 8px; font-size: .875rem; }
  footer :deep(svg) { display: none; }
  .delete-dialog .claire-btn { width: 100%; }
}
@media (max-height: 28rem) { header, footer.actions { position: static; } }
</style>
