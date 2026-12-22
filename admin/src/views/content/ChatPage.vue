<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  ArrowLeft,
  ChatDotRound,
  Clock,
  Close,
  CopyDocument,
  Delete,
  Download,
  Headset,
  Plus,
  Promotion,
  Refresh,
  VideoPlay,
} from '@element-plus/icons-vue'
import {
  ContentFlowError,
  contentFlowErrorText,
  contentFlowFetchStream,
  createChatSession,
  deleteChatSession,
  downloadDocument,
  fetchContentBlob,
  generateArticle,
  generateImage,
  generateTts,
  generateVideo,
  listChatMessages,
  listChatSessions,
  listSkills,
  transcribeAudio,
  uploadChatFile,
  type ChatMessage,
  type ChatSession,
  type ExportResult,
  type GenerationResult,
  type SkillItem,
  type UploadResult,
} from '@/api/content-flow'
import {
  DEFAULT_FAST_PARAMS,
  MAX_REFS,
  agentAbilities,
  buildMessageText,
  fastAbilities,
  inspirationPrompts,
  quickTools,
  refKey,
  toDisplayRefs,
  toReferenceConfig,
  toReferencePayload,
  type Ability,
  type ChatMode,
  type FastParamsState,
  type FastType,
  type ReferenceChip,
  type SelectedReference,
} from './chatUtils'
import ChatComposer from './components/ChatComposer.vue'
import ChatReferenceDialog from './components/ChatReferenceDialog.vue'
import ContentSkillPicker from './components/ContentSkillPicker.vue'
import ContentMarkdown from './components/ContentMarkdown.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'

interface SSEDonePayload {
  id?: string
  session_id?: string
  user_id?: string
  role?: string
  content?: string
  content_type?: ChatMessage['content_type']
  attachments?: unknown[] | null
  token_count?: number | null
  context_chunks?: ChatMessage['context_chunks']
  tts_audio_url?: string | null
  generation_results?: GenerationResult[] | null
  export_results?: ExportResult[] | null
  upload_results?: UploadResult[] | null
  created_at?: string
}

const route = useRoute()
const router = useRouter()
const currentSessionId = computed(() =>
  route.params.sessionId ? String(route.params.sessionId) : '',
)

const sessions = ref<ChatSession[]>([])
const sessionsLoading = ref(false)
const sessionsError = ref('')
const sessionsLoaded = ref(false)
const sessionsDrawerOpen = ref(false)

const messages = ref<ChatMessage[]>([])
const messagesLoading = ref(false)
const messagesError = ref('')

const mode = ref<ChatMode>('agent')
const useKnowledge = ref(true)
const autoRead = ref(false)
const fastType = ref<FastType>('article')
const fastParams = ref<FastParamsState>({ ...DEFAULT_FAST_PARAMS, article: { ...DEFAULT_FAST_PARAMS.article }, image: { ...DEFAULT_FAST_PARAMS.image }, video: { ...DEFAULT_FAST_PARAMS.video } })
const inputText = ref('')

const selectedRefs = ref<SelectedReference[]>([])
const refDialogOpen = ref(false)
const refInitTab = ref<'document' | 'image' | 'brand' | 'product'>('document')
const selectedAbility = ref<Ability | null>(null)
const skillId = ref<string | null>(null)
const skills = ref<SkillItem[]>([])
const skillPickerOpen = ref(false)

const streaming = ref(false)
const streamContent = ref('')
const streamGenerations = ref<GenerationResult[]>([])
const streamExports = ref<ExportResult[]>([])
const streamContext = ref<ChatMessage['context_chunks']>(null)
const sendError = ref('')
let abortController: AbortController | null = null

const fileUploading = ref(false)
const recording = ref(false)
const transcribing = ref(false)
let mediaRecorder: MediaRecorder | null = null
let mediaStream: MediaStream | null = null
let recordedChunks: Blob[] = []

const expandedContext = ref<Record<string, boolean>>({})
const mediaPreview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)
const docPreview = ref<{ url: string; fileName: string; fileType?: string; title?: string } | null>(null)
const docPreviewLoading = ref('')
const ttsLoadingId = ref('')
const autoPlayMsgId = ref<string | null>(null)

const currentSession = computed(() => sessions.value.find((s) => s.id === currentSessionId.value))
const title = computed(() => currentSession.value?.title?.trim() || '新对话')
const isEmpty = computed(() => messages.value.length === 0 && !streaming.value && !transcribing.value)
const showHero = computed(() => !currentSessionId.value && isEmpty.value)
const abilities = computed(() => (mode.value === 'agent' ? agentAbilities : fastAbilities))
const skillName = computed(() => {
  if (!skillId.value) return ''
  return skills.value.find((s) => s.id === skillId.value)?.name || skillId.value
})

