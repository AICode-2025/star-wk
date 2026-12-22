<script setup lang="ts">
import { ref, watch } from 'vue'
import { MagicStick, Refresh } from '@element-plus/icons-vue'
import { contentFlowErrorText, listSkills, type SkillItem } from '@/api/content-flow'
import ListErrorBar from '@/components/ListErrorBar.vue'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    contentType?: string
    selectedId?: string | null
  }>(),
  { contentType: undefined, selectedId: null },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  select: [skill: SkillItem]
}>()

const loading = ref(false)
const error = ref('')
const skills = ref<SkillItem[]>([])
const loaded = ref(false)

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listSkills(props.contentType ? { content_type: props.contentType } : undefined)
    skills.value = res.items
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载技能失败')
  } finally {
    loading.value = false
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open && !loaded.value) void load()
  },
)

function pick(skill: SkillItem): void {
  emit('select', skill)
  emit('update:modelValue', false)
}

function clear(): void {
  emit('select', { id: '', slug: '', name: '', content_types: [], platforms: [] })
  emit('update:modelValue', false)
}
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="选择技能"
    width="640px"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <ListErrorBar v-if="error" :message="error" :loading="loading" @retry="load" />
    <div v-loading="loading" class="skill-body">
      <div v-if="!loading && skills.length === 0 && !error" class="skill-empty">
        <el-empty description="暂无可用技能" :image-size="70" />
      </div>
      <div v-else class="skill-grid">
        <button
          v-for="skill in skills"
          :key="skill.id"
          type="button"
          class="skill-card"
          :class="{ 'is-active': skill.id === selectedId }"
          @click="pick(skill)"
        >
          <span class="skill-icon"><el-icon><MagicStick /></el-icon></span>
          <span class="skill-main">
            <span class="skill-name">
              {{ skill.name }}
              <span v-if="skill.recommended" class="skill-rec">推荐</span>
            </span>
            <span class="skill-desc">{{ skill.description || '暂无描述' }}</span>
            <span class="skill-tags">
              <span v-for="tag in skill.content_types" :key="tag" class="skill-tag">{{ tag }}</span>
            </span>
          </span>
        </button>
      </div>
    </div>
    <template #footer>
      <el-button v-if="selectedId" :icon="Refresh" @click="clear">不使用技能</el-button>
      <el-button @click="emit('update:modelValue', false)">关闭</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.skill-body {
  min-height: 180px;
  max-height: 56vh;
  overflow-y: auto;
}

.skill-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-3);
}

.skill-card {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  padding: var(--space-4);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.skill-card:hover,
.skill-card.is-active {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.skill-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 30px;
  height: 30px;
  color: var(--primary-deep);
  font-size: 15px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.skill-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.skill-name {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.skill-rec {
  padding: 0 6px;
  color: var(--amber-deep);
  font-size: var(--font-size-2xs);
  background: var(--amber-soft);
  border-radius: var(--radius-pill);
}

.skill-desc {
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.skill-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.skill-tag {
  padding: 1px 6px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

@media (max-width: 900px) {
  .skill-grid {
    grid-template-columns: 1fr;
  }
}
</style>
