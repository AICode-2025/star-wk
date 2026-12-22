<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { MagicStick } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  listSkills,
  type ModelInfo,
  type ReferenceConfig,
  type SkillItem,
} from '@/api/content-flow'
import {
  IMAGE_DEFAULT_SIZE,
  IMAGE_PROVIDER_OPTIONS,
  IMAGE_SIZES,
  VIDEO_DURATIONS,
  VIDEO_PROVIDER_OPTIONS,
  VIDEO_RESOLUTIONS,
  llmProviderLabel,
} from '../contentUtils'
import type { GenContentType, GenerationConfig, RefImage } from '../genConfig'
import ContentReferenceSelector from './ContentReferenceSelector.vue'
import ContentSkillPicker from './ContentSkillPicker.vue'
import ContentRefImageList from './ContentRefImageList.vue'

const props = withDefaults(
  defineProps<{
    type: GenContentType
    modelValue: GenerationConfig
    models?: ModelInfo[]
  }>(),
  { models: () => [] },
)

const emit = defineEmits<{
  'update:modelValue': [value: GenerationConfig]
}>()

const skillPickerOpen = ref(false)
const skills = ref<SkillItem[]>([])
const skillsError = ref('')

const skillName = computed(() => {
  if (!props.modelValue.skillId) return ''
  const found = skills.value.find((item) => item.id === props.modelValue.skillId)
  return found?.name || props.modelValue.skillId
})

const modelOptions = computed(() =>
  props.models.map((item) => ({
    value: `${item.provider}|${item.model}`,
    label: `${llmProviderLabel(item.provider)} · ${item.model}`,
  })),
)

const imageSizes = computed(
  () => IMAGE_SIZES[props.modelValue.provider || 'azure'] ?? [IMAGE_DEFAULT_SIZE.azure],
)

watch(
  () => props.modelValue.provider,
  (provider) => {
    if (props.type !== 'image' || !provider) return
    const sizes = IMAGE_SIZES[provider] ?? [IMAGE_DEFAULT_SIZE.azure]
    if (!props.modelValue.size || !sizes.includes(props.modelValue.size)) {
      update({ size: sizes[0] })
    }
  },
)

async function loadSkills(): Promise<void> {
  try {
    const res = await listSkills({ content_type: props.type })
    skills.value = res.items
  } catch (err) {
    skillsError.value = contentFlowErrorText(err, '技能列表加载失败')
  }
}

function update(patch: Partial<GenerationConfig>): void {
  emit('update:modelValue', { ...props.modelValue, ...patch })
}

function selectSkill(skill: SkillItem): void {
  update({ skillId: skill.id || null })
}

onMounted(() => {
  void loadSkills()
})
</script>