function stopStreaming(): void {
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function appendAssistantFromDone(
  done: SSEDonePayload | null,
  sid: string,
  fallbackContent: string,
  contextChunks: ChatMessage['context_chunks'],
): ChatMessage {
  const streamText = streamContent.value
  const genResults = streamGenerations.value.length > 0 ? [...streamGenerations.value] : null
  const exportResults = streamExports.value.length > 0 ? [...streamExports.value] : null
  if (done && done.role === 'assistant') {
    const useStream = !done.content?.trim() && Boolean(fallbackContent.trim())
    return {
      id: done.id ?? `local-assistant-${Date.now()}`,
      session_id: done.session_id ?? sid,
      user_id: done.user_id ?? '',
      role: 'assistant',
      content: useStream ? fallbackContent : done.content ?? fallbackContent,
      content_type: done.content_type ?? 'text',
      attachments: done.attachments ?? null,
      token_count: done.token_count ?? null,
      context_chunks: done.context_chunks ?? contextChunks,
      tts_audio_url: done.tts_audio_url ?? null,
      generation_results: genResults ?? done.generation_results ?? null,
      export_results: exportResults ?? done.export_results ?? null,
      upload_results: done.upload_results ?? null,
      created_at: done.created_at ?? new Date().toISOString(),
    }
  }
  const partial = done ?? {}
  return {
    id: partial.id ?? `local-assistant-${Date.now()}`,
    session_id: partial.session_id ?? sid,
    user_id: partial.user_id ?? '',
    role: 'assistant',
    content: partial.content ?? streamText ?? fallbackContent,
    content_type: partial.content_type ?? 'text',
    attachments: partial.attachments ?? null,
    token_count: partial.token_count ?? null,
    context_chunks: partial.context_chunks ?? contextChunks,
    tts_audio_url: partial.tts_audio_url ?? null,
    generation_results: genResults ?? partial.generation_results ?? null,
    export_results: exportResults ?? partial.export_results ?? null,
    upload_results: partial.upload_results ?? null,
    created_at: partial.created_at ?? new Date().toISOString(),
  }
}

async function loadSessions(): Promise<void> {
  sessionsLoading.value = true
  sessionsError.value = ''
  try {
    const res = await listChatSessions({ page: 1, page_size: 100 })
    sessions.value = res.items
    sessionsLoaded.value = true
  } catch (err) {
    sessionsError.value = contentFlowErrorText(err, '加载历史会话失败')
  } finally {
    sessionsLoading.value = false
  }
}

async function loadMessages(sid: string): Promise<void> {
  if (!sid) {
    messages.value = []
    return
  }
  messagesLoading.value = true
  messagesError.value = ''
  try {
    messages.value = await listChatMessages(sid)
  } catch (err) {
    messagesError.value = contentFlowErrorText(err, '加载对话记录失败')
  } finally {
    messagesLoading.value = false
  }
}

async function loadSkills(): Promise<void> {
  try {
    const res = await listSkills()
    skills.value = res.items
  } catch {
    skills.value = []
  }
}

async function createSession(titleText: string): Promise<ChatSession> {
  const created = await createChatSession({ title: titleText })
  sessions.value = [created, ...sessions.value.filter((s) => s.id !== created.id)]
  await router.push(`/content-creation/chat/${created.id}`)
  return created
}

function newChat(): void {
  stopStreaming()
  streaming.value = false
  streamContent.value = ''
  sendError.value = ''
  messages.value = []
  void router.push('/content-creation/chat')
}

function selectSession(sid: string): void {
  sessionsDrawerOpen.value = false
  if (sid === currentSessionId.value) return
  stopStreaming()
  streaming.value = false
  streamContent.value = ''
  sendError.value = ''
  void router.push(`/content-creation/chat/${sid}`)
}

async function handleDeleteSession(session: ChatSession): Promise<void> {
  try {
    await ElMessageBox.confirm(`确定删除会话「${session.title || '未命名对话'}」吗？删除后聊天记录无法恢复。`, '删除会话', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  try {
    await deleteChatSession(session.id)
    sessions.value = sessions.value.filter((s) => s.id !== session.id)
    ElMessage.success('会话已删除')
    if (session.id === currentSessionId.value) newChat()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  }
}

function handleModeChange(next: ChatMode): void {
  mode.value = next
  if (next === 'fast') {
    useKnowledge.value = false
    autoRead.value = false
    if (fastType.value !== 'article') {
      selectedRefs.value = selectedRefs.value.filter((ref) => ref.kind !== 'document')
    }
  } else {
    useKnowledge.value = true
  }
}

function handleFastTypeChange(next: FastType): void {
  fastType.value = next
  if (next !== 'article') {
    selectedRefs.value = selectedRefs.value.filter((ref) => ref.kind !== 'document')
  }
}

function handleSelectAbility(ability: Ability | null): void {
  selectedAbility.value = ability
  if (ability) inputText.value = ability.prompt
}

function handleRemoveRef(key: string): void {
  selectedRefs.value = selectedRefs.value.filter((ref) => refKey(ref) !== key)
}

function handleRefConfirm(refs: SelectedReference[]): void {
  selectedRefs.value = refs
}

function openRefDialog(tab?: 'document' | 'image' | 'brand' | 'product'): void {
  if (tab) refInitTab.value = tab
  refDialogOpen.value = true
}

function handleSkillSelect(skill: SkillItem): void {
  skillId.value = skill.id || null
}

async function handleFastSubmit(raw: string): Promise<void> {
  const prompt = raw.trim()
  if (!prompt) return
  sendError.value = ''
  const imgRef = selectedRefs.value.find(
    (ref): ref is Extract<SelectedReference, { kind: 'image' }> => ref.kind === 'image',
  )
  const reference = toReferenceConfig(selectedRefs.value)
  inputText.value = ''
  try {
    let recordId: string | undefined
    if (fastType.value === 'article') {
      ElMessage.success('正在生成文章，请稍候…')
      const res = await generateArticle({
        prompt,
        reference,
        skill_id: skillId.value,
        template_label: fastParams.value.article.templateLabel || undefined,
        stream: false,
      })
      recordId = res?.id
    } else if (fastType.value === 'image') {
      const res = (await generateImage({
        prompt,
        provider: fastParams.value.image.provider,
        size: fastParams.value.image.size,
        image_url: imgRef?.url || undefined,
        reference,
        skill_id: skillId.value,
      })) as unknown as { id?: string }
      recordId = res?.id
    } else {
      const res = (await generateVideo({
        prompt,
        provider: fastParams.value.video.provider,
        resolution: fastParams.value.video.resolution,
        duration: fastParams.value.video.duration,
        enable_audio: fastParams.value.video.enableAudio,
        image_url: imgRef?.url || undefined,
        reference,
        skill_id: skillId.value,
      })) as unknown as { id?: string }
      recordId = res?.id
    }
    selectedRefs.value = []
    selectedAbility.value = null
    if (recordId) {
      ElMessage.success(fastType.value === 'article' ? '文章已生成' : '已提交，正在生成中')
      void router.push(`/content-creation/generation/library/${recordId}`)
    } else {
      ElMessage.success('已提交，可在内容库查看')
      void router.push('/content-creation/generation/library')
    }
  } catch (err) {
    sendError.value = contentFlowErrorText(err, '提交失败')
    ElMessage.error(sendError.value)
  }
}

async function refreshTts(messageId: string): Promise<void> {
  if (ttsLoadingId.value) return
  ttsLoadingId.value = messageId
  try {
    const res = await generateTts(messageId)
    if (res.tts_audio_url) {
      messages.value = messages.value.map((msg) =>
        msg.id === messageId ? { ...msg, tts_audio_url: res.tts_audio_url } : msg,
      )
      autoPlayMsgId.value = messageId
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '语音合成失败'))
  } finally {
    ttsLoadingId.value = ''
  }
}

async function handleSend(raw: string): Promise<void> {
  if (streaming.value) return
  const text = raw.trim()
  if (!text) return
  sendError.value = ''
  if (mode.value === 'fast') {
    await handleFastSubmit(text)
    return
  }
  let sid = currentSessionId.value
  if (!sid) {
    try {
      const created = await createSession(text.slice(0, 80) || '新对话')
      sid = created.id
    } catch (err) {
      sendError.value = contentFlowErrorText(err, '创建会话失败')
      ElMessage.error(sendError.value)
      return
    }
  }
  const ability = selectedAbility.value
  const refs = [...selectedRefs.value]
  const messageText = buildMessageText(text, ability, mode.value)
  const displayRefs = toDisplayRefs(refs)
  const references = toReferencePayload(refs)
  const localUserMessage: ChatMessage = {
    id: `local-user-${Date.now()}`,
    session_id: sid,
    user_id: '',
    role: 'user',
    content: messageText,
    content_type: 'text',
    attachments: displayRefs.length ? displayRefs : null,
    token_count: null,
    context_chunks: null,
    tts_audio_url: null,
    generation_results: null,
    export_results: null,
    upload_results: null,
    created_at: new Date().toISOString(),
  }
  messages.value = [...messages.value, localUserMessage]
  inputText.value = ''
  selectedRefs.value = []
  selectedAbility.value = null
  streaming.value = true
  streamContent.value = ''
  streamGenerations.value = []
  streamExports.value = []
  streamContext.value = null
  let finalized = false
  abortController = new AbortController()
  const signal = abortController.signal

  const finalize = (doneData: SSEDonePayload | null): void => {
    if (finalized) return
    finalized = true
    const assistant = appendAssistantFromDone(doneData, sid as string, messageText, streamContext.value)
    if (assistant.content?.trim() || assistant.generation_results || assistant.export_results || assistant.upload_results) {
      messages.value = [...messages.value, assistant]
    }
    streaming.value = false
    streamContent.value = ''
    streamGenerations.value = []
    streamExports.value = []
    abortController = null
    void loadSessions()
    if (autoRead.value && assistant.id && assistant.content?.trim()) {
      autoPlayMsgId.value = assistant.id
      void refreshTts(assistant.id)
    }
  }

  try {
    const response = await contentFlowFetchStream('/chat/completions', {
      method: 'POST',
      body: {
        session_id: sid,
        message: messageText,
        stream: true,
        use_knowledge: useKnowledge.value,
        references: references.length ? references : undefined,
        skill_id: skillId.value,
      },
      signal,
    })
    if (!response.ok) {
      let message = `请求失败（HTTP ${response.status}）`
      try {
        const payload = (await response.json()) as { message?: string }
        if (payload?.message) message = payload.message
      } catch {
        /* ignore */
      }
      throw new ContentFlowError(message, response.status, response.status)
    }
    if (!response.body) throw new ContentFlowError('响应无内容', -1, response.status)
    const reader = response.body.getReader()
    const decoder = new TextDecoder()
    let buffer = ''
    let donePayload: SSEDonePayload | null = null

    const handleLine = (line: string): void => {
      if (!line.startsWith('data: ')) return
      const jsonText = line.slice(6).trim()
      if (!jsonText) return
      try {
        const event = JSON.parse(jsonText) as { type?: string; data?: unknown }
        if (event.type === 'content') {
          streamContent.value += typeof event.data === 'string' ? event.data : ''
        } else if (event.type === 'context') {
          if (Array.isArray(event.data)) streamContext.value = event.data as ChatMessage['context_chunks']
        } else if (event.type === 'generation') {
          if (event.data && typeof event.data === 'object') {
            streamGenerations.value = [...streamGenerations.value, event.data as GenerationResult]
          }
        } else if (event.type === 'export_result') {
          if (event.data && typeof event.data === 'object') {
            streamExports.value = [...streamExports.value, event.data as ExportResult]
          }
        } else if (event.type === 'done') {
          donePayload = (event.data ?? null) as SSEDonePayload | null
        }
      } catch {
        /* 跳过无法解析的 SSE 行 */
      }
    }

    while (true) {
      const { done, value } = await reader.read()
      if (done) break
      buffer += decoder.decode(value, { stream: true })
      const lines = buffer.split('\n')
      buffer = lines.pop() || ''
      for (const line of lines) handleLine(line)
    }
    if (buffer.trim()) handleLine(buffer)
    finalize(donePayload)
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') {
      finalize(null)
      return
    }
    streaming.value = false
    abortController = null
    if (streamContent.value.trim()) {
      messages.value = [
        ...messages.value,
        appendAssistantFromDone(null, sid, messageText, streamContext.value),
      ]
    }
    streamContent.value = ''
    sendError.value = contentFlowErrorText(err, '对话生成失败，请重试')
    ElMessage.error(sendError.value)
  }
}

function handleStop(): void {
  stopStreaming()
}

async function handleFileUpload(file: File): Promise<void> {
  if (fileUploading.value) return
  let sid = currentSessionId.value
  if (!sid) {
    try {
      const created = await createSession(`上传：${file.name.slice(0, 60)}`)
      sid = created.id
    } catch (err) {
      ElMessage.error(contentFlowErrorText(err, '创建会话失败'))
      return
    }
  }
  fileUploading.value = true
  try {
    const msg = await uploadChatFile(sid, file)
    messages.value = [...messages.value, msg]
    void loadSessions()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '文件上传失败，请检查格式或稍后重试'))
  } finally {
    fileUploading.value = false
  }
}

