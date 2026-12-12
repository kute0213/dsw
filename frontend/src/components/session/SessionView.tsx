import clsx from 'clsx'
import { useEffect, useMemo, useState } from 'react'
import { useIsMobile } from '../../app/viewport.js'
import { useTranslate } from '../../i18n/index.js'
import { useAuth } from '../../services/auth.js'
import { getVisibleMessages } from '../../services/chat/branches.js'
import { createShare, type ShareSummary } from '../../services/chat/shares.js'
import {
  startShareSelection,
  stopShareSelection,
  useShareSelection,
} from '../../services/chat/shareSelection.js'
import {
  addUsage,
  breakdownUsage,
  emptyUsage,
  usageConfigFrom,
  type UsageBreakdown,
} from '../../services/chat/usage.js'
import { useSite } from '../../services/site.js'
import type { Session } from '../../services/chat/types.js'
import { IconCheckOutline16, IconDatabaseOutline16, IconShareOutline16 } from '../base/icons.js'
import { IconButton } from '../base/IconButton.js'
import { Button } from '../base/Button.js'
import { showToast } from '../base/toastState.js'
import { UsagePopover } from '../usage/UsagePopover.js'
import { ChatInput } from '../chatInput/ChatInput.js'
import { MessageList } from '../messages/MessageList.js'
import { MessageNavigator } from '../messages/MessageNavigator.js'
import { ScrollToBottomButton } from '../messages/ScrollToBottomButton.js'
import { ShareDialog } from '../share/ShareDialog.js'
import { EditableTitle } from './EditableTitle.js'
import { MobileHeader } from './MobileHeader.js'
import styles from './SessionView.module.css'

