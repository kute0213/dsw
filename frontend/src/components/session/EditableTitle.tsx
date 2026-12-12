import clsx from 'clsx'
import { useState } from 'react'
import { useTranslate } from '../../i18n/index.js'
import { renameSession } from '../../services/chat/store.js'
import styles from './EditableTitle.module.css'

/** 对话区左上角标题：点击直接改名，悬停显示浅色底，回车/失焦保存，Esc 取消 */
export const EditableTitle = ({
  sessionId,
  title,
  className,
}: {
  sessionId: string
  title: string
  className?: string
}) => {
  const t = useTranslate()
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState(title)

  const finish = (value: string) => {
    setEditing(false)
    const next = value.trim()
    if (next !== '' && next !== title) {
      renameSession(sessionId, next)
    }
  }

  if (editing) {
    // 输入框宽度跟随内容增长，避免长标题被截断
    const width = Math.min(
      480,
      Math.max(
        120,
        Array.from(draft).reduce((sum, char) => sum + (char.charCodeAt(0) > 255 ? 16 : 8), 32)
      )
    )
    return (
      <input
        className={clsx(styles.input, className)}
        style={{ width }}
        value={draft}
        aria-label={t('sessionItemMenuRenameOption')}
        autoFocus
        onFocus={(event) => event.target.select()}
        onChange={(event) => setDraft(event.target.value)}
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

  return (
    <button
      type="button"
      className={clsx(styles.title, className)}
      aria-label={t('sessionItemMenuRenameOption')}
      onClick={() => {
        setDraft(title)
        setEditing(true)
      }}
    >
      {title}
    </button>
  )
}