async function toggleVoice(): Promise<void> {
  if (recording.value) {
    mediaRecorder?.stop()
    return
  }
  if (transcribing.value) return
  if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
    ElMessage.warning('当前浏览器不支持录音')
    return
  }
  try {
    mediaStream = await navigator.mediaDevices.getUserMedia({ audio: true })
    recordedChunks = []
    mediaRecorder = new MediaRecorder(mediaStream)
    mediaRecorder.ondataavailable = (event) => {
      if (event.data.size > 0) recordedChunks.push(event.data)
    }
    mediaRecorder.onstop = async () => {
      recording.value = false
      mediaStream?.getTracks().forEach((track) => track.stop())
      mediaStream = null
      const blob = new Blob(recordedChunks, { type: mediaRecorder?.mimeType || 'audio/webm' })
      if (blob.size === 0) return
      transcribing.value = true
      try {
        const res = await transcribeAudio(blob, 'recording.webm')
        if (res.text) inputText.value = inputText.value ? `${inputText.value} ${res.text}` : res.text
      } catch (err) {
        ElMessage.error(contentFlowErrorText(err, '语音识别失败'))
      } finally {
        transcribing.value = false
      }
    }
    mediaRecorder.start()
    recording.value = true
  } catch {
    ElMessage.error('无法访问麦克风，请检查浏览器权限')
  }
}

