<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import type { SessionClient } from '../services/session-client'
import AdminAvatar from './AdminAvatar.vue'

interface Avatar {
  id: string
  name: string
  width: number
  height: number
  usageCount: number
}

const props = defineProps<{ client: Pick<SessionClient, 'request'>; current?: string | null }>()
const emit = defineEmits<{ expired: []; close: []; choose: [id: string]; removed: [] }>()
const dialog = ref<HTMLDialogElement>()
const file = ref<HTMLInputElement>()
const avatars = ref<Avatar[]>([])
const selected = ref(props.current)
const preview = computed(() => avatars.value.find(item => item.id === selected.value))
const busy = ref(false)
const failure = ref('')
const notice = ref('')

async function update(upload?: File, remove?: Avatar) {
  if (busy.value) return
  failure.value = notice.value = ''
  busy.value = true
  try {
    const init: RequestInit = { cache: 'no-store' }
    if (upload) {
      const body = new FormData()
      body.append('file', upload)
      init.method = 'POST'
      init.body = body
    } else if (remove) {
      init.method = 'DELETE'
      init.headers = { 'Content-Type': 'application/json' }
      init.body = JSON.stringify({ confirm: remove.id })
    }
    const path = remove ? `/admin/avatars/${encodeURIComponent(remove.id)}` : '/admin/avatars'
    const response = await props.client.request(path, init)
    if ([401, 403].includes(response.status)) return emit('expired')
    if (!response.ok) {
      const error = await response.json().catch(() => null)
      failure.value = response.status === 409 ? 'Cet avatar est désormais utilisé. Actualisez la galerie.'
        : error?.errors?.file || error?.message || `Opération impossible (${response.status}).`
    } else if (remove) {
      avatars.value = avatars.value.filter(item => item.id !== remove.id)
      if (props.current === remove.id) emit('removed')
      selected.value = undefined
      notice.value = 'Avatar supprimé.'
    } else if (upload) {
      const { avatar }: { avatar: Avatar } = await response.json()
      avatars.value = [avatar, ...avatars.value.filter(item => item.id !== avatar.id)]
      selected.value = avatar.id
      notice.value = 'Avatar disponible dans la galerie.'
    } else {
      avatars.value = (await response.json()).avatars
    }
  } catch {
    failure.value = 'Actualisez la galerie pour vérifier son contenu.'
  } finally {
    busy.value = false
  }
}

function importFile() {
  const upload = file.value?.files?.[0]
  if (!upload) return
  file.value!.value = ''
  if (upload.size > 1024 * 1024 || (upload.type && !['image/png', 'image/jpeg', 'image/webp'].includes(upload.type))) {
    notice.value = ''
    failure.value = 'Choisissez une image PNG, JPEG ou WebP de 1 Mio maximum.'
    return
  }
  void update(upload)
}

function removeAvatar(item: Avatar) {
  if (!item.usageCount && window.confirm(`Supprimer définitivement « ${item.name} » de la galerie partagée ?`)) {
    void update(undefined, item)
  }
}

onMounted(() => {
  dialog.value?.showModal()
  void update()
})
</script>

<template>
  <dialog ref="dialog" class="gallery" aria-label="Galerie d’avatars" @cancel.prevent="!busy && emit('close')">
    <div class="bar">
      <strong>Galerie d’avatars</strong>
      <button type="button" class="claire-btn claire-btn--secondary" :disabled="busy" @click="emit('close')">Fermer</button>
    </div>
    <p>L’import est immédiat, même si vous annulez. Enregistrez l’assistant pour lui associer l’avatar.</p>
    <div class="bar">
      <input ref="file" hidden type="file" accept="image/png,image/jpeg,image/webp" @change="importFile">
      <button class="claire-btn claire-btn--secondary" type="button" :disabled="busy" @click="file?.click()">Importer</button>
      <span>PNG, JPEG ou WebP · 1 Mio max.</span>
    </div>
    <div v-if="failure" role="alert">{{ failure }} <button type="button" class="claire-btn" @click="update()">Actualiser</button></div>
    <p v-else role="status">{{ busy ? 'Opération en cours…' : notice || (!avatars.length ? 'Aucun avatar. Importez une image.' : '') }}</p>
    <div v-if="avatars.length" class="tiles">
      <button v-for="item in avatars" :key="item.id" type="button" :aria-pressed="selected === item.id"
        :disabled="busy" @click="selected = item.id; notice = ''">
        <AdminAvatar :client="client" :id="item.id" @expired="emit('expired')" />
        <b>{{ item.name }}</b>
        <span>{{ item.usageCount }} usage{{ item.usageCount > 1 ? 's' : '' }}</span>
      </button>
    </div>
    <div v-if="preview" class="preview">
      <AdminAvatar :client="client" :id="preview.id" @expired="emit('expired')" />
      <div>
        <b>{{ preview.name }}</b>
        <p>{{ preview.width }} × {{ preview.height }} px</p>
        <div class="bar">
          <button type="button" class="claire-btn claire-btn--primary" :disabled="busy" @click="emit('choose', preview.id)">Choisir</button>
          <button v-if="!preview.usageCount" type="button" class="claire-btn delete" :disabled="busy" @click="removeAvatar(preview)">Supprimer</button>
        </div>
      </div>
    </div>
  </dialog>
</template>

<style scoped>
.gallery { margin: auto; width: min(94vw, 42rem); max-height: 92dvh; padding: clamp(12px, 3vw, 24px); color: inherit; background: var(--claire-dialog-background); border: 1px solid var(--claire-border); border-radius: var(--claire-radius-md); overflow-wrap: anywhere; }
.gallery::backdrop { background: var(--claire-overlay-drawer); }
.bar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
strong { margin-right: auto; font-size: 1.15rem; }
p { margin: 10px 0; }
span, p { font-size: .875rem; }
.delete, [role=alert] { color: var(--claire-danger); }
.tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(7rem, 1fr)); gap: 8px; max-height: 32dvh; padding: 4px; overflow: auto; }
.tiles button { display: grid; justify-items: center; gap: 4px; padding: 8px; border: 1px solid var(--claire-border); border-radius: var(--claire-radius-md); color: inherit; background: transparent; font: inherit; }
.tiles b { max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tiles button[aria-pressed=true] { border-color: var(--claire-accent); background: var(--claire-surface-active); }
button:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
.tiles :is(img, svg) { width: 56px; height: 56px; object-fit: cover; border-radius: 50%; }
.preview { display: grid; grid-template-columns: min(38%, 12rem) minmax(0, 1fr); align-items: center; gap: 12px; margin-top: 12px; }
.preview :is(img, svg) { width: 100%; height: min(22dvh, 12rem); object-fit: contain; }
</style>
