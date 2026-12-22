<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  Close,
  MagicStick,
  Microphone,
  Paperclip,
  Promotion,
  VideoPause,
} from '@element-plus/icons-vue'
import {
  IMAGE_DEFAULT_SIZE,
  IMAGE_PROVIDER_OPTIONS,
  IMAGE_SIZES,
  VIDEO_DURATIONS,
  VIDEO_PROVIDER_OPTIONS,
  VIDEO_RESOLUTIONS,
} from '../contentUtils'
import {
  MAX_REFS,
  refKey,
  refKindLabel,
  refLabel,
  type Ability,
  type ChatMode,
  type FastParamsState,
  type FastType,
  type SelectedReference,
} from '../chatUtils'

const props = withDefaults(
  defineProps<{
    modelValue: string
    mode: ChatMode
    useKnowledge: boolean
    autoRead: boolean
    fastType: FastType
    fastParams: FastParamsState
    selectedRefs: SelectedReference[]
    selectedAbility: Ability | null
    skillId: string | null
    skillName: string
    abilities?: Ability[]
    disabled?: boolean
    uploading?: boolean
    transcribing?: boolean
    recording?: boolean
    variant?: 'hero' | 'inline'
  }>(),
  {
    abilities: () => [],
    disabled: false,
    uploading: false,
    transcribing: false,
    recording: false,
    variant: 'inline',
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: string]
  'update:mode': [value: ChatMode]
  'update:useKnowledge': [value: boolean]
  'update:autoRead': [value: boolean]
  'update:fastType': [value: FastType]
  'update:fastParams': [value: FastParamsState]
  'open-ref': [tab?: 'document' | 'image' | 'brand' | 'product']
  'remove-ref': [key: string]
  'select-ability': [ability: Ability | null]
  'open-skill': []
  'clear-skill': []
  send: [text: string]
  'upload-file': [file: File]
  'toggle-voice': []
  stop: []
}>()

const fileInputRef = ref<HTMLInputElement | null>(null)
const recordingTick = ref(0)

const isFast = computed(() => props.mode === 'fast')
const imageSizes = computed(
  () => IMAGE_SIZES[props.fastParams.image.provider] ?? [IMAGE_DEFAULT_SIZE.azure],
)
const placeholder = computed(() => {
  if (isFast.value) {
    if (props.fastType === 'image') return '描述你想要的画面、风格、构图…'
    if (props.fastType === 'video') return '描述你想要的视频画面、镜头、节奏…'
    return '描述你想要的文章主题、要点或风格…'
  }
  return '输入消息，描述你想创作的内容…（Enter 发送，Shift + Enter 换行）'
})
const canSend = computed(() => props.modelValue.trim().length > 0 && !props.disabled)

function onModeChange(mode: ChatMode): void {
  if (mode !== props.mode) emit('update:mode', mode)
}

function onFastTypeChange(type: FastType): void {
  if (type !== props.fastType) emit('update:fastType', type)
}

function updateFastParams(patch: Partial<FastParamsState>): void {
  emit('update:fastParams', { ...props.fastParams, ...patch })
}

function updateImageParams(patch: Partial<FastParamsState['image']>): void {
  emit('update:fastParams', {
    ...props.fastParams,
    image: { ...props.fastParams.image, ...patch },
  })
}

function updateVideoParams(patch: Partial<FastParamsState['video']>): void {
  emit('update:fastParams', {
    ...props.fastParams,
    video: { ...props.fastParams.video, ...patch },
  })
}

function onImageProviderChange(provider: string): void {
  const sizes = IMAGE_SIZES[provider] ?? [IMAGE_DEFAULT_SIZE.azure]
  const current = props.fastParams.image.size
  updateImageParams({
    provider,
    size: sizes.includes(current) ? current : sizes[0],
  })
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Enter' && !event.shiftKey) {
    event.preventDefault()
    submit()
  }
}

function submit(): void {
  if (!canSend.value) return
  emit('send', props.modelValue)
}

function onFileChange(event: Event): void {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file) emit('upload-file', file)
}

function handleVoice(): void {
  recordingTick.value += 1
  emit('toggle-voice')
}
</script>