function stopMedia(): void {
  if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop()
  mediaStream?.getTracks().forEach((track) => track.stop())
  mediaStream = null
  recording.value = false
}

function handleFillPrompt(prompt: string): void {
  inputText.value = prompt
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

function toggleContext(id: string): void {
  expandedContext.value = { ...expandedContext.value, [id]: !expandedContext.value[id] }
}

async function copyText(text: string | undefined | null, success = '已复制'): Promise<void> {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success(success)
  } catch {
    ElMessage.warning('当前环境不支持自动复制，请手动选择内容复制')
  }
}

function attachmentsOf(message: ChatMessage): ReferenceChip[] {
  return (message.attachments ?? []) as ReferenceChip[]
}

function chipTitle(chip: ReferenceChip): string {
  return chip.title || chip.name || chip.id
}

function openAttachment(chip: ReferenceChip): void {
  if (chip.kind === 'image') {
    const url = chip.fullUrl || chip.url
    if (!url) return
    mediaPreview.value = { items: [{ url, type: 'image', label: chipTitle(chip) }], startIndex: 0 }
    return
  }
  if (chip.kind === 'document') {
    void openDocumentPreview(chip.id, chip.title || '文档', chip.fileType)
  }
}

async function openDocumentPreview(id: string, title: string, fileType?: string): Promise<void> {
  if (docPreviewLoading.value) return
  docPreviewLoading.value = id
  try {
    const res = await downloadDocument(id)
    if (!res.url) {
      ElMessage.error('未获取到文档预览地址')
      return
    }
    docPreview.value = { url: res.url, fileName: title, fileType, title }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '获取文档预览地址失败'))
  } finally {
    docPreviewLoading.value = ''
  }
}

function openGenerationPreview(result: GenerationResult, index = 0): void {
  const info = result.preview_info
  if (!info) return
  const urls = info.media_urls?.filter(Boolean) ?? []
  if (urls.length === 0 && info.file_url) urls.push(info.file_url)
  if (urls.length === 0) return
  const type = result.type === 'video' ? 'video' : 'image'
  mediaPreview.value = {
    items: urls.map((url) => ({
      url,
      type: type as 'image' | 'video',
      label: result.title,
      coverUrl: info.thumbnail_url ?? undefined,
    })),
    startIndex: Math.min(index, urls.length - 1),
  }
}

