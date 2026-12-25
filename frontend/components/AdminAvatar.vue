<script setup lang="ts">
import { ref, watch } from 'vue'
import type { SessionClient } from '../services/session-client'
import ClaireIcon from './ClaireIcon.vue'

const props = defineProps<{ client: Pick<SessionClient, 'request'>; id?: string | null }>()
const emit = defineEmits<{ expired: [] }>()
const src = ref('')
const failed = ref(false)

watch(() => props.id, async (id, _, cleanup) => {
  failed.value = false
  if (!id) return
  const controller = new AbortController()
  const { signal } = controller
  cleanup(() => {
    controller.abort()
    if (src.value) URL.revokeObjectURL(src.value)
    src.value = ''
  })
  try {
    const response = await props.client.request(`/admin/avatars/${encodeURIComponent(id)}`, { cache: 'no-store', signal })
    if (signal.aborted) return
    if ([401, 403].includes(response.status)) return emit('expired')
    if (!response.ok) throw new Error()
    const blob = await response.blob()
    if (!signal.aborted) src.value = URL.createObjectURL(blob)
  } catch {
    if (!signal.aborted) failed.value = true
  }
}, { immediate: true })
</script>

<template>
  <img v-if="src && !failed" :src="src" alt="" @error="failed = true">
  <ClaireIcon v-else name="user" :title="failed ? 'Aperçu indisponible' : undefined" />
</template>