/** 会话页：标题栏（移动端为顶栏）+ 消息列表，输入框吸底 */
export const SessionView = ({
  session,
  streaming,
  siderCollapsed,
}: {
  session: Session
  streaming: boolean
  siderCollapsed: boolean
}) => {
  const t = useTranslate()
  const isMobile = useIsMobile()
  const loggedIn = useAuth((state) => state.user !== null)
  const title = session.title || t('untitledChat')
  const shareSessionId = useShareSelection((state) => state.sessionId)
  const shareMode = loggedIn && shareSessionId === session.id
  const [selected, setSelected] = useState<Set<string>>(() => new Set())
  const [creating, setCreating] = useState(false)
  const [created, setCreated] = useState<ShareSummary | null>(null)
  // 会话累计 Token 用量与最后一轮用量：后者用于「当前上下文」占比
  const siteInfo = useSite((state) => state.info)
  const usageConfig = useMemo(() => usageConfigFrom(siteInfo), [siteInfo])
  const { sessionUsage, lastUsage } = useMemo(() => {
    let total = emptyUsage(usageConfig)
    // 累计用量覆盖全部分支，与服务端保存的会话统计一致：
    // 切换回答分支或继续生成只会增加历史，不会让总量变少。
    for (const message of session.messages) {
      if (message.role !== 'assistant') {
        continue
      }
      const item = breakdownUsage(message.usage, usageConfig)
      if (item) {
        total = addUsage(total, item, usageConfig)
      }
    }
    // 「当前上下文」仍取可见分支的最后一轮回答
    let last: UsageBreakdown | null = null
    for (const message of getVisibleMessages(session)) {
      if (message.role === 'assistant') {
        last = breakdownUsage(message.usage, usageConfig) ?? last
      }
    }
    return { sessionUsage: total, lastUsage: last }
  }, [session, usageConfig])

  useEffect(() => {
    setSelected(new Set())
    setCreated(null)
    setCreating(false)
  }, [session.id])

  const startShare = () => {
    setSelected(new Set())
    setCreated(null)
    startShareSelection(session.id)
  }

  const cancelShare = () => {
    setSelected(new Set())
    setCreated(null)
    stopShareSelection()
  }

  const toggleShare = (messageId: string) => {
    const path = getVisibleMessages(session)
    const index = path.findIndex((message) => message.id === messageId)
    if (index < 0) {
      return
    }
    const target = path[index]
    const partner = target.role === 'user' ? path[index + 1] : path[index - 1]
    const ids = [target.id]
    if (partner && partner.role !== target.role) {
      ids.push(partner.id)
    }
    setSelected((previous) => {
      const next = new Set(previous)
      if (previous.has(target.id)) {
        ids.forEach((id) => next.delete(id))
      } else {
        ids.forEach((id) => next.add(id))
      }
      return next
    })
  }

  // 全选：当前已加载的可见消息（用户提问与对应回答）
  const shareableIds = useMemo(
    () => getVisibleMessages(session).map((message) => message.id),
    [session]
  )
  const allSelected =
    shareableIds.length > 0 && shareableIds.every((id) => selected.has(id))
  const toggleAllShare = () => {
    setSelected(allSelected ? new Set() : new Set(shareableIds))
  }

  const submitShare = async () => {
    if (creating || selected.size === 0) {
      return
    }
    setCreating(true)
    try {
      setCreated(await createShare(session.id, Array.from(selected)))
      stopShareSelection()
    } catch {
      showToast({ key: 'shareCreateFailed', type: 'error' })
    } finally {
      setCreating(false)
    }
  }

  return (
    <div className={styles.view}>
      {isMobile ? (
        <MobileHeader title={title} onShare={loggedIn ? startShare : undefined} />
      ) : (
        <div className={styles.header}>
          <EditableTitle
            sessionId={session.id}
            title={title}
            className={siderCollapsed ? styles.withCollapsedSider : undefined}
          />
          {loggedIn ? (
            <div className={styles.headerActions}>
              <IconButton
                size="m"
                icon={<IconShareOutline16 />}
                tooltip={t('shareDialogTitle')}
                tooltipPlacement="bottom"
                onClick={startShare}
              />
            </div>
          ) : null}
        </div>
      )}
      <MessageList
        session={session}
        streaming={streaming}
        shareMode={shareMode}
        shareSelected={selected}
        onToggleShare={toggleShare}
        footer={
          shareMode ? (
            <div className={styles.shareBar}>
              <div className={styles.shareSummary}>
                <button
                  type="button"
                  className={styles.shareSelectAll}
                  aria-pressed={allSelected}
                  onClick={toggleAllShare}
                >
                  <span
                    className={clsx(styles.shareAllCheck, allSelected && styles.shareAllCheckOn)}
                  >
                    {allSelected ? <IconCheckOutline16 /> : null}
                  </span>
                  {allSelected ? t('batchUnselectAll') : t('batchSelectAll')}
                </button>
                <span className={styles.shareCount}>
                  {t('shareSelectedCount', { count: selected.size })}
                </span>
              </div>
              <div className={styles.shareActions}>
                <Button variant="outlined" size="s" onClick={cancelShare}>
                  {t('cancel')}
                </Button>
                <Button
                  variant="primary"
                  size="s"
                  disabled={selected.size === 0 || creating}
                  onClick={() => void submitShare()}
                >
                  {creating ? t('shareCreating') : t('shareCreate')}
                </Button>
              </div>
            </div>
          ) : (
            <div className={styles.inputContainer}>
              <div className={styles.composer}>
                <div className={styles.scrollBottom}>
                  <ScrollToBottomButton />
                </div>
                <ChatInput sessionId={session.id} />
              </div>
              <div className={styles.caveatRow}>
                <div className={styles.caveat}>{t('contentCaveat')}</div>
                {sessionUsage.total > 0 ? (
                  <UsagePopover variant="session" usage={sessionUsage} context={lastUsage}>
                    {({ toggle }) => (
                      <IconButton
                        size="xs"
                        icon={<IconDatabaseOutline16 />}
                        tooltip={t('usageSessionTitle')}
                        tooltipPlacement="top"
                        onClick={toggle}
                      />
                    )}
                  </UsagePopover>
                ) : null}
              </div>
            </div>
          )
        }
      />
      {!isMobile && !shareMode ? (
        <MessageNavigator key={session.id} session={session} />
      ) : null}
      {created ? (
        <ShareDialog
          sessionId={session.id}
          share={created}
          onClose={() => {
            setCreated(null)
            setSelected(new Set())
          }}
        />
      ) : null}
    </div>
  )
}