function generationPreviewUrl(result: GenerationResult): string | undefined {
  const info = result.preview_info
  if (!info) return undefined
  if (info.thumbnail_url) return info.thumbnail_url
  if (result.type === 'video') return undefined
  return info.media_urls?.[0] || info.file_url
}

function goGenerationDetail(id: string): void {
  void router.push(`/content-creation/generation/library/${id}`)
}

async function downloadExport(result: ExportResult): Promise<void> {
  try {
    const blob = await fetchContentBlob(result.download_url)
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `${result.title || 'export'}.${result.format}`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '下载失败，请稍后重试'))
  }
}

function openUploadResult(result: UploadResult): void {
  if (result.file_category === 'image' && result.file_url) {
    mediaPreview.value = { items: [{ url: result.file_url, type: 'image', label: result.file_name }], startIndex: 0 }
  } else if (result.file_category === 'video' && result.file_url) {
    mediaPreview.value = {
      items: [{ url: result.file_url, type: 'video', label: result.file_name, coverUrl: result.thumbnail_url }],
      startIndex: 0,
    }
  } else if (result.file_url) {
    window.open(result.file_url, '_blank', 'noopener')
  }
}

watch(
  () => route.params.sessionId,
  (next) => {
    if (streaming.value) return
    if (!next) {
      messages.value = []
      return
    }
    void loadMessages(String(next))
  },
)

onMounted(() => {
  void loadSessions()
  void loadSkills()
  if (currentSessionId.value) void loadMessages(currentSessionId.value)
})

onBeforeUnmount(() => {
  stopStreaming()
  stopMedia()
})
</script>

