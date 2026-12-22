<script setup lang="ts">
import { ref } from 'vue'

const props = withDefaults(
  defineProps<{
    modelValue: string[]
    placeholder?: string
    maxTags?: number
    disabled?: boolean
  }>(),
  { placeholder: '输入后按回车添加标签', maxTags: undefined, disabled: false },
)

const emit = defineEmits<{
  'update:modelValue': [value: string[]]
}>()

const draft = ref('')

function commit(raw: string): void {
  const text = raw.trim()
  if (!text) return
  if (props.maxTags !== undefined && props.modelValue.length >= props.maxTags) return
  if (props.modelValue.includes(text)) {
    draft.value = ''
    return
  }
  emit('update:modelValue', [...props.modelValue, text])
  draft.value = ''
}

function removeAt(index: number): void {
  emit(
    'update:modelValue',
    props.modelValue.filter((_, i) => i !== index),
  )
}

function onKeydown(event: Event): void {
  const keyboard = event as KeyboardEvent
  if (keyboard.key === 'Enter') {
    event.preventDefault()
    commit(draft.value)
    return
  }
  if (keyboard.key === 'Backspace' && draft.value === '' && props.modelValue.length > 0) {
    event.preventDefault()
    removeAt(props.modelValue.length - 1)
  }
}

function onBlur(): void {
  if (draft.value.trim()) commit(draft.value)
}
</script>

<template>
  <div class="tag-input" :class="{ 'is-disabled': disabled }">
    <el-tag
      v-for="(tag, index) in modelValue"
      :key="`${tag}-${index}`"
      closable
      :disable-transitions="true"
      class="tag-item"
      @close="removeAt(index)"
    >
      {{ tag }}
    </el-tag>
    <input
      v-model="draft"
      type="text"
      class="tag-field"
      :placeholder="modelValue.length === 0 ? placeholder : ''"
      :disabled="disabled || (maxTags !== undefined && modelValue.length >= maxTags)"
      @keydown="onKeydown"
      @blur="onBlur"
    />
  </div>
</template>

<style scoped>
.tag-input {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  width: 100%;
  min-height: 34px;
  padding: 3px 8px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
}

.tag-input:focus-within {
  border-color: var(--primary);
  box-shadow: var(--shadow-focus);
}

.tag-input.is-disabled {
  background: var(--panel-2);
  opacity: 0.75;
}

.tag-item {
  max-width: 100%;
}

.tag-field {
  flex: 1;
  min-width: 120px;
  padding: 3px 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  outline: none;
}

.tag-field::placeholder {
  color: var(--muted);
}
</style>
