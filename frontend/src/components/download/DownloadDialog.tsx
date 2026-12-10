import clsx from 'clsx'
import { useCallback, useEffect, useState } from 'react'
import { useTranslate } from '../../i18n/index.js'
import { useSettings } from '../../services/settings.js'
import {
  loadDownloads,
  type DownloadPlatform,
  type DownloadVersion,
} from '../../services/downloads.js'
import { Button } from '../base/Button.js'
import { IconDownloadOutline16 } from '../base/icons.js'
import { Modal } from '../base/Modal.js'
import { closeDownloadDialog, useDownloadDialog } from './downloadDialogState.js'
import styles from './DownloadDialog.module.css'

/** 平台分类图标：按分类标识匹配常见平台，其余使用通用下载图标 */
const PlatformIcon = ({ code }: { code: string }) => {
  const value = code.toLowerCase()
  if (value.includes('windows')) {
    return (
      <svg width={16} height={16} viewBox="0 0 16 16" fill="none" aria-hidden="true">
        <path
          d="M1.5 3.3 7 2.5v5H1.5V3.3Zm6.6-.9L14.5 1v6.5H8.1V2.4ZM1.5 8.6H7v5l-5.5-.8V8.6Zm6.6 0h6.4V15l-6.4-.9V8.6Z"
          fill="currentColor"
        />
      </svg>
    )
  }
  if (value.includes('android') || value.includes('ios') || value.includes('phone')) {
    return (
      <svg width={16} height={16} viewBox="0 0 16 16" fill="none" aria-hidden="true">
        <rect x="4.4" y="1.4" width="7.2" height="13.2" rx="1.8" stroke="currentColor" strokeWidth="1.3" />
        <path d="M6.9 12.3h2.2" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" />
      </svg>
    )
  }
  if (value.includes('mac') || value.includes('laptop') || value.includes('desktop')) {
    return (
      <svg width={16} height={16} viewBox="0 0 16 16" fill="none" aria-hidden="true">
        <rect x="2.3" y="2.8" width="11.4" height="7.8" rx="1.3" stroke="currentColor" strokeWidth="1.3" />
        <path d="M1.2 13h13.6" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" />
      </svg>
    )
  }
  if (value.includes('linux')) {
    return (
      <svg width={16} height={16} viewBox="0 0 16 16" fill="none" aria-hidden="true">
        <rect x="1.5" y="3" width="13" height="10" rx="1.6" stroke="currentColor" strokeWidth="1.3" />
        <path
          d="m5 6.4 2 1.8-2 1.8M8.6 10.2h2.2"
          stroke="currentColor"
          strokeWidth="1.3"
          strokeLinecap="round"
          strokeLinejoin="round"
        />
      </svg>
    )
  }
  return <IconDownloadOutline16 />
}

const formatSize = (bytes: number) => {
  if (!Number.isFinite(bytes) || bytes <= 0) {
    return ''
  }
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let value = bytes
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return `${unit === 0 ? Math.round(value) : value.toFixed(1)} ${units[unit]}`
}

/** 下载弹窗：左侧平台分类、右侧版本列表；移动端为底部弹层 + 横向分类。 */
export const DownloadDialog = () => {
  const open = useDownloadDialog((state) => state.open)
  return open ? <DownloadContent /> : null
}

const DownloadContent = () => {
  const t = useTranslate()
  const locale = useSettings((state) => state.locale)
  const [platforms, setPlatforms] = useState<DownloadPlatform[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [activeId, setActiveId] = useState('')

  const load = useCallback(() => {
    setFailed(false)
    setPlatforms(null)
    loadDownloads()
      .then(setPlatforms)
      .catch(() => setFailed(true))
  }, [])

  useEffect(load, [load])

  const english = locale === 'en-US'
  const pick = (zh: string, en: string) => (english ? en || zh : zh) || ''
  const active =
    platforms?.find((platform) => platform.id === activeId) ??
    platforms?.find((platform) => platform.versions.length > 0) ??
    platforms?.[0]

  return (
    <Modal
      title={t('downloadAppTitle')}
      closable
      className={styles.dialog}
      mainClassName={styles.dialogMain}
      onClose={closeDownloadDialog}
    >
      {platforms ? (
        <div role="tablist" className={styles.navigation}>
          {platforms.map((platform) => (
            <button
              key={platform.id}
              type="button"
              role="tab"
              aria-selected={platform.id === active?.id}
              className={clsx(styles.navItem, platform.id === active?.id && styles.navItemActive)}
              onClick={() => setActiveId(platform.id)}
            >
              <PlatformIcon code={platform.code} />
              {pick(platform.nameZh, platform.nameEn)}
            </button>
          ))}
        </div>
      ) : null}
      <div role="tabpanel" className={styles.content}>
        <p className={styles.intro}>{t('downloadAppDescription')}</p>
        {failed ? (
          <div className={styles.state} role="alert">
            <span>{t('downloadAppLoadFailed')}</span>
            <Button variant="outlined" size="m" onClick={load}>
              {t('retry')}
            </Button>
          </div>
        ) : platforms === null ? (
          <div className={styles.state} role="status" aria-live="polite">
            {t('downloadAppLoading')}
          </div>
        ) : platforms.length === 0 ? (
          <div className={styles.state}>{t('downloadAppEmpty')}</div>
        ) : !active || active.versions.length === 0 ? (
          <div className={styles.state}>{t('downloadAppCategoryEmpty')}</div>
        ) : (
          <div className={styles.list}>
            {active.versions.map((version) => (
              <VersionItem
                key={version.id}
                version={version}
                name={pick(version.nameZh, version.nameEn)}
                edition={pick(version.editionZh, version.editionEn)}
                notes={pick(version.notesZh, version.notesEn)}
              />
            ))}
          </div>
        )}
      </div>
    </Modal>
  )
}

const VersionItem = ({
  version,
  name,
  edition,
  notes,
}: {
  version: DownloadVersion
  name: string
  edition: string
  notes: string
}) => {
  const t = useTranslate()
  const size = formatSize(version.size)
  return (
    <div className={styles.item}>
      <div className={styles.itemText}>
        <div className={styles.itemTitleRow}>
          <span className={styles.itemName}>{name}</span>
          {edition ? <span className={styles.edition}>{edition}</span> : null}
        </div>
        <div className={styles.meta}>
          {version.version ? <span>v{version.version}</span> : null}
          {size ? <span>{size}</span> : null}
          <span>{t('downloadCount', { count: version.downloads })}</span>
        </div>
        {notes ? <div className={styles.notes}>{notes}</div> : null}
        {version.fileName ? (
          <div className={styles.fileName} title={version.fileName}>
            {version.fileName}
          </div>
        ) : null}
      </div>
      <a
        className={styles.downloadButton}
        href={`/api/downloads/${encodeURIComponent(version.id)}/file`}
        download
      >
        <IconDownloadOutline16 />
        {t('downloadAppAction')}
      </a>
    </div>
  )
}