<template>
  <section class="page chat-page">
    <div v-if="showHero" class="chat-hero-wrap">
      <div class="hero-card">
        <span class="hero-eyebrow">AI 创作中心</span>
        <h1>你的 AI · 连接创意与增长</h1>
        <p>挂载知识库 / 媒体 / 品牌 / 产品，让 AI 基于你的资产创作 — 写文章、做海报、拆爆款、一键分发。</p>
        <div class="hero-actions">
          <el-button :icon="Clock" @click="sessionsDrawerOpen = true">历史会话</el-button>
        </div>
      </div>

      <ChatComposer
        v-model="inputText"
        variant="hero"
        :mode="mode"
        :use-knowledge="useKnowledge"
        :auto-read="autoRead"
        :fast-type="fastType"
        :fast-params="fastParams"
        :selected-refs="selectedRefs"
        :selected-ability="selectedAbility"
        :skill-id="skillId"
        :skill-name="skillName"
        :abilities="abilities"
        :disabled="streaming"
        :uploading="fileUploading"
        :transcribing="transcribing"
        :recording="recording"
        @update:mode="handleModeChange"
        @update:use-knowledge="useKnowledge = $event"
        @update:auto-read="autoRead = $event"
        @update:fast-type="handleFastTypeChange"
        @update:fast-params="fastParams = $event"
        @open-ref="openRefDialog()"
        @remove-ref="handleRemoveRef"
        @select-ability="handleSelectAbility"
        @open-skill="skillPickerOpen = true"
        @clear-skill="skillId = null"
        @send="handleSend"
        @upload-file="handleFileUpload"
        @toggle-voice="toggleVoice"
        @stop="handleStop"
      />

      <el-alert v-if="sendError" type="error" :closable="false" show-icon :title="sendError" />

      <section class="home-section">
        <h2 class="home-title">快捷工具</h2>
        <div class="quick-grid">
          <button
            v-for="tool in quickTools"
            :key="tool.id"
            type="button"
            class="content-card is-hover quick-card"
            @click="tool.to ? router.push(tool.to) : handleFillPrompt(tool.prompt || '')"
          >
            <span class="quick-title">{{ tool.title }}</span>
            <span class="quick-desc">{{ tool.desc }}</span>
          </button>
        </div>
      </section>

      <section class="home-section">
        <h2 class="home-title">今日灵感</h2>
        <div class="inspire-grid">
          <button
            v-for="item in inspirationPrompts"
            :key="item.id"
            type="button"
            class="content-card is-hover inspire-card"
            @click="handleFillPrompt(item.prompt)"
          >
            <span class="inspire-title">{{ item.title }}</span>
            <span class="inspire-desc">{{ item.desc }}</span>
          </button>
        </div>
      </section>
    </div>

    <div v-else class="chat-layout">
      <aside class="card session-side">
        <div class="side-head">
          <span class="side-title">历史会话</span>
          <el-button size="small" type="primary" :icon="Plus" @click="newChat">新建对话</el-button>
        </div>
        <div v-if="sessionsError" class="side-error">
          <span>{{ sessionsError }}</span>
          <el-button link type="primary" size="small" @click="loadSessions">重试</el-button>
        </div>
        <div v-else-if="sessionsLoading && !sessionsLoaded" class="side-loading">
          <el-skeleton :rows="6" animated />
        </div>
        <div v-else-if="sessions.length === 0" class="side-empty">
          <el-empty description="暂无历史会话" :image-size="56" />
        </div>
        <div v-else class="session-list">
          <div
            v-for="session in sessions"
            :key="session.id"
            class="session-row"
            :class="{ 'is-active': session.id === currentSessionId }"
            role="button"
            tabindex="0"
            @click="selectSession(session.id)"
            @keyup.enter="selectSession(session.id)"
          >
            <span class="session-main">
              <span class="session-name">{{ session.title || '未命名对话' }}</span>
              <span class="session-time">{{ session.updated_at }}</span>
            </span>
            <el-button
              link
              type="danger"
              size="small"
              :icon="Delete"
              @click.stop="handleDeleteSession(session)"
            />
          </div>
        </div>
      </aside>

      <div class="chat-main">
        <div class="chat-toolbar">
          <el-button text :icon="ArrowLeft" @click="newChat" />
          <span class="toolbar-icon"><el-icon><ChatDotRound /></el-icon></span>
          <div class="toolbar-title">
            <span class="title-text">{{ title }}</span>
            <span class="title-sub">
              {{ mode === 'fast' ? '快速模式 · 单次精炼回答' : 'Agent 模式 · 支持知识库 / 媒体 / 工具调用' }}
            </span>
          </div>
          <div class="toolbar-actions">
            <el-button size="small" :icon="Clock" @click="sessionsDrawerOpen = true">历史会话</el-button>
            <el-button size="small" :icon="Plus" @click="newChat">新建对话</el-button>
          </div>
        </div>

        <div class="card chat-window">
          <div v-if="messagesError" class="content-state is-error">
            <span>{{ messagesError }}</span>
            <el-button size="small" :icon="Refresh" @click="loadMessages(currentSessionId)">重试</el-button>
          </div>
          <div v-else-if="messagesLoading && messages.length === 0" class="window-loading">
            <el-skeleton :rows="6" animated />
          </div>
          <div v-else-if="messages.length === 0 && !streaming" class="content-state">
            <el-icon class="state-icon"><ChatDotRound /></el-icon>
            <p class="state-title">开始新的对话</p>
            <p class="content-muted">在下方输入问题，或添加参考素材与技能后发送。</p>
          </div>
          <div v-else class="message-list">
            <template v-for="message in messages" :key="message.id">
              <article class="msg-row" :class="message.role === 'user' ? 'is-user' : 'is-assistant'">
                <div class="msg-bubble">
                  <div class="msg-meta">
                    <span class="msg-role">{{ message.role === 'user' ? '你' : 'AI 助手' }}</span>
                    <span class="msg-time">{{ message.created_at }}</span>
                  </div>

                  <div v-if="attachmentsOf(message).length > 0" class="msg-attachments">
                    <button
                      v-for="chip in attachmentsOf(message)"
                      :key="`${chip.kind}-${chip.id}`"
                      type="button"
                      class="attach-chip"
                      @click="openAttachment(chip)"
                    >
                      <img v-if="chip.kind === 'image' && (chip.url || chip.fullUrl)" :src="chip.fullUrl || chip.url" alt="" class="attach-thumb" />
                      <span class="attach-kind">{{ chip.kind === 'document' ? '文档' : chip.kind === 'image' ? '图片' : '参考' }}</span>
                      <span class="attach-name">{{ chipTitle(chip) }}</span>
                    </button>
                  </div>

                  <ContentMarkdown v-if="message.role === 'assistant'" :content="message.content || ''" empty-text="（无内容）" />
                  <p v-else class="msg-text">{{ message.content }}</p>

                  <div v-if="message.context_chunks && message.context_chunks.length > 0" class="context-block">
                    <button type="button" class="context-toggle" @click="toggleContext(message.id)">
                      参考了 {{ message.context_chunks.length }} 条知识库内容
                      {{ expandedContext[message.id] ? '（收起）' : '（展开）' }}
                    </button>
                    <div v-if="expandedContext[message.id]" class="context-list">
                      <div v-for="(chunk, ci) in message.context_chunks" :key="`${message.id}-ctx-${ci}`" class="context-item">
                        <span class="context-title">{{ chunk.document_title }}</span>
                        <span class="context-score">{{ Number(chunk.score).toFixed(3) }}</span>
                        <p v-if="chunk.content" class="context-text">{{ chunk.content }}</p>
                      </div>
                    </div>
                  </div>

                  <div v-if="message.generation_results && message.generation_results.length > 0" class="gen-cards">
                    <div v-for="(gen, gi) in message.generation_results" :key="`${message.id}-gen-${gi}`" class="gen-card">
                      <button
                        v-if="generationPreviewUrl(gen)"
                        type="button"
                        class="gen-thumb-btn"
                        @click="openGenerationPreview(gen, 0)"
                      >
                        <img :src="generationPreviewUrl(gen)" alt="" class="gen-thumb" />
                      </button>
                      <div class="gen-info">
                        <span class="gen-type">{{ gen.type === 'article' ? '文章' : gen.type === 'image' ? '图片' : '视频' }}</span>
                        <span class="gen-title">{{ gen.title || '生成结果' }}</span>
                        <span class="content-muted">{{ gen.status }}</span>
                      </div>
                      <el-button size="small" @click="goGenerationDetail(gen.generation_id)">查看详情</el-button>
                    </div>
                  </div>

                  <div v-if="message.export_results && message.export_results.length > 0" class="export-cards">
                    <div v-for="(exp, ei) in message.export_results" :key="`${message.id}-exp-${ei}`" class="export-card">
                      <span class="export-title">{{ exp.title }} · {{ exp.format.toUpperCase() }}</span>
                      <el-button size="small" :icon="Download" @click="downloadExport(exp)">下载</el-button>
                    </div>
                  </div>

                  <div v-if="message.upload_results && message.upload_results.length > 0" class="upload-cards">
                    <button
                      v-for="(up, ui) in message.upload_results"
                      :key="`${message.id}-up-${ui}`"
                      type="button"
                      class="upload-card"
                      @click="openUploadResult(up)"
                    >
                      <span class="upload-name">{{ up.file_name }}</span>
                      <span class="upload-meta">{{ up.file_category }} · {{ up.status }}</span>
                    </button>
                  </div>

                  <div v-if="message.tts_audio_url" class="tts-row">
                    <el-icon><Headset /></el-icon>
                    <audio :src="message.tts_audio_url" controls class="tts-audio" :autoplay="autoPlayMsgId === message.id" />
                  </div>

                  <div v-if="message.role === 'assistant' && message.content" class="msg-actions">
                    <el-button link type="primary" size="small" :icon="CopyDocument" @click="copyText(message.content, '回复已复制')">
                      复制
                    </el-button>
                    <el-button
                      v-if="!message.tts_audio_url"
                      link
                      type="primary"
                      size="small"
                      :icon="Headset"
                      :loading="ttsLoadingId === message.id"
                      @click="refreshTts(message.id)"
                    >
                      朗读
                    </el-button>
                  </div>
                </div>
              </article>
            </template>

            <article v-if="streaming" class="msg-row is-assistant">
              <div class="msg-bubble">
                <div class="msg-meta">
                  <span class="msg-role">AI 助手</span>
                  <span class="msg-time">生成中…</span>
                </div>
                <ContentMarkdown v-if="streamContent" :content="streamContent" />
                <div v-else class="typing">
                  <span /><span /><span />
                </div>
                <div v-if="streamGenerations.length > 0" class="gen-cards">
                  <div v-for="(gen, gi) in streamGenerations" :key="`stream-gen-${gi}`" class="gen-card">
                    <div class="gen-info">
                      <span class="gen-type">{{ gen.type === 'article' ? '文章' : gen.type === 'image' ? '图片' : '视频' }}</span>
                      <span class="gen-title">{{ gen.title || '生成结果' }}</span>
                    </div>
                  </div>
                </div>
              </div>
            </article>
          </div>
        </div>

        <el-alert v-if="sendError" type="error" :closable="false" show-icon :title="sendError" class="send-error" />

        <ChatComposer
          v-model="inputText"
          variant="inline"
          :mode="mode"
          :use-knowledge="useKnowledge"
          :auto-read="autoRead"
          :fast-type="fastType"
          :fast-params="fastParams"
          :selected-refs="selectedRefs"
          :selected-ability="selectedAbility"
          :skill-id="skillId"
          :skill-name="skillName"
          :disabled="streaming"
          :uploading="fileUploading"
          :transcribing="transcribing"
          :recording="recording"
          @update:mode="handleModeChange"
          @update:use-knowledge="useKnowledge = $event"
          @update:auto-read="autoRead = $event"
          @update:fast-type="handleFastTypeChange"
          @update:fast-params="fastParams = $event"
          @open-ref="openRefDialog()"
          @remove-ref="handleRemoveRef"
          @select-ability="handleSelectAbility"
          @open-skill="skillPickerOpen = true"
          @clear-skill="skillId = null"
          @send="handleSend"
          @upload-file="handleFileUpload"
          @toggle-voice="toggleVoice"
          @stop="handleStop"
        />
      </div>
    </div>

    <el-drawer v-model="sessionsDrawerOpen" title="历史会话" size="min(340px, 88vw)">
      <div class="drawer-head">
        <el-button size="small" type="primary" :icon="Plus" @click="newChat">新建对话</el-button>
        <el-button size="small" :icon="Refresh" :loading="sessionsLoading" @click="loadSessions">刷新</el-button>
      </div>
      <div v-if="sessionsError" class="side-error">
        <span>{{ sessionsError }}</span>
        <el-button link type="primary" size="small" @click="loadSessions">重试</el-button>
      </div>
      <div v-else-if="sessions.length === 0" class="side-empty">
        <el-empty description="暂无历史会话" :image-size="56" />
      </div>
      <div v-else class="session-list">
        <div
          v-for="session in sessions"
          :key="session.id"
          class="session-row"
          :class="{ 'is-active': session.id === currentSessionId }"
          role="button"
          tabindex="0"
          @click="selectSession(session.id)"
        >
          <span class="session-main">
            <span class="session-name">{{ session.title || '未命名对话' }}</span>
            <span class="session-time">{{ session.updated_at }}</span>
          </span>
          <el-button link type="danger" size="small" :icon="Delete" @click.stop="handleDeleteSession(session)" />
        </div>
      </div>
    </el-drawer>

    <ChatReferenceDialog
      v-model="refDialogOpen"
      :selected="selectedRefs"
      :hide-document="mode === 'fast' && fastType !== 'article'"
      @confirm="handleRefConfirm"
    />
    <ContentSkillPicker
      v-model="skillPickerOpen"
      :selected-id="skillId"
      @select="handleSkillSelect"
    />
    <ContentMediaPreview
      v-if="mediaPreview"
      :items="mediaPreview.items"
      :start-index="mediaPreview.startIndex"
      @close="mediaPreview = null"
    />
    <ContentDocumentPreview
      v-if="docPreview"
      :url="docPreview.url"
      :file-name="docPreview.fileName"
      :file-type="docPreview.fileType"
      :title="docPreview.title"
      @close="docPreview = null"
    />
  </section>
