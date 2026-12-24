<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { readTokensFromUrl } from '../bootstrap'
import { connectionMessage, ping, TransportError } from '../services/connection'
import { completeAuthCallback, loadNormalBootstrap } from '../services/page-bootstrap'
import type { ClaireBootstrap, PageData } from '../types'
import ClaireApp from './ClaireApp.vue'
import AddonAdmin from './AddonAdmin.vue'

const props = defineProps<{ data: PageData }>()
const config = ref<ClaireBootstrap | null>(null)
const admin = ref<InstanceType<typeof AddonAdmin> | null>(null)
const loading = ref(props.data.page !== 'error')
const error = ref(props.data.page === 'error' ? props.data : null)
const base = new URL(props.data.baseUrl || window.location.origin, window.location.origin)
const safeBase = base.origin === window.location.origin ? base.toString().replace(/\/$/, '') : window.location.origin
let destroyed = false
const lifecycle = new AbortController()
onBeforeUnmount(() => { destroyed = true; lifecycle.abort() })

async function load() {
  if (props.data.page === 'error') return
  error.value = null
  loading.value = true
  try {
    if (props.data.page === 'callback') {
      const target = await completeAuthCallback(props.data, lifecycle.signal)
      if (!destroyed) window.location.replace(target)
      return
    }
    const loaded = await loadNormalBootstrap(safeBase, readTokensFromUrl().sessionToken, lifecycle.signal)
    if (destroyed) return
    config.value = loaded
  } catch (cause) {
    if (destroyed) return
    const network = props.data.page === 'app' && cause instanceof TransportError
    const message = network ? connectionMessage(await ping(safeBase)) : ''
    if (!destroyed) error.value = { page: 'error', baseUrl: safeBase, code: network ? undefined : 500,
      title: message || 'Impossible de charger Claire. Veuillez réessayer.' }
  } finally { if (!destroyed) loading.value = false }
}
onMounted(load)
</script>

<template>
  <ClaireApp v-if="config" :config="config">
    <template #adminButton>
      <button v-if="config.admin === true || config.adminExpiresAt" class="claire-options-item" type="button" @click="admin?.open()">
        <span class="claire-options-item__label">Administration des addons</span>
      </button>
    </template>
    <template #administration="{ client, refresh }">
      <AddonAdmin ref="admin" :config="config" :client="client" @changed="refresh" />
    </template>
  </ClaireApp>
  <div v-else class="claire-app-base"><main class="welcome-page" :style="{ backgroundImage: `url(${safeBase}/image/background.png)` }">
    <section v-if="error" class="claire-error-panel">
      <h1 v-if="error.code" class="claire-error-title">{{ error.code }}</h1><p class="claire-error-subtitle">{{ error.title }}</p>
      <button v-if="data.page === 'app'" type="button" class="claire-error-btn" @click="load">Réessayer</button>
      <a v-else :href="`${safeBase}/`" class="claire-error-btn">Retour à l’accueil</a>
      <div v-if="error.details" class="claire-error-debug"><h3>Détails</h3><dl><template v-for="(value, key) in error.details" :key="key"><dt>{{ key }}</dt><dd><pre>{{ value }}</pre></dd></template></dl></div>
    </section>
    <section v-else-if="loading" id="claire-auth-status" class="claire-panel claire-is-centered" role="status"><div class="claire-spinner" /><h1>Connexion en cours...</h1><p>Redirection automatique</p></section>
    <section v-else id="claire-sso-panel" class="claire-panel"><h2>Bienvenue</h2><p>Pour continuer, veuillez vous authentifier via notre SSO.</p><a :href="`${safeBase}/auth/sso`" class="claire-sso-btn">Se connecter</a></section>
  </main></div>
</template>
