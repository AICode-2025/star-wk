import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'

/**
 * 移动端断点（唯一来源）：与 styles/tokens.css 的 --bp-md 及各样式表的
 * @media (max-width: 900px) 保持一致；样式与脚本都用同一个 900px，避免两处魔法数漂移。
 */
export const MOBILE_BREAKPOINT = 900

const MOBILE_QUERY = `(max-width: ${MOBILE_BREAKPOINT}px)`

/** 当前视口是否处于移动端（< 900px）；跟随 matchMedia 变化实时更新 */
export function useIsMobile(): Ref<boolean> {
  const isMobile = ref(false)
  let mql: MediaQueryList | undefined

  function sync(event?: MediaQueryListEvent): void {
    isMobile.value = event ? event.matches : Boolean(mql?.matches)
  }

  onMounted(() => {
    mql = window.matchMedia(MOBILE_QUERY)
    sync()
    mql.addEventListener('change', sync)
  })

  onBeforeUnmount(() => {
    mql?.removeEventListener('change', sync)
    mql = undefined
  })

  return isMobile
}