<template>
  <div class="composer" :class="[`is-${variant}`, { 'is-disabled': disabled }]">
    <div class="composer-top">
      <div class="mode-switch">
        <button type="button" class="mode-btn" :class="{ 'is-active': mode === 'agent' }" @click="onModeChange('agent')">
          Agent 模式
        </button>
        <button type="button" class="mode-btn" :class="{ 'is-active': mode === 'fast' }" @click="onModeChange('fast')">
          快速模式
        </button>
      </div>

      <template v-if="!isFast">
        <label class="inline-check">
          <el-checkbox :model-value="useKnowledge" :disabled="disabled" @update:model-value="(v: boolean) => emit('update:useKnowledge', Boolean(v))">
            知识库
          </el-checkbox>
        </label>
        <label class="inline-check">
          <el-checkbox :model-value="autoRead" :disabled="disabled" @update:model-value="(v: boolean) => emit('update:autoRead', Boolean(v))">
            自动朗读
          </el-checkbox>
        </label>
      </template>
      <template v-else>
        <div class="fast-types">
          <button type="button" class="fast-btn" :class="{ 'is-active': fastType === 'article' }" @click="onFastTypeChange('article')">
            文章
          </button>
          <button type="button" class="fast-btn" :class="{ 'is-active': fastType === 'image' }" @click="onFastTypeChange('image')">
            图片
          </button>
          <button type="button" class="fast-btn" :class="{ 'is-active': fastType === 'video' }" @click="onFastTypeChange('video')">
            视频
          </button>
        </div>
      </template>
    </div>

    <div v-if="variant === 'hero' && abilities.length > 0 && !isFast" class="ability-row">
      <button
        v-for="ability in abilities"
        :key="ability.id"
        type="button"
        class="ability-chip"
        :class="{ 'is-active': selectedAbility?.id === ability.id }"
        :disabled="disabled"
        @click="emit('select-ability', selectedAbility?.id === ability.id ? null : ability)"
      >
        {{ ability.label }}
      </button>
    </div>

    <div v-if="selectedRefs.length > 0" class="ref-row">
      <span v-for="ref in selectedRefs" :key="refKey(ref)" class="ref-chip">
        <span class="ref-kind">{{ refKindLabel(ref.kind) }}</span>
        <span class="ref-name">{{ refLabel(ref) }}</span>
        <button type="button" class="ref-remove" title="移除" @click="emit('remove-ref', refKey(ref))">
          <el-icon><Close /></el-icon>
        </button>
      </span>
    </div>

    <textarea
      :value="modelValue"
      class="composer-input"
      :rows="variant === 'hero' ? 4 : 3"
      :placeholder="placeholder"
      :disabled="disabled"
      @input="emit('update:modelValue', ($event.target as HTMLTextAreaElement).value)"
      @keydown="onKeydown"
    />

    <div v-if="isFast" class="fast-params">
      <template v-if="fastType === 'article'">
        <label class="param-field">
          <span class="param-label">模板标识（可选）</span>
          <el-input
            :model-value="fastParams.article.templateLabel"
            size="small"
            placeholder="如：深度长文"
            style="width: 150px"
            @update:model-value="(v: string) => updateFastParams({ article: { templateLabel: String(v) } })"
          />
        </label>
      </template>
      <template v-else-if="fastType === 'image'">
        <label class="param-field">
          <span class="param-label">模型</span>
          <el-select
            :model-value="fastParams.image.provider"
            size="small"
            style="width: 150px"
            @update:model-value="(v: string) => onImageProviderChange(String(v))"
          >
            <el-option v-for="opt in IMAGE_PROVIDER_OPTIONS" :key="opt.value" :label="opt.label" :value="opt.value" />
          </el-select>
        </label>
        <label class="param-field">
          <span class="param-label">尺寸</span>
          <el-select
            :model-value="fastParams.image.size"
            size="small"
            style="width: 140px"
            @update:model-value="(v: string) => updateImageParams({ size: String(v) })"
          >
            <el-option v-for="size in imageSizes" :key="size" :label="size" :value="size" />
          </el-select>
        </label>
      </template>
      <template v-else>
        <label class="param-field">
          <span class="param-label">模型</span>
          <el-select
            :model-value="fastParams.video.provider"
            size="small"
            style="width: 140px"
            @update:model-value="(v: string) => updateVideoParams({ provider: String(v) })"
          >
            <el-option v-for="opt in VIDEO_PROVIDER_OPTIONS" :key="opt.value" :label="opt.label" :value="opt.value" />
          </el-select>
        </label>
        <label class="param-field">
          <span class="param-label">分辨率</span>
          <el-select
            :model-value="fastParams.video.resolution"
            size="small"
            style="width: 100px"
            @update:model-value="(v: string) => updateVideoParams({ resolution: String(v) })"
          >
            <el-option v-for="res in VIDEO_RESOLUTIONS" :key="res" :label="res" :value="res" />
          </el-select>
        </label>
        <label class="param-field">
          <span class="param-label">时长</span>
          <el-select
            :model-value="fastParams.video.duration"
            size="small"
            style="width: 90px"
            @update:model-value="(v: string | number) => updateVideoParams({ duration: Number(v) || 5 })"
          >
            <el-option v-for="d in VIDEO_DURATIONS" :key="d" :label="`${d}s`" :value="d" />
          </el-select>
        </label>
        <el-checkbox
          :model-value="fastParams.video.enableAudio"
          size="small"
          @update:model-value="(v: boolean) => updateVideoParams({ enableAudio: Boolean(v) })"
        >
          音频
        </el-checkbox>
      </template>
    </div>

    <div class="composer-bottom">
      <div class="composer-tools">
        <el-button
          size="small"
          :icon="Paperclip"
          :disabled="disabled || uploading"
          :loading="uploading"
          @click="fileInputRef?.click()"
        >
          上传文件
        </el-button>
        <input ref="fileInputRef" type="file" class="hidden-input" @change="onFileChange" />
        <el-button
          size="small"
          :icon="MagicStick"
          :disabled="disabled"
          @click="emit('open-skill')"
        >
          {{ skillName ? `技能：${skillName}` : '技能' }}
        </el-button>
        <el-button v-if="skillId" link type="danger" size="small" @click="emit('clear-skill')">清除</el-button>
        <el-button size="small" :disabled="disabled" @click="emit('open-ref')">
          参考（{{ selectedRefs.length }}/{{ MAX_REFS }}）
        </el-button>
        <el-button
          size="small"
          :icon="Microphone"
          :disabled="disabled || transcribing"
          :loading="recording || transcribing"
          :class="{ 'is-recording': recording }"
          @click="handleVoice"
        >
          {{ recording ? '停止录音' : transcribing ? '识别中…' : '语音' }}
        </el-button>
      </div>
      <div class="composer-send">
        <span v-if="selectedAbility" class="ability-badge">{{ selectedAbility.label }}</span>
        <el-button v-if="disabled" type="danger" plain :icon="VideoPause" @click="emit('stop')">停止生成</el-button>
        <el-button v-else type="primary" :icon="Promotion" :disabled="!canSend" @click="submit">发送</el-button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.composer {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-4);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.composer.is-hero {
  padding: var(--space-5);
}