</template>

<style scoped>
.chat-page {
  gap: var(--space-5);
}

.chat-hero-wrap {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  max-width: 1100px;
  width: 100%;
  margin: 0 auto;
}

.hero-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-7) var(--space-6);
  color: var(--on-primary);
  background: linear-gradient(125deg, var(--primary-deep), var(--primary));
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.hero-eyebrow {
  align-self: flex-start;
  padding: 2px 10px;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: color-mix(in srgb, var(--on-primary) 18%, transparent);
  border-radius: var(--radius-pill);
}

.hero-card h1 {
  margin: 0;
  font-size: 26px;
  font-weight: var(--font-weight-strong);
}

.hero-card p {
  margin: 0;
  max-width: 720px;
  font-size: var(--font-size-sm);
  line-height: 1.7;
  opacity: 0.88;
}

.hero-actions {
  display: flex;
  gap: var(--space-2);
  margin-top: var(--space-3);
}

.home-section {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.home-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.quick-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--space-4);
}

.quick-card,
.inspire-card {
  align-items: flex-start;
  gap: var(--space-1);
  padding: var(--space-4);
  text-align: left;
  cursor: pointer;
}

.quick-title,
.inspire-title {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.quick-desc,
.inspire-desc {
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
}

.inspire-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-4);
}