<template>
  <div class="gen-config">
    <div class="field">
      <label class="field-label">提示词 <span class="required">*</span></label>
      <el-input
        :model-value="modelValue.prompt"
        type="textarea"
        :rows="5"
        placeholder="描述你想生成的内容主题、风格、要点……"
        @update:model-value="(value: string) => update({ prompt: value })"
      />
    </div>

    <div class="field">
      <label class="field-label">参考内容</label>
      <ContentReferenceSelector
        :model-value="modelValue.reference"
        @update:model-value="(value: ReferenceConfig) => update({ reference: value })"
      />
    </div>

    <div class="field">
      <label class="field-label">技能预设</label>
      <div class="skill-row">
        <el-button :icon="MagicStick" @click="skillPickerOpen = true">
          {{ skillName ? `已选：${skillName}` : '选择技能' }}
        </el-button>
        <el-button v-if="modelValue.skillId" link type="danger" @click="update({ skillId: null })">
          清除
        </el-button>
        <span v-if="skillsError" class="field-error">{{ skillsError }}</span>
      </div>
    </div>

    <template v-if="type === 'article'">
      <div class="field-grid">
        <div class="field">
          <label class="field-label">对话模型</label>
          <el-select
            :model-value="modelValue.modelKey || ''"
            placeholder="选择模型"
            clearable
            filterable
            style="width: 100%"
            @update:model-value="(value: unknown) => update({ modelKey: String(value ?? '') })"
          >
            <el-option
              v-for="option in modelOptions"
              :key="option.value"
              :label="option.label"
              :value="option.value"
            />
          </el-select>
        </div>
        <div class="field">
          <label class="field-label">内容形态</label>
          <el-checkbox
            :model-value="!!modelValue.mixed"
            @update:model-value="(value: boolean) => update({ mixed: Boolean(value) })"
          >
            图文混编（正文内嵌配图）
          </el-checkbox>
        </div>
      </div>
    </template>

    <template v-if="type === 'image'">
      <div class="field-grid">
        <div class="field">
          <label class="field-label">模型</label>
          <el-select
            :model-value="modelValue.provider || 'azure'"
            style="width: 100%"
            @update:model-value="(value: string) => update({ provider: String(value) })"
          >
            <el-option
              v-for="option in IMAGE_PROVIDER_OPTIONS"
              :key="option.value"
              :label="option.label"
              :value="option.value"
            />
          </el-select>
        </div>
        <div class="field">
          <label class="field-label">尺寸</label>
          <el-select
            :model-value="modelValue.size || imageSizes[0]"
            style="width: 100%"
            @update:model-value="(value: string) => update({ size: String(value) })"
          >
            <el-option v-for="size in imageSizes" :key="size" :label="size" :value="size" />
          </el-select>
        </div>
        <div class="field">
          <label class="field-label">生成张数（1–9）</label>
          <el-input-number
            :model-value="modelValue.count ?? 1"
            :min="1"
            :max="9"
            style="width: 100%"
            @update:model-value="(value: number | undefined) => update({ count: Number(value) || 1 })"
          />
        </div>
        <div class="field">
          <label class="field-label">发布形态</label>
          <el-checkbox
            :model-value="!!modelValue.asDynamic"
            @update:model-value="(value: boolean) => update({ asDynamic: Boolean(value) })"
          >
            生成图文动态（多图 + 文案）
          </el-checkbox>
        </div>
      </div>
      <div class="field">
        <label class="field-label">参考图（最多 4 张）</label>
        <ContentRefImageList
          :model-value="modelValue.refImages ?? []"
          :max="4"
          @update:model-value="(value: RefImage[]) => update({ refImages: value })"
        />
      </div>
    </template>

    <template v-if="type === 'video'">
      <div class="field-grid">
        <div class="field">
          <label class="field-label">模型</label>
          <el-select
            :model-value="modelValue.provider || 'doubao'"
            style="width: 100%"
            @update:model-value="(value: string) => update({ provider: String(value) })"
          >
            <el-option
              v-for="option in VIDEO_PROVIDER_OPTIONS"
              :key="option.value"
              :label="option.label"
              :value="option.value"
            />
          </el-select>
        </div>
        <div class="field">
          <label class="field-label">分辨率</label>
          <el-select
            :model-value="modelValue.resolution || '720p'"
            style="width: 100%"
            @update:model-value="(value: string) => update({ resolution: String(value) })"
          >
            <el-option v-for="res in VIDEO_RESOLUTIONS" :key="res" :label="res" :value="res" />
          </el-select>
        </div>
        <div class="field">
          <label class="field-label">时长（秒）</label>
          <el-select
            :model-value="modelValue.duration ?? 5"
            style="width: 100%"
            @update:model-value="(value: number | undefined) => update({ duration: Number(value) || 5 })"
          >
            <el-option v-for="d in VIDEO_DURATIONS" :key="d" :label="`${d} 秒`" :value="d" />
          </el-select>
        </div>
        <div class="field">
          <label class="field-label">音频</label>
          <el-checkbox
            :model-value="modelValue.enableAudio !== false"
            @update:model-value="(value: boolean) => update({ enableAudio: Boolean(value) })"
          >
            生成背景音 / 音效
          </el-checkbox>
        </div>
      </div>
      <div class="field-grid">
        <div class="field">
          <label class="field-label">首帧参考图</label>
          <ContentRefImageList
            :model-value="modelValue.firstFrame ?? []"
            :max="1"
            @update:model-value="(value: RefImage[]) => update({ firstFrame: value })"
          />
        </div>
        <div class="field">
          <label class="field-label">尾帧参考图（可选）</label>
          <ContentRefImageList
            :model-value="modelValue.lastFrame ?? []"
            :max="1"
            @update:model-value="(value: RefImage[]) => update({ lastFrame: value })"
          />
        </div>
      </div>
    </template>

    <ContentSkillPicker
      v-model="skillPickerOpen"
      :content-type="type"
      :selected-id="modelValue.skillId"
      @select="selectSkill"
    />
  </div>
</template>

<style scoped>
.gen-config {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  min-width: 0;
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.required {
  color: var(--red);
}

.field-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-4);
}

.skill-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.field-error {
  color: var(--red);
  font-size: var(--font-size-xs);
}

@media (max-width: 900px) {
  .field-grid {
    grid-template-columns: 1fr;
  }
}
</style>
