import { create } from 'zustand'
import { requestJson } from './http.js'

/** 站点公开信息，登录页与侧边栏共用 */
export type SiteInfo = {
  siteName: string
  allowRegister: boolean
  announcement: string
  maxUploadMb: number
  /** Token 单价（元 / 百万 tokens）与上下文窗口，由管理后台维护 */
  priceCacheHit?: number
  priceCacheMiss?: number
  priceOutput?: number
  maxContext?: number
  /** 分页条数：聊天消息、分享消息、会话列表与右侧导航，由管理后台维护 */
  messagePageSize?: number
  sharePageSize?: number
  sessionPageSize?: number
  outlinePageSize?: number
  /**
   * 客户端识别：APP 端使用固定 User-Agent 标识 DSWAppClient/1.0 (DeepSeekWebAPIChat)，
   * 桌面客户端使用 DSWDesktopClient/1.0 (DeepSeekWebAPIChat)。
   */
  platform?: 'web' | 'app' | 'desktop'
  isApp?: boolean
  isDesktop?: boolean
  appVersion?: string | null
  desktopVersion?: string | null
}

type SiteState = { info: SiteInfo | null }

declare global {
  interface Window {
    /** 由 PHP 首页注入的公开站点信息，用于首屏渲染 */
    __SITE__?: SiteInfo
  }
}

const embedded = typeof window === 'undefined' ? null : window.__SITE__
const initialInfo = embedded && typeof embedded.siteName === 'string' ? embedded : null

export const useSite = create<SiteState>(() => ({ info: initialInfo }))

/** 当前是否运行在 APP 容器内，用于后续按端区分能力（暂不改变界面）。 */
export const isApp = () => useSite.getState().info?.isApp === true

/** 当前是否运行在桌面客户端内；桌面端由固定 UA 识别，暂只隐藏下载入口。 */
export const isDesktop = () => useSite.getState().info?.isDesktop === true

let loading: Promise<void> | null = null

/** 失败时保留默认值，不阻塞页面 */
export const loadSite = (): Promise<void> => {
  loading ??= requestJson<SiteInfo>('/api/site', 'GET')
    .then((info) => useSite.setState({ info }))
    .catch(() => {})
    .finally(() => {
      loading = null
    })
  return loading
}