.chat-layout {
  display: grid;
  grid-template-columns: 270px minmax(0, 1fr);
  gap: var(--space-5);
  align-items: start;
}

.session-side {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-4);
  max-height: calc(100vh - 160px);
  position: sticky;
  top: var(--space-4);
}

.side-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.side-title {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.side-error {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-2) var(--space-3);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border-radius: var(--radius-sm);
}

.side-loading {
  padding: var(--space-2) 0;
}

.side-empty {
  padding: var(--space-4) 0;
}

.session-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  overflow-y: auto;
}

.session-row {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-2) var(--space-3);
  border: 1px solid transparent;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.session-row:hover {
  background: var(--panel-2);
}

.session-row.is-active {
  background: var(--primary-soft);
  border-color: var(--line);
}

.session-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.session-name {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.session-time {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.chat-main {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  min-width: 0;
}

.chat-toolbar {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.toolbar-icon {
  display: grid;
  place-items: center;
  width: 30px;
  height: 30px;
  color: var(--primary-deep);
  font-size: 15px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.toolbar-title {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.title-text {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.title-sub {
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.toolbar-actions {
  display: flex;
  gap: var(--space-2);
  flex-shrink: 0;
}

.chat-window {
  min-height: 380px;
  max-height: calc(100vh - 380px);
  padding: var(--space-4);
  overflow-y: auto;
}

.window-loading {
  padding: var(--space-4);
}

.state-icon {
  color: var(--primary);
  font-size: 36px;
  opacity: 0.5;
}

.state-title {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.message-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.msg-row {
  display: flex;
  width: 100%;
}

.msg-row.is-user {
  justify-content: flex-end;
}

.msg-bubble {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  max-width: 86%;
  min-width: 0;
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius);
}

.msg-row.is-user .msg-bubble {
  color: var(--text);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.msg-meta {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.msg-role {
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.msg-time {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.msg-text {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  line-height: 1.7;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.msg-attachments {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.attach-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 220px;
  padding: 2px 7px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.attach-thumb {
  width: 20px;
  height: 20px;
  object-fit: cover;
  border-radius: 3px;
}

.attach-kind {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
}

.attach-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.context-block {
  padding: var(--space-2) var(--space-3);
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.context-toggle {
  padding: 0;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.context-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  margin-top: var(--space-2);
}

.context-item {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  font-size: var(--font-size-2xs);
}

.context-title {
  color: var(--text-2);
  font-weight: var(--font-weight-semibold);
}

.context-score {
  color: var(--green-deep);
  font-variant-numeric: tabular-nums;
}

.context-text {
  width: 100%;
  margin: 0;
  color: var(--muted);
  line-height: 1.5;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.gen-cards,
.export-cards,
.upload-cards {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.gen-card,
.export-card {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-3);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.gen-thumb-btn {
  width: 56px;
  height: 56px;
  flex-shrink: 0;
  padding: 0;
  overflow: hidden;
  background: var(--panel-2);
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.gen-thumb {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.gen-info {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.gen-type {
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.gen-title {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.export-title {
  flex: 1;
  color: var(--text);
  font-size: var(--font-size-xs);
}

.upload-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
  padding: var(--space-2) var(--space-3);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.upload-name {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.upload-meta {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.tts-row {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--primary-deep);
}

.tts-audio {
  height: 32px;
  max-width: 100%;
}

.msg-actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding-top: var(--space-2);
  border-top: 1px solid var(--line-2);
}

.typing {
  display: flex;
  gap: 4px;
  padding: var(--space-2) 0;
}

.typing span {
  width: 6px;
  height: 6px;
  background: var(--primary);
  border-radius: 50%;
  animation: blink 1.2s infinite ease-in-out;
}

.typing span:nth-child(2) {
  animation-delay: 0.2s;
}

.typing span:nth-child(3) {
  animation-delay: 0.4s;
}

@keyframes blink {
  0%,
  80%,
  100% {
    opacity: 0.25;
  }
  40% {
    opacity: 1;
  }
}

.send-error {
  margin: 0;
}

.drawer-head {
  display: flex;
  gap: var(--space-2);
  margin-bottom: var(--space-3);
}

@media (max-width: 1000px) {
  .chat-layout {
    grid-template-columns: 1fr;
  }
  .session-side {
    display: none;
  }
  .quick-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 700px) {
  .quick-grid,
  .inspire-grid {
    grid-template-columns: 1fr;
  }
  .msg-bubble {
    max-width: 100%;
  }
}
</style>
