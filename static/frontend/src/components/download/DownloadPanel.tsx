import clsx from 'clsx'
import QRCode from 'qrcode'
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

/** 下载内容：弹窗与独立下载页共用同一组件，标签页、分类与列表样式完全一致 */
export const DownloadPanel = () => {
  const t = useTranslate()
  const locale = useSettings((state) => state.locale)
  const [tab, setTab] = useState<'list' | 'scan'>('list')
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
    <div className={styles.panel}>
      <div role="tablist" className={styles.tabs}>
        <button
          type="button"
          role="tab"
          aria-selected={tab === 'list'}
          className={clsx(styles.tab, tab === 'list' && styles.tabActive)}
          onClick={() => setTab('list')}
        >
          {t('downloadTabList')}
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={tab === 'scan'}
          className={clsx(styles.tab, tab === 'scan' && styles.tabActive)}
          onClick={() => setTab('scan')}
        >
          {t('downloadTabScan')}
        </button>
      </div>
      <div role="tabpanel" className={styles.panelBody}>
        {tab === 'scan' ? (
          <ScanTab />
        ) : (
          <>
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
          </>
        )}
      </div>
    </div>
  )
}

/** 扫码标签页：二维码指向独立下载页，手机扫码即可打开 */
const ScanTab = () => {
  const t = useTranslate()
  const [svg, setSvg] = useState('')
  const [failed, setFailed] = useState(false)
  const url = `${window.location.origin}/download`

  useEffect(() => {
    let cancelled = false
    QRCode.toString(url, {
      type: 'svg',
      margin: 1,
      width: 240,
      errorCorrectionLevel: 'M',
      color: { dark: '#000000ff', light: '#ffffffff' },
    })
      .then((value) => {
        if (!cancelled) {
          setSvg(value)
        }
      })
      .catch(() => {
        if (!cancelled) {
          setFailed(true)
        }
      })
    return () => {
      cancelled = true
    }
  }, [url])

  return (
    <div className={styles.scan}>
      {failed ? (
        <div className={styles.state} role="alert">
          {t('downloadScanFailed')}
        </div>
      ) : (
        <div className={styles.qrBox} role="img" aria-label={t('downloadScanHint')}>
          {svg ? <div className={styles.qr} dangerouslySetInnerHTML={{ __html: svg }} /> : null}
        </div>
      )}
      <p className={styles.scanHint}>{t('downloadScanHint')}</p>
      <code className={styles.scanUrl}>{url}</code>
    </div>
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
