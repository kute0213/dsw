import clsx from 'clsx'
import { memo, useRef, useState } from 'react'
import { useTranslate } from '../../i18n/index.js'
import {
  IconCheckOutline16,
  IconEditOutline16,
  IconEllipsisOutline16,
  IconPinOutline16,
  IconShareOutline16,
  IconSliderOutline16,
  IconTrashOutline16,
} from '../base/icons.js'
import { renameSession, selectSession, togglePinned } from '../../services/chat/store.js'
import type { SessionSummary } from '../../services/chat/types.js'
import { useSite } from '../../services/site.js'
import { IconButton } from '../base/IconButton.js'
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
  const isAppClient = useSite((state) => state.info?.isApp === true)
  const [editing, setEditing] = useState(false)
  const [menuOpen, setMenuOpen] = useState(false)
  const [menuPoint, setMenuPoint] = useState<{ x: number; y: number } | null>(null)
  const pressTimer = useRef<number | null>(null)
  const pressPoint = useRef<{ x: number; y: number } | null>(null)
  const longPressAt = useRef(0)
  const displayTitle = session.title || t('untitledChat')

  const clearPress = () => {
    if (pressTimer.current !== null) {
      window.clearTimeout(pressTimer.current)
      pressTimer.current = null
    }
  }

  /** 长按只在移动客户端启用：记住按下的坐标，菜单固定从手指处展开 */
  const startPress = (event: React.PointerEvent<HTMLDivElement>) => {
    if (!isAppClient || batch) {
      return
    }
    pressPoint.current = { x: event.clientX, y: event.clientY }
    clearPress()
    pressTimer.current = window.setTimeout(() => {
      // 记录长按时间，抬手后紧跟的 click 据此拦截，避免误进入会话
      longPressAt.current = Date.now()
      setMenuPoint(pressPoint.current)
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
      onContextMenu={isAppClient ? (event) => event.preventDefault() : undefined}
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
      {batch || !isAppClient ? (
        <div className={styles.title}>{displayTitle}</div>
      ) : (
        <Menu
          options={options}
          open={menuOpen}
          onOpenChange={setMenuOpen}
          point={menuPoint}
          anchorClassName={styles.titleAnchor}
        >
          {() => <span className={styles.title}>{displayTitle}</span>}
        </Menu>
      )}
      {batch || isAppClient ? null : (
        <div className={styles.action} onClick={(event) => event.stopPropagation()}>
          <Menu options={options}>
            {({ toggle }) => (
              <IconButton
                size="m"
                icon={<IconEllipsisOutline16 />}
                aria-label={t('more')}
                onClick={toggle}
              />
            )}
          </Menu>
        </div>
      )}
    </div>
  )
})
