import { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslate } from '../../i18n/index.js'
import { initAuth, useAuth } from '../../services/auth.js'
import { forkShare, loadShare, type ShareMessage, type ShareView } from '../../services/chat/shares.js'
import { loadSite, useSite } from '../../services/site.js'
import { useSettings } from '../../services/settings.js'
import { Button } from '../base/Button.js'
import { showToast } from '../base/toastState.js'
import { Markdown } from '../markdown/Markdown.js'
import styles from './SharePage.module.css'

const formatTime = (ms: number, locale: string) =>
  new Date(ms).toLocaleString(locale, {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })

const formatSize = (bytes: number) => {
  if (bytes < 1024) {
    return `${bytes} B`
  }
  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KB`
  }
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

/** 分享页每段条数：由管理后台配置，缺失时回退 20 */
const sharePageSize = () => {
  const size = Math.floor(Number(useSite.getState().info?.sharePageSize))
  return Number.isFinite(size) ? Math.min(100, Math.max(1, size)) : 20
}

const UserBlock = ({ message }: { message: ShareMessage }) => {
  const t = useTranslate()
  return (
    <div className={styles.userRow}>
      <div className={styles.userBubble}>
        {message.content ? <div className={styles.userText}>{message.content}</div> : null}
        {message.files && message.files.length > 0 ? (
          <div className={styles.files}>
            {message.files.map((file, index) => (
              <span key={index} className={styles.file}>
                {file.isImage ? t('imageLabel') : t('fileLabel')}：{file.name || t('attachmentLabel')}
                <span className={styles.fileSize}>{formatSize(file.size)}</span>
              </span>
            ))}
          </div>
        ) : null}
      </div>
    </div>
  )
}

const AssistantBlock = ({ message }: { message: ShareMessage }) => (
  <div className={styles.assistantRow}>
    <Markdown
      className="ds-assistant-message-main-content"
      content={message.text ?? ''}
      loading={false}
      cacheKey={message.id}
      disableLink={false}
    />
  </div>
)

/** 公开分享页：只读展示会话快照，登录后可复制到自己的账号继续对话 */
export const SharePage = ({ token }: { token: string }) => {
  const t = useTranslate()
  const siteName = useSite((state) => state.info?.siteName)
  const user = useAuth((state) => state.user)
  const locale = useSettings((state) => state.locale)
  const [share, setShare] = useState<ShareView | null>(null)
  const [failed, setFailed] = useState(false)
  const [continuing, setContinuing] = useState(false)
  const [hasMore, setHasMore] = useState(false)
  const [nextCursor, setNextCursor] = useState<string | null>(null)
  const [loadingMore, setLoadingMore] = useState(false)
  const pageRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    let cancelled = false
    void loadSite()
    void initAuth()
    void loadShare(token, { limit: sharePageSize() })
      .then((page) => {
        if (cancelled) {
          return
        }
        setShare(page)
        setHasMore(Boolean(page.hasMore))
        setNextCursor(page.nextCursor ?? null)
      })
      .catch(() => {
        if (!cancelled) {
          setFailed(true)
        }
      })
    return () => {
      cancelled = true
    }
  }, [token])

  /** 追加下一段消息，按 id 去重，避免重复请求时出现重复内容 */
  const loadMore = useCallback(async () => {
    if (!hasMore || !nextCursor || loadingMore) {
      return
    }
    setLoadingMore(true)
    try {
      const page = await loadShare(token, { limit: sharePageSize(), after: nextCursor })
      setShare((prev) => {
        if (!prev) {
          return page
        }
        const seen = new Set(prev.messages.map((message) => message.id))
        const merged = [...prev.messages]
        for (const message of page.messages) {
          if (!seen.has(message.id)) {
            seen.add(message.id)
            merged.push(message)
          }
        }
        return { ...prev, messages: merged }
      })
      setHasMore(Boolean(page.hasMore))
      setNextCursor(page.nextCursor ?? null)
    } catch {
      showToast({ key: 'shareLoadFailed', type: 'error' })
    } finally {
      setLoadingMore(false)
    }
  }, [hasMore, loadingMore, nextCursor, token])

  // 滚动到接近底部时自动加载下一段；同时保留底部按钮作为兜底
  useEffect(() => {
    const el = pageRef.current
    if (!el || !hasMore) {
      return
    }
    const onScroll = () => {
      if (el.scrollHeight - el.scrollTop - el.clientHeight > 240) {
        return
      }
      void loadMore()
    }
    el.addEventListener('scroll', onScroll, { passive: true })
    return () => el.removeEventListener('scroll', onScroll)
  }, [hasMore, loadMore])

  useEffect(() => {
    if (share) {
      document.title = `${share.title || t('untitledChat')} - ${siteName ?? t('appName')}`
    } else if (failed) {
      document.title = `${t('shareLoadFailed')} - ${siteName ?? t('appName')}`
    }
  }, [share, failed, siteName, t])

  const onContinue = async () => {
    if (!user) {
      window.location.assign('/?login=1')
      return
    }
    if (continuing) {
      return
    }
    setContinuing(true)
    try {
      const created = await forkShare(token)
      window.location.assign(`/?session=${encodeURIComponent(created.sessionId)}`)
    } catch {
      setContinuing(false)
      showToast({ key: 'shareContinueFailed', type: 'error' })
    }
  }

  return (
    <div className={styles.page} ref={pageRef}>
      <header className={styles.topbar}>
        <a className={styles.brand} href="/">
          {siteName ?? t('appName')}
        </a>
        <a className={styles.openApp} href="/">
          {t('shareOpenApp')}
        </a>
      </header>
      <main className={styles.main}>
        {failed ? (
          <div className={styles.state} role="alert">
            {t('shareLoadFailed')}
          </div>
        ) : !share ? (
          <div className={styles.state} role="status" aria-live="polite">
            {t('sessionLoading')}
          </div>
        ) : (
          <>
            <div className={styles.headline}>
              <h1 className={styles.title}>{share.title || t('untitledChat')}</h1>
              <div className={styles.meta}>
                {t('sharePageOwner', { name: share.owner })}
                <span className={styles.dot}>·</span>
                {formatTime(share.createdAt, locale)}
              </div>
            </div>
            <div className={styles.messages}>
              {share.messages.map((message) =>
                message.role === 'user' ? (
                  <UserBlock key={message.id} message={message} />
                ) : (
                  <AssistantBlock key={message.id} message={message} />
                )
              )}
            </div>
            {hasMore ? (
              <div className={styles.loadMore}>
                <Button variant="outlined" disabled={loadingMore} onClick={() => void loadMore()}>
                  {loadingMore ? t('shareLoadingMore') : t('shareLoadMore')}
                </Button>
              </div>
            ) : null}
            <div className={styles.actions}>
              <Button variant="primary" disabled={continuing} onClick={() => void onContinue()}>
                {user ? t('shareContinue') : t('shareLoginToContinue')}
              </Button>
            </div>
          </>
        )}
      </main>
    </div>
  )
}
