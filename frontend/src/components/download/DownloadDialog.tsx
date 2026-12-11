import { useTranslate } from '../../i18n/index.js'
import { Modal } from '../base/Modal.js'
import { DownloadPanel } from './DownloadPanel.js'
import { closeDownloadDialog, useDownloadDialog } from './downloadDialogState.js'
import styles from './DownloadDialog.module.css'

/** 下载弹窗：内容与独立下载页共用 DownloadPanel，主页仍使用弹窗下载。 */
export const DownloadDialog = () => {
  const open = useDownloadDialog((state) => state.open)
  return open ? <DownloadContent /> : null
}

const DownloadContent = () => {
  const t = useTranslate()
  return (
    <Modal
      title={t('downloadAppTitle')}
      closable
      className={styles.dialog}
      mainClassName={styles.dialogMain}
      onClose={closeDownloadDialog}
    >
      <DownloadPanel />
    </Modal>
  )
}
