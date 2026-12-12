import { useEffect } from 'react'
import { useTranslate } from '../../i18n/index.js'
import { loadSite, useSite } from '../../services/site.js'
import { DownloadPanel } from './DownloadPanel.js'
import styles from './DownloadDialog.module.css'

/** 独立下载页：内容与下载弹窗完全一致，手机扫码后打开。 */
export const DownloadPage = () => {
  const t = useTranslate()
  const siteName = useSite((state) => state.info?.siteName)

  useEffect(() => {
    void loadSite()
  }, [])

  useEffect(() => {
    document.title = `${t('downloadAppTitle')} - ${siteName ?? t('appName')}`
  }, [siteName, t])

  return (
    <div className={styles.page}>
      <header className={styles.pageTopbar}>
        <a className={styles.pageBrand} href="/">
          {siteName ?? t('appName')}
        </a>
        <a className={styles.pageOpenApp} href="/">
          {t('shareOpenApp')}
        </a>
      </header>
      <main className={styles.pageMain}>
        <div className={styles.pageCard}>
          <DownloadPanel />
        </div>
      </main>
    </div>
  )
}
