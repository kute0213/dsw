import clsx from 'clsx'
import { memo, useRef, useState } from 'react'
import { useTranslate } from '../../i18n/index.js'
import {
  IconCheckOutline16,
  IconEditOutline16,
  IconPinOutline16,
  IconShareOutline16,
  IconSliderOutline16,
  IconTrashOutline16,
} from '../base/icons.js'
import { renameSession, selectSession, togglePinned } from '../../services/chat/store.js'
import type { SessionSummary } from '../../services/chat/types.js'
import { Menu } from '../base/Menu.js'
import styles from './SessionItem.module.css'

/** 长按多久弹出会话菜单（毫秒） */
const LONG_PRESS_DELAY = 450

export const SessionItem = memo(function SessionItem({
  session,
  active,
  batch = false,
  selected = false,
  onToggle,
  onDelete,
  onShare,
  onBatchSelect,
}: {
  session: SessionSummary
  active: boolean
  batch?: boolean
  selected?: boolean
  onToggle?: () => void
  onDelete: () => void
  onShare?: () => void
  onBatchSelect?: () => void
}) {
  const t = useTranslate()
  const [editing, setEditing] = useState(false)
  const [menuOpen, setMenuOpen] = useState(false)
  const pressTimer = useRef<number | null>(null)
  const longPressAt = useRef(0)
  const displayTitle = session.title || t('untitledChat')

  const clearPress = () => {
    if (pressTimer.current !== null) {
      window.clearTimeout(pressTimer.current)
      pressTimer.current = null
    }
  }

  /** 移动端/桌面端统一：长按会话名称等同于点击原来的三个点按钮 */
  const startPress = () => {
    if (batch) {
      return
    }
    clearPress()
    pressTimer.current = window.setTimeout(() => {
      // 记录长按时间，抬手后紧跟的 click 据此拦截，避免误进入会话
      longPressAt.current = Date.now()
      setMenuOpen(true)
    }, LONG_PRESS_DELAY)
  }

  if (editing && !batch) {
    const finish = (title: string) => {
      setEditing(false)
      if (title.trim() && title.trim() !== displayTitle) {
        renameSession(session.id, title.trim())
      }
    }
    return (
      <input
        className={styles.renameInput}
        defaultValue={displayTitle}
        autoFocus
        onFocus={(event) => event.target.select()}
        onBlur={(event) => finish(event.target.value)}
        onKeyDown={(event) => {
          if (event.key === 'Enter' && !event.nativeEvent.isComposing) {
            finish(event.currentTarget.value)
          } else if (event.key === 'Escape') {
            setEditing(false)
          }
        }}
      />
    )
  }

  const options = [
    {
      key: 'rename',
      label: t('sessionItemMenuRenameOption'),
      icon: <IconEditOutline16 />,
      onSelect: () => setEditing(true),
    },
    {
      key: 'pin',
      label: t(session.pinned ? 'sessionItemMenuUnpinOption' : 'sessionItemMenuPinOption'),
      icon: <IconPinOutline16 />,
      onSelect: () => togglePinned(session.id, !session.pinned),
    },
    {
      key: 'share',
      label: t('sessionItemMenuShareOption'),
      icon: <IconShareOutline16 />,
      onSelect: () => onShare?.(),
    },
    {
      key: 'select',
      label: t('sessionItemMenuSelectOption'),
      icon: <IconSliderOutline16 />,
      onSelect: () => onBatchSelect?.(),
    },
    {
      key: 'delete',
      label: t('delete'),
      icon: <IconTrashOutline16 />,
      danger: true,
      onSelect: onDelete,
    },
  ]

  return (
    <div
      className={clsx(styles.item, active && !batch && styles.active, selected && styles.selected)}
      onPointerDown={startPress}
      onPointerUp={clearPress}
      onPointerLeave={clearPress}
      onPointerCancel={clearPress}
      onContextMenu={(event) => event.preventDefault()}
      onClick={() => {
        if (Date.now() - longPressAt.current < 800) {
          return
        }
        if (menuOpen) {
          setMenuOpen(false)
          return
        }
        if (batch) {
          onToggle?.()
          return
        }
        selectSession(session.id)
      }}
    >
      {batch ? (
        <span className={clsx(styles.checkbox, selected && styles.checkboxChecked)} aria-hidden>
          {selected ? <IconCheckOutline16 /> : null}
        </span>
      ) : null}
      {!batch && session.pinned ? (
        <span className={styles.pin} aria-hidden>
          <IconPinOutline16 />
        </span>
      ) : null}
      {batch ? (
        <div className={styles.title}>{displayTitle}</div>
      ) : (
        <Menu
          options={options}
          open={menuOpen}
          onOpenChange={setMenuOpen}
          anchorClassName={styles.titleAnchor}
        >
          {() => <span className={styles.title}>{displayTitle}</span>}
        </Menu>
      )}
    </div>
  )
})