.composer-top {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.mode-switch {
  display: inline-flex;
  padding: 2px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.mode-btn {
  padding: 4px 11px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.mode-btn.is-active {
  color: var(--primary-deep);
  background: var(--panel);
  box-shadow: var(--shadow-card);
}

.inline-check {
  display: inline-flex;
  align-items: center;
}

.fast-types {
  display: inline-flex;
  gap: var(--space-1);
}

.fast-btn {
  padding: 3px 10px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.fast-btn.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.ability-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.ability-chip {
  padding: 4px 11px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.ability-chip.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.ref-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.ref-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 220px;
  padding: 2px 6px 2px 8px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  background: var(--primary-soft);
  border: 1px solid var(--primary);
  border-radius: var(--radius-pill);
}

.ref-kind {
  flex-shrink: 0;
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
}

.ref-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ref-remove {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 16px;
  height: 16px;
  padding: 0;
  color: var(--muted);
  font-size: 10px;
  background: transparent;
  border: 0;
  cursor: pointer;
}

.ref-remove:hover {
  color: var(--red);
}

.composer-input {
  width: 100%;
  padding: var(--space-3) var(--space-4);
  color: var(--text);
  font-family: inherit;
  font-size: var(--font-size-sm);
  line-height: 1.6;
  resize: none;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
  outline: none;
}

.composer-input:focus {
  background: var(--panel);
  border-color: var(--primary);
  box-shadow: var(--shadow-focus);
}

.composer-input::placeholder {
  color: var(--muted);
}

.fast-params {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
  padding: var(--space-3);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.param-field {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

.param-label {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.composer-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.composer-tools {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.composer-tools :deep(.el-button + .el-button) {
  margin-left: 0;
}

.composer-send {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.ability-badge {
  padding: 2px 8px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: var(--radius-pill);
}

.hidden-input {
  display: none;
}

.is-recording {
  color: var(--red);
  border-color: var(--red);
}
</style>
