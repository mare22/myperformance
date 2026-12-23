<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBarcodeQuery, type FoodRow } from '../../../api/nutrition'
import { MpAlert, MpButton, MpCard, MpEmpty, MpField, MpInput, MpInputGroup, MpRow, MpSkeletonRow } from '../../../components/ui'
import { kcal as fmtKcal } from '../../../lib/format'
import { usePantryWords } from './pantry'

/**
 * "Barkod": a food by the number on its package - typed (8 or 13 digits; 4-14 accepted), or read
 * by the camera where the browser has the native BarcodeDetector (no third-party script, nothing
 * loaded from another site; the camera button is not there elsewhere, nor where the page may not
 * use the camera). The API answers the user's own food first, then the shared catalogue (Open
 * Food Facts products, USDA), and a 404 when nothing has it: then "Nova namirnica" with the code.
 * The parent decides what a found food does (the add flow opens its portion step, the pantry its
 * page).
 */
const emit = defineEmits<{ found: [food: FoodRow]; create: [barcode: string]; back: [] }>()
defineProps<{ backLabel?: string }>()
const { t } = useI18n()
const words = usePantryWords()

const typed = ref('')
const asked = ref<string | null>(null)
const query = useBarcodeQuery(asked)
const digits = computed(() => typed.value.replace(/\D+/g, ''))
const valid = computed(() => /^\d{4,14}$/.test(digits.value))
const root = ref<HTMLElement | null>(null)

onMounted(async () => {
  await nextTick()
  root.value?.querySelector('input')?.focus({ preventScroll: true })
})

function lookUp(): void {
  if (!valid.value) return
  asked.value = digits.value
}
const result = computed(() => (asked.value !== null && !query.isFetching.value ? query.data.value : undefined))
watch(result, (r) => {
  if (r) emit('found', r.food)
})
const notFound = computed(() => asked.value !== null && !query.isFetching.value && query.data.value === null)

// ---- camera (native BarcodeDetector only) -------------------------------------------------------------

interface DetectedBarcode {
  rawValue: string
}
interface BarcodeDetectorLike {
  detect(source: HTMLVideoElement): Promise<DetectedBarcode[]>
}
type DetectorClass = { new (options?: { formats?: string[] }): BarcodeDetectorLike; getSupportedFormats?: () => Promise<string[]> }
type PolicyDoc = Document & { permissionsPolicy?: { allowsFeature(f: string): boolean }; featurePolicy?: { allowsFeature(f: string): boolean } }

const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e']

function detectorClass(): DetectorClass | null {
  if (typeof window === 'undefined') return null
  const cls = (window as unknown as { BarcodeDetector?: DetectorClass }).BarcodeDetector
  if (!cls || !navigator.mediaDevices?.getUserMedia) return null
  const policy = (document as PolicyDoc).permissionsPolicy ?? (document as PolicyDoc).featurePolicy
  if (policy && !policy.allowsFeature('camera')) return null
  return cls
}
const canScan = detectorClass() !== null
const scanning = ref(false)
const cameraError = ref(false)
const video = ref<HTMLVideoElement | null>(null)
let stream: MediaStream | null = null
let timer: ReturnType<typeof setTimeout> | undefined

async function startCamera(): Promise<void> {
  const Detector = detectorClass()
  if (!Detector) return
  cameraError.value = false
  try {
    const supported = (await Detector.getSupportedFormats?.()) ?? FORMATS
    const formats = FORMATS.filter((f) => supported.includes(f))
    const detector = new Detector(formats.length ? { formats } : undefined)
    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false })
    scanning.value = true
    await nextTick()
    if (!video.value) throw new Error('no video element')
    video.value.srcObject = stream
    await video.value.play()
    const tick = async (): Promise<void> => {
      if (!scanning.value || !video.value) return
      try {
        const codes = await detector.detect(video.value)
        const code = codes.map((c) => c.rawValue.replace(/\D+/g, '')).find((c) => /^\d{4,14}$/.test(c))
        if (code) {
          stopCamera()
          typed.value = code
          lookUp()
          return
        }
      } catch {
        // a frame that could not be read; try the next one
      }
      timer = setTimeout(() => void tick(), 250)
    }
    void tick()
  } catch {
    stopCamera()
    cameraError.value = true
  }
}
function stopCamera(): void {
  scanning.value = false
  clearTimeout(timer)
  stream?.getTracks().forEach((track) => track.stop())
  stream = null
}
onBeforeUnmount(stopCamera)

const foundSub = computed(() => {
  const f = result.value?.food
  if (!f) return undefined
  return [f.brand, f.own ? t('nutrition.barcode.own') : words.dataset(f.provenance)].filter(Boolean).join(' · ')
})
</script>

<template>
  <div ref="root" class="flex flex-col gap-3">
    <MpField :label="t('nutrition.barcode.label')" :hint="t('nutrition.barcode.hint')">
      <MpInputGroup icon="regular-barcode" size="lg" tone="kcal">
        <MpInput
          v-model="typed"
          size="lg"
          inputmode="numeric"
          autocomplete="off"
          enterkeyhint="search"
          maxlength="20"
          :placeholder="t('nutrition.barcode.placeholder')"
          @keydown.enter.prevent="lookUp"
        />
      </MpInputGroup>
    </MpField>
    <div class="grid grid-cols-1 gap-2" :class="canScan ? 'sm:grid-cols-2' : ''">
      <MpButton variant="primary" size="lg" block icon="regular-magnifying-glass" :disabled="!valid" :loading="query.isFetching.value" @click="lookUp">{{ t('nutrition.barcode.find') }}</MpButton>
      <MpButton v-if="canScan && !scanning" variant="secondary" size="lg" block icon="regular-camera" @click="startCamera">{{ t('nutrition.barcode.scan') }}</MpButton>
      <MpButton v-else-if="canScan" variant="secondary" size="lg" block icon="regular-x" @click="stopCamera">{{ t('nutrition.barcode.stopScan') }}</MpButton>
    </div>
    <MpCard v-if="scanning" :title="t('nutrition.barcode.scanning')" icon="duotone-barcode" tone="kcal" size="sm">
      <video ref="video" class="block w-full" playsinline muted :aria-label="t('nutrition.barcode.scanning')" />
    </MpCard>
    <MpAlert v-if="cameraError" tone="info" variant="compact" :text="t('nutrition.barcode.cameraError')" />

    <div v-if="query.isFetching.value" aria-busy="true"><MpSkeletonRow /></div>
    <MpEmpty v-else-if="notFound" size="sm" variant="dashed" icon="duotone-barcode" tone="kcal" :title="t('nutrition.barcode.notFound', { code: asked })" :text="t('nutrition.barcode.notFoundText')">
      <template #actions>
        <MpButton variant="secondary" icon="regular-plus-circle" @click="emit('create', asked ?? digits)">{{ t('nutrition.barcode.create') }}</MpButton>
      </template>
    </MpEmpty>
    <MpAlert v-else-if="query.isError.value" tone="watch" variant="compact" :text="t('nutrition.error.text')" />
    <MpRow
      v-else-if="result"
      as="button"
      :title="result.food.name"
      :sub="foundSub"
      icon="duotone-barcode"
      tone="kcal"
      :trailing="result.food.per_100g.kcal === null ? null : fmtKcal(result.food.per_100g.kcal)"
      trailing-unit="kcal"
      :trailing-sub="t('nutrition.pantry.per100')"
      @click="emit('found', result.food)"
    />
    <MpButton v-if="backLabel" variant="ghost" icon="regular-caret-left" @click="emit('back')">{{ backLabel }}</MpButton>
  </div>
</template>
