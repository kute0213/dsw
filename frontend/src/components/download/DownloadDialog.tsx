import { useEffect, useState } from 'react'
import { useTranslate, type TranslationKey } from '../../i18n/index.js'
import { useSettings } from '../../services/settings.js'
import { loadAppDownloads, type AppDownload } from '../../services/downloads.js'
import { Button } from '../base/Button.js'
import { IconDownloadOutline16 } from '../base/icons.js'
import { Modal } from '../base/Modal.js'
import { closeDownloadDialog, useDownloadDialog } from './downloadDialogState.js'
import styles from './DownloadDialog.module.css'

const platformKeys: Record<string, TranslationKey> = {
  android: 'downloadPlatformAndroid',
  ios: 'downloadPlatformIos',
  windows: 'downloadPlatformWindows',
  macos: 'downloadPlatformMacos',
  linux: 'downloadPlatformLinux',
  other: 'downloadPlatformOther',
}

const formatSize = (bytes: number) => {
  if (bytes <= 0) {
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

/** 下载 APP：列出后台配置的全部安装包，用户按平台选择，APP 端不显示入口。 */
export const DownloadDialog = () => {
  const open = useDownloadDialog((state) => state.open)
  return open ? <DownloadContent /> : null
}

const DownloadContent = () => {
  const t = useTranslate()
  const locale = useSettings((state) => state.locale)
  const [items, setItems] = useState<AppDownload[] | null>(null)
  const [failed, setFailed] = useState(false)

  const load = () => {
    setFailed(false)
    setItems(null)
    loadAppDownloads()
      .then(setItems)
      .catch(() => setFailed(true))
  }

  useEffect(load, [])

  return (
    <Modal
      title={t('downloadAppTitle')}
      closable
      className={styles.dialog}
      mainClassName={styles.main}
      onClose={closeDownloadDialog}
    >
      <p className={styles.description}>{t('downloadAppDescription')}</p>
      {failed ? (
        <div className={styles.status} role="alert">
          <span>{t('downloadAppLoadFailed')}</span>
          <Button variant="outlined" size="s" onClick={load}>
            {t('retry')}
          </Button>
        </div>
      ) : items === null ? (
        <div className={styles.status} role="status" aria-live="polite">
          {t('sessionLoading')}
        </div>
      ) : items.length === 0 ? (
        <div className={styles.status}>{t('downloadAppEmpty')}</div>
      ) : (
        <div className={styles.list}>
          {items.map((item) => {
            const notes = locale === 'en-US' ? item.notesEn || item.notes : item.notes
            const size = formatSize(item.size)
            return (
              <div key={item.id} className={styles.item}>
                <div className={styles.info}>
                  <div className={styles.titleLine}>
                    <span className={styles.name}>{item.name}</span>
                    {item.version ? <span className={styles.version}>v{item.version}</span> : null}
                  </div>
                  <div className={styles.meta}>
                    <span>{t(platformKeys[item.platform] ?? 'downloadPlatformOther')}</span>
                    {size ? (
                      <>
                        <span className={styles.dot}>·</span>
                        <span>{size}</span>
                      </>
                    ) : null}
                    <span className={styles.dot}>·</span>
                    <span className={styles.fileName}>{item.fileName}</span>
                  </div>
                  {notes ? <div className={styles.notes}>{notes}</div> : null}
                </div>
                <a
                  className={styles.download}
                  href={`/api/downloads/${encodeURIComponent(item.id)}/file`}
                  download={item.fileName}
                >
                  <IconDownloadOutline16 />
                  {t('downloadAppAction')}
                </a>
              </div>
            )
          })}
        </div>
      )}
    </Modal>
  )
}
