import clsx from 'clsx'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import {
  IconBrowseOutline16,
  IconChevronRightOutline14,
  IconDarkOutline16,
  IconDataOutline16,
  IconDownloadOutline16,
  IconFollowsystemOutline16,
  IconLightOutline16,
  IconSettingsOutline16,
  IconUploadOutline14,
  IconUserOutline16,
} from '../base/icons.js'
import {
  BackupError,
  clearHistory,
  exportHistory,
  importHistory,
} from '../../services/chat/backup.js'
import { changePassword, logout, renameUsername, useAuth } from '../../services/auth.js'
import { deleteAccount, loadUsage, type UsageSummary } from '../../services/account.js'
import { formatCost, usageConfigFrom } from '../../services/chat/usage.js'
import { loadMyShares, revokeShare, type ShareSummary } from '../../services/chat/shares.js'
import { useSite } from '../../services/site.js'
import { formatDate } from '../../utils/format.js'
import { copyText } from '../../utils/clipboard.js'
import { useIsMobile } from '../../app/viewport.js'
import { useChatStore } from '../../services/chat/store.js'
import { regionCodes, getRegionName, provinces } from '../../services/location.js'
import {
  isChineseBrowser,
  setLocale,
  setLocation,
  setThemePreference,
  setTtsVoice,
  useSettings,
  type ThemePreference,
} from '../../services/settings.js'
import { useTranslate, type TranslationKey, type TranslationMessage } from '../../i18n/index.js'
import { Button } from '../base/Button.js'
import { IconButton } from '../base/IconButton.js'
import { Modal } from '../base/Modal.js'
import { Select } from '../base/Select.js'
import { showToast } from '../base/toastState.js'
import { ApiKeyConfirm, ApiKeyField, useApiKeyEditor } from './ApiKeyField.js'
import { AuthPanel } from './AuthPanel.js'
import { closeSettings, useSettingsDialog, type SettingsSection } from './settingsDialogState.js'
import styles from './Settings.module.css'

/**
 * 设置弹窗：分「通用设置」（主题、语言、朗读音色、位置）与「数据管理」（API Key、导入、导出、删除）。
 * 桌面端为居中弹窗、左侧导航；移动端为底部弹层、导航横排在内容上方
 */
export const SettingsDialog = () => {
  const open = useSettingsDialog((state) => state.open)
  return open ? <SettingsContent /> : null
}

const sections: { value: SettingsSection; label: TranslationKey; icon: ReactNode }[] = [
  {
    value: 'general',
    label: 'settingDialogAsideGeneralOptionLabel',
    icon: <IconSettingsOutline16 />,
  },
  { value: 'account', label: 'settingDialogAsideAccountOptionLabel', icon: <IconUserOutline16 /> },
  { value: 'data', label: 'settingDialogAsideDataOptionLabel', icon: <IconDataOutline16 /> },
  { value: 'terms', label: 'settingDialogAsideTermsOptionLabel', icon: <IconBrowseOutline16 /> },
]

/** 设置弹窗内的二级面板：不离开弹窗即可修改账号、查看分享与用量 */
type SettingsPanel = 'username' | 'password' | 'shares' | 'usage'

const panelTitles: Record<SettingsPanel, TranslationKey> = {
  username: 'accountChangeUsernameEntry',
  password: 'accountChangePasswordEntry',
  shares: 'mySharesLinks',
  usage: 'tokenUsageTitle',
}

const SettingsContent = () => {
  const t = useTranslate()
  const isMobile = useIsMobile()
  const user = useAuth((state) => state.user)
  // 打开时按调用方指定的分组选中，之后在弹窗内切换
  const [section, setSection] = useState(() => useSettingsDialog.getState().section)
  const [panel, setPanel] = useState<SettingsPanel | null>(null)
  // 切换分组不丢失正在输入的 API Key 与导入状态
  const apiKeyEditor = useApiKeyEditor()
  const historyImport = useHistoryImport()
  const historyDelete = useHistoryDelete()
  const replacingHistory = useChatStore((state) => state.importingHistory)
  const historyBusy = historyImport.busy || historyDelete.busy || replacingHistory
  const visibleSections = user ? sections : sections.filter((item) => item.value !== 'data')
  return (
    <>
      <Modal
        title={t('settings')}
        closable
        className={styles.dialog}
        mainClassName={styles.dialogMain}
        onClose={() => {
          if (!historyDelete.busy) {
            closeSettings()
          }
        }}
      >
        <div role="tablist" className={styles.navigation}>
          {visibleSections.map((item) => (
            <button
              key={item.value}
              type="button"
              role="tab"
              aria-selected={section === item.value}
              className={clsx(styles.navItem, section === item.value && styles.navItemActive)}
              onClick={() => {
                setSection(item.value)
                setPanel(null)
              }}
            >
              {item.icon}
              {t(item.value === 'account' && !user ? 'authLoginRegister' : item.label)}
            </button>
          ))}
        </div>
        <div role="tabpanel" className={styles.content}>
          {panel !== null ? (
            <div className={styles.panel}>
              <div className={styles.panelHeader}>
                <IconButton
                  size="m"
                  icon={<IconChevronRightOutline14 />}
                  aria-label={t('back')}
                  className={styles.panelBack}
                  onClick={() => setPanel(null)}
                />
                <span className={styles.panelTitle}>{t(panelTitles[panel])}</span>
              </div>
              {panel === 'username' ? (
                <UsernameSetting />
              ) : panel === 'password' ? (
                <PasswordSetting />
              ) : panel === 'shares' ? (
                <MyShares />
              ) : (
                <UsageSetting />
              )}
            </div>
          ) : section === 'general' ? (
            <>
              <ThemeSetting />
              <LocaleSetting />
              <TtsVoiceSetting />
              <LocationSetting />
            </>
          ) : section === 'terms' ? (
            <TermsSetting />
          ) : !user ? (
            <AuthPanel />
          ) : section === 'account' ? (
            <AccountSetting onOpen={setPanel} />
          ) : (
            <>
              <ApiKeyField editor={apiKeyEditor} />
              <DeepSeekPlatformSetting />
              <ImportHistory historyImport={historyImport} disabled={historyBusy} />
              <ExportHistory disabled={historyBusy} />
              <SettingCell
                label={t('mySharesLinks')}
                description={t('mySharesManageDescription')}
                status={null}
                action={
                  <Button
                    variant="outlined"
                    size="m"
                    className={styles.cellButton}
                    onClick={() => setPanel('shares')}
                  >
                    {t('mySharesManage')}
                  </Button>
                }
              />
              <SettingCell
                label={t('tokenUsageTitle')}
                description={t('tokenUsageEntryDescription')}
                status={null}
                action={
                  <Button
                    variant="outlined"
                    size="m"
                    className={styles.cellButton}
                    onClick={() => setPanel('usage')}
                  >
                    {t('tokenUsageView')}
                  </Button>
                }
              />
              <SettingCell
                label={t('deleteAllSessions')}
                status={null}
                action={
                  <Button
                    variant="dangerOutlined"
                    size="m"
                    className={styles.cellButton}
                    disabled={historyBusy}
                    onClick={historyDelete.open}
                  >
                    {t('delete')}
                  </Button>
                }
              />
              {isMobile ? <ApiKeyConfirm editor={apiKeyEditor} /> : null}
            </>
          )}
        </div>
      </Modal>
      {historyImport.file ? <ImportConfirm historyImport={historyImport} /> : null}
      {historyDelete.opened ? <DeleteAllConfirm historyDelete={historyDelete} /> : null}
    </>
  )
}

/** 用户名：用户可自行修改，服务端校验格式与唯一性 */
const UsernameSetting = () => {
  const t = useTranslate()
  const user = useAuth((state) => state.user)
  const [value, setValue] = useState(user?.username ?? '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [changed, setChanged] = useState(false)

  // 登录态更新后（例如重命名成功）同步输入框
  useEffect(() => {
    setValue(user?.username ?? '')
  }, [user?.username])

  const submit = async () => {
    if (busy) {
      return
    }
    const username = value.trim()
    setError(null)
    setChanged(false)
    if (!/^[A-Za-z0-9_]{3,32}$/.test(username)) {
      setError(t('accountUsernameInvalid'))
      return
    }
    if (username === user?.username) {
      return
    }
    setBusy(true)
    try {
      await renameUsername(username)
      setChanged(true)
      showToast({ key: 'accountUsernameChanged' })
    } catch (cause) {
      setError(
        cause instanceof Error && cause.message ? cause.message : t('accountUsernameInvalid')
      )
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className={styles.cell}>
      <div className={styles.label}>{t('accountUsername')}</div>
      <div className={styles.accountForm}>
        <input
          className={styles.accountInput}
          value={value}
          maxLength={32}
          spellCheck={false}
          autoComplete="username"
          onChange={(event) => {
            setValue(event.target.value)
            setChanged(false)
          }}
          onKeyDown={(event) => {
            if (event.key === 'Enter' && !event.nativeEvent.isComposing) {
              void submit()
            }
          }}
        />
        {error ? <div className={styles.error}>{error}</div> : null}
        {changed && !error ? (
          <div className={styles.description}>{t('accountUsernameChanged')}</div>
        ) : null}
        <Button
          variant="outlined"
          size="m"
          className={styles.accountSubmit}
          disabled={busy || !value.trim() || value.trim() === user?.username}
          onClick={() => void submit()}
        >
          {t('accountSaveUsername')}
        </Button>
      </div>
    </div>
  )
}

/** 账号：用户名与密码改为两个入口，点击进入二级面板；再往下是管理员入口、退出与注销 */
const AccountSetting = ({ onOpen }: { onOpen: (panel: 'username' | 'password') => void }) => {
  const t = useTranslate()
  const user = useAuth((state) => state.user)
  const [deleteOpen, setDeleteOpen] = useState(false)
  return (
    <>
      <SettingCell
        label={t('accountUsername')}
        description={user?.username ?? undefined}
        status={null}
        action={
          <Button variant="outlined" size="m" onClick={() => onOpen('username')}>
            {t('accountChangeUsernameEntry')}
          </Button>
        }
      />
      <SettingCell
        label={t('accountChangePassword')}
        status={null}
        action={
          <Button variant="outlined" size="m" onClick={() => onOpen('password')}>
            {t('accountChangePasswordEntry')}
          </Button>
        }
      />
      {user?.role === 'admin' ? (
        <SettingCell
          label={t('accountAdminConsole')}
          status={null}
          action={
            <Button variant="outlined" size="m" onClick={() => window.location.assign('/admin/')}>
              {t('accountOpen')}
            </Button>
          }
        />
      ) : null}
      <SettingCell
        label={t('accountLogout')}
        status={null}
        action={
          <Button
            variant="dangerOutlined"
            size="m"
            onClick={() => {
              closeSettings()
              void logout()
            }}
          >
            {t('accountLogout')}
          </Button>
        }
      />
      <SettingCell
        label={t('accountDelete')}
        description={t('accountDeleteDescription')}
        status={null}
        action={
          <Button variant="dangerOutlined" size="m" onClick={() => setDeleteOpen(true)}>
            {t('accountDelete')}
          </Button>
        }
      />
      {deleteOpen ? <DeleteAccountConfirm onClose={() => setDeleteOpen(false)} /> : null}
    </>
  )
}

/** 注销账号：输入当前密码确认，成功后清空本地登录态并回到首页 */
const DeleteAccountConfirm = ({ onClose }: { onClose: () => void }) => {
  const t = useTranslate()
  const [password, setPassword] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const submit = async () => {
    if (busy || !password) {
      return
    }
    setBusy(true)
    setError(null)
    try {
      await deleteAccount(password)
      closeSettings()
      window.location.assign('/')
    } catch (cause) {
      setError(
        cause instanceof Error && cause.message ? cause.message : t('accountDeleteFailed')
      )
      setBusy(false)
    }
  }
  return (
    <Modal
      title={t('accountDelete')}
      onClose={busy ? () => {} : onClose}
      footer={
        <>
          <Button variant="outlined" disabled={busy} onClick={onClose}>
            {t('cancel')}
          </Button>
          <Button variant="danger" disabled={busy || !password} onClick={() => void submit()}>
            {t('accountDeleteConfirm')}
          </Button>
        </>
      }
    >
      <p className={styles.description}>{t('accountDeleteDescription')}</p>
      <input
        type="password"
        className={styles.accountInput}
        placeholder={t('accountDeletePassword')}
        autoComplete="current-password"
        value={password}
        onChange={(event) => setPassword(event.target.value)}
        onKeyDown={(event) => {
          if (event.key === 'Enter' && !event.nativeEvent.isComposing) {
            void submit()
          }
        }}
      />
      {error ? <div className={styles.error}>{error}</div> : null}
    </Modal>
  )
}

/** 修改密码表单（账号二级面板） */
const PasswordSetting = () => {
  const t = useTranslate()
  const [currentPassword, setCurrentPassword] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [changed, setChanged] = useState(false)

  const submit = async () => {
    if (busy) {
      return
    }
    setError(null)
    setChanged(false)
    if (newPassword.length < 8) {
      setError(t('accountPasswordTooShort'))
      return
    }
    if (newPassword !== confirmPassword) {
      setError(t('accountPasswordMismatch'))
      return
    }
    setBusy(true)
    try {
      await changePassword(currentPassword, newPassword)
      setCurrentPassword('')
      setNewPassword('')
      setConfirmPassword('')
      setChanged(true)
      showToast({ key: 'accountPasswordChanged' })
    } catch (cause) {
      setError(
        cause instanceof Error && cause.message ? cause.message : t('accountPasswordFailed')
      )
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className={styles.cell}>
      <div className={styles.label}>{t('accountChangePassword')}</div>
      <div className={styles.accountForm}>
        <input
          type="password"
          className={styles.accountInput}
          placeholder={t('accountCurrentPassword')}
          autoComplete="current-password"
          value={currentPassword}
          onChange={(event) => setCurrentPassword(event.target.value)}
        />
        <input
          type="password"
          className={styles.accountInput}
          placeholder={t('accountNewPassword')}
          autoComplete="new-password"
          value={newPassword}
          onChange={(event) => setNewPassword(event.target.value)}
        />
        <input
          type="password"
          className={styles.accountInput}
          placeholder={t('accountConfirmPassword')}
          autoComplete="new-password"
          value={confirmPassword}
          onChange={(event) => setConfirmPassword(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === 'Enter' && !event.nativeEvent.isComposing) {
              void submit()
            }
          }}
        />
        {error ? <div className={styles.error}>{error}</div> : null}
        {changed && !error ? (
          <div className={styles.description}>{t('accountPasswordChanged')}</div>
        ) : null}
        <Button
          variant="outlined"
          size="m"
          className={styles.accountSubmit}
          disabled={busy || !currentPassword || !newPassword || !confirmPassword}
          onClick={() => void submit()}
        >
          {t('accountSavePassword')}
        </Button>
      </div>
    </div>
  )
}

/** 用户协议与隐私政策：打开 /docs 路由中的对应文档 */
const TermsSetting = () => {
  const t = useTranslate()
  const openDoc = (name: string) => {
    window.open(`/docs?doc=${encodeURIComponent(name)}`, '_blank', 'noopener')
  }
  return (
    <>
      <SettingCell
        label={t('termsUserAgreement')}
        status={null}
        action={
          <Button variant="outlined" size="m" onClick={() => openDoc('用户协议.md')}>
            {t('termsOpen')}
          </Button>
        }
      />
      <SettingCell
        label={t('termsPrivacyPolicy')}
        status={null}
        action={
          <Button variant="outlined" size="m" onClick={() => openDoc('隐私政策.md')}>
            {t('termsOpen')}
          </Button>
        }
      />
    </>
  )
}

/** 删除确认保留在设置之上；失败可重试，成功只关闭确认弹窗。 */
const DeleteAllConfirm = ({
  historyDelete,
}: {
  historyDelete: ReturnType<typeof useHistoryDelete>
}) => {
  const t = useTranslate()
  return (
    <Modal
      title={t('deleteAllSessionsModalTitle')}
      className={styles.deleteConfirm}
      onClose={historyDelete.cancel}
      footer={
        <div className={styles.deleteActions} aria-busy={historyDelete.busy}>
          <Button
            variant="outlined"
            autoFocus
            disabled={historyDelete.busy}
            onClick={historyDelete.cancel}
          >
            {t('cancel')}
          </Button>
          <Button
            variant="danger"
            disabled={historyDelete.busy}
            onClick={() => void historyDelete.confirm()}
          >
            {t(historyDelete.busy ? 'historyDeleting' : 'deleteAllSessions')}
          </Button>
        </div>
      }
    >
      {t('deleteAllSessionsModalDescription')}
    </Modal>
  )
}

const useHistoryDelete = () => {
  const [opened, setOpened] = useState(false)
  const [busy, setBusy] = useState(false)
  const deleting = useRef(false)

  const confirm = async () => {
    if (deleting.current) {
      return
    }
    deleting.current = true
    setBusy(true)
    try {
      await clearHistory()
      setOpened(false)
      showToast({ key: 'historyDeleted' })
    } catch {
      showToast({ key: 'historyDeleteFailed', type: 'error' })
    } finally {
      deleting.current = false
      setBusy(false)
    }
  }

  return {
    opened,
    busy,
    open: () => setOpened(true),
    cancel: () => {
      if (!deleting.current) {
        setOpened(false)
      }
    },
    confirm,
  }
}

/** 数据管理里 API Key 下方的开放平台入口：外链管理 API Key、充值与用量 */
const DeepSeekPlatformSetting = () => {
  const t = useTranslate()
  return (
    <SettingCell
      label={t('settingsDeepSeekPlatform')}
      description={t('settingsDeepSeekPlatformDescription')}
      status={null}
      action={
        <Button
          variant="outlined"
          size="m"
          className={styles.cellButton}
          onClick={() =>
            window.open('https://platform.deepseek.com/api_keys', '_blank', 'noopener,noreferrer')
          }
        >
          {t('settingsDeepSeekPlatformOpen')}
        </Button>
      }
    />
  )
}

const LocationSetting = () => {
  const t = useTranslate()
  const locale = useSettings((state) => state.locale)
  const location = useSettings((state) => state.location)
  const province =
    location?.region === 'CN'
      ? provinces.find((item) => item.code === location.province)
      : undefined

  return (
    <SettingCell
      label={t('settingsLocation')}
      status={null}
      className={styles.locationCell}
      action={
        <div className={styles.locationSelectors}>
          {isChineseBrowser() ? (
            <>
              <Select
                ariaLabel={t('settingsLocationProvince')}
                className={styles.provinceSelect}
                value={province?.code ?? ''}
                placeholder={t('settingsLocationProvince')}
                options={provinces.map((item) => ({ value: item.code, label: item.name }))}
                onChange={(value) => {
                  if (value !== province?.code) {
                    setLocation({ region: 'CN', province: value })
                  }
                }}
              />
              <Select
                ariaLabel={t('settingsLocationCity')}
                className={styles.citySelect}
                value={province ? (location?.city ?? '') : ''}
                disabled={!province?.cities.length}
                placeholder={t('settingsLocationCity')}
                options={
                  province?.cities.map((item) => ({ value: item.code, label: item.name })) ?? []
                }
                onChange={(value) => {
                  if (province) {
                    setLocation({ region: 'CN', province: province.code, city: value })
                  }
                }}
              />
            </>
          ) : (
            <Select
              ariaLabel={t('settingsLocationRegion')}
              className={styles.regionSelect}
              value={location?.region ?? ''}
              placeholder={t('settingsLocationRegion')}
              options={regionCodes
                .map((code) => ({ value: code, label: getRegionName(code, locale) }))
                .sort((a, b) => a.label.localeCompare(b.label, locale))}
              onChange={(value) => setLocation({ region: value })}
            />
          )}
        </div>
      }
    />
  )
}

const LocaleSetting = () => {
  const t = useTranslate()
  const locale = useSettings((state) => state.locale)
  return (
    <SettingCell
      label={t('settingsLocalePreference')}
      status={null}
      action={
        <Select
          ariaLabel={t('settingsLocalePreference')}
          value={locale}
          options={[
            { value: 'zh-CN', label: t('settingsLocaleZhCN'), lang: 'zh-CN' },
            { value: 'en-US', label: t('settingsLocaleEnUS'), lang: 'en' },
          ]}
          onChange={setLocale}
        />
      }
    />
  )
}

/** 朗读音色：stella（海星，女声）/ tide（暗潮，男声） */
const TtsVoiceSetting = () => {
  const t = useTranslate()
  const ttsVoice = useSettings((state) => state.ttsVoice)
  return (
    <SettingCell
      label={t('settingsTtsVoice')}
      status={null}
      action={
        <Select
          ariaLabel={t('settingsTtsVoice')}
          value={ttsVoice}
          options={[
            { value: 'stella', label: t('settingsTtsVoiceStella') },
            { value: 'tide', label: t('settingsTtsVoiceTide') },
          ]}
          onChange={setTtsVoice}
        />
      }
    />
  )
}

/** 覆盖导入的二次确认，叠在设置弹窗上 */
const ImportConfirm = ({
  historyImport,
}: {
  historyImport: ReturnType<typeof useHistoryImport>
}) => {
  const t = useTranslate()
  return (
    <Modal
      title={t('historyImportConfirmTitle')}
      className={styles.importConfirm}
      onClose={historyImport.cancel}
      footer={
        <>
          <Button variant="outlined" size="m" autoFocus onClick={historyImport.cancel}>
            {t('cancel')}
          </Button>
          <Button variant="dangerOutlined" size="m" onClick={() => void historyImport.confirm()}>
            {t('historyImportConfirm')}
          </Button>
        </>
      }
    >
      <div className={styles.importConfirmText}>{t('historyImportConfirmDescription')}</div>
    </Modal>
  )
}

const themeOptions: { value: ThemePreference; label: TranslationKey; icon: ReactNode }[] = [
  {
    value: 'light',
    label: 'avatarMenuSettingsDialogThemeSelectLightOption',
    icon: <IconLightOutline16 />,
  },
  {
    value: 'dark',
    label: 'avatarMenuSettingsDialogThemeSelectDarkOption',
    icon: <IconDarkOutline16 />,
  },
  {
    value: 'system',
    label: 'avatarMenuSettingsDialogThemeSelectSystemOption',
    icon: <IconFollowsystemOutline16 />,
  },
]

/**
 * 主题项：标题下方浅色 / 深色 / 跟随系统三个选块。
 * 与下方语言选项连续排列。
 */
const ThemeSetting = () => {
  const t = useTranslate()
  const themePreference = useSettings((state) => state.themePreference)
  const label = t('avatarMenuSettingsDialogThemeItemLabel')
  return (
    <div className={styles.theme}>
      {label}
      <div role="radiogroup" aria-label={label} className={styles.themeOptions}>
        {themeOptions.map((option) => (
          <button
            key={option.value}
            type="button"
            role="radio"
            aria-checked={themePreference === option.value}
            className={clsx(
              styles.themeOption,
              themePreference === option.value && styles.themeOptionSelected
            )}
            onClick={() => setThemePreference(option.value)}
          >
            {option.icon}
            {t(option.label)}
          </button>
        ))}
      </div>
    </div>
  )
}

/** `reason` 为失败原因的文案 key，展示时按当前语言翻译后填入 `message` 参数。 */
type Status = (TranslationMessage & { error?: boolean; reason?: TranslationKey }) | null

/** 导出失败附带原因：预期的错误用对应文案作原因，其他错误用错误信息。 */
const errorStatus = (key: TranslationKey, error: unknown): Status => ({
  key,
  ...(error instanceof BackupError
    ? { reason: error.key }
    : { params: { message: error instanceof Error ? error.message : String(error) } }),
  error: true,
})

const SettingCell = ({
  label,
  description,
  status,
  progress,
  action,
  className,
}: {
  label: string
  description?: string
  status: Status
  progress?: number | null
  action: ReactNode
  className?: string
}) => {
  const t = useTranslate()
  return (
    <div className={clsx(styles.cell, styles.row, className)}>
      <div className={styles.text}>
        <div className={styles.label}>{label}</div>
        {status || description ? (
          <div className={clsx(styles.description, status?.error && styles.error)}>
            {status
              ? t(status.key, status.reason ? { message: t(status.reason) } : status.params)
              : description}
          </div>
        ) : null}
        {progress != null ? (
          <div
            className={styles.progress}
            role="progressbar"
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={progress}
          >
            <div style={{ width: `${Math.min(100, Math.max(0, progress))}%` }} />
          </div>
        ) : null}
      </div>
      {action}
    </div>
  )
}

/** 选文件后先提示覆盖；确认后才检查文件并执行导入，任何错误都提示导入失败。 */
const useHistoryImport = () => {
  const [file, setFile] = useState<File | null>(null)
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState(0)
  const [status, setStatus] = useState<Status>(null)
  const importing = useRef(false)

  const confirm = async () => {
    if (!file || importing.current) {
      return
    }
    importing.current = true
    setFile(null)
    setBusy(true)
    setProgress(0)
    setStatus(null)
    try {
      const count = await importHistory(file, setProgress)
      setStatus({ key: count === 1 ? 'historyImportedOne' : 'historyImported', params: { count } })
    } catch (error) {
      setStatus(errorStatus('historyImportFailed', error))
    } finally {
      importing.current = false
      setBusy(false)
      setProgress(0)
    }
  }

  return { file, busy, progress, status, select: setFile, cancel: () => setFile(null), confirm }
}

/** 导入 = 覆盖：用选中文件替换本地全部会话与附件。 */
const ImportHistory = ({
  historyImport,
  disabled,
}: {
  historyImport: ReturnType<typeof useHistoryImport>
  disabled: boolean
}) => {
  const t = useTranslate()
  const inputRef = useRef<HTMLInputElement>(null)

  return (
    <SettingCell
      label={t('historyImport')}
      description={t('historyImportDescription')}
      status={
        historyImport.busy
          ? { key: 'historyImporting', params: { percent: historyImport.progress } }
          : historyImport.status
      }
      progress={historyImport.busy ? historyImport.progress : null}
      action={
        <>
          <Button
            variant="outlined"
            size="m"
            className={clsx(styles.cellButton, styles.uploadButton)}
            disabled={disabled}
            onClick={() => inputRef.current?.click()}
          >
            <IconUploadOutline14 />
            {t('upload')}
          </Button>
          <input
            ref={inputRef}
            type="file"
            accept=".zip,application/zip,application/x-zip-compressed"
            hidden
            onChange={(event) => {
              const file = event.target.files?.[0]
              event.target.value = ''
              if (file) {
                historyImport.select(file)
              }
            }}
          />
        </>
      }
    />
  )
}

const formatTokens = (value: number) => value.toLocaleString()

/** Token 用量二级面板：总量、会话明细 */
const UsageSetting = () => {
  const t = useTranslate()
  const siteInfo = useSite((state) => state.info)
  const [usage, setUsage] = useState<UsageSummary | null>(null)
  const [failed, setFailed] = useState(false)

  const load = async () => {
    setFailed(false)
    try {
      setUsage(await loadUsage())
    } catch {
      setFailed(true)
    }
  }

  useEffect(() => {
    void load()
  }, [])

  if (failed) {
    return (
      <div className={styles.shareEmpty}>
        <span>{t('tokenUsageLoadFailed')}</span>
        <Button variant="outlined" size="s" className={styles.cellButton} onClick={() => void load()}>
          {t('retry')}
        </Button>
      </div>
    )
  }
  if (usage === null) {
    return (
      <div className={styles.shareEmpty} role="status" aria-live="polite">
        {t('sessionLoading')}
      </div>
    )
  }
  const inputPercent = usage.totalTokens > 0 ? (usage.inputTokens / usage.totalTokens) * 100 : 0
  // 服务端只按输入/输出汇总，这里全部输入按缓存未命中单价估算，作为消费金额上限参考
  const config = usageConfigFrom(siteInfo)
  const estimatedCost =
    (usage.inputTokens * config.cacheMiss + usage.outputTokens * config.output) / 1_000_000
  return (
    <div className={styles.usage}>
      <div className={styles.usageStats}>
        {[
          [t('tokenUsageEstimatedCost'), `¥${formatCost(estimatedCost)}`],
          [t('tokenUsageTotal'), formatTokens(usage.totalTokens)],
          [t('tokenUsageInputLabel'), formatTokens(usage.inputTokens)],
          [t('tokenUsageOutputLabel'), formatTokens(usage.outputTokens)],
          [t('tokenUsageSessions'), formatTokens(usage.sessions)],
          [t('tokenUsageMessages'), formatTokens(usage.messages)],
        ].map(([label, value]) => (
          <div key={label} className={styles.usageStat}>
            <div className={styles.usageStatValue}>{value}</div>
            <div className={styles.usageStatLabel}>{label}</div>
          </div>
        ))}
      </div>
      <div className={styles.tokenBar} aria-hidden>
        <span className={styles.tokenBarInput} style={{ width: `${inputPercent}%` }} />
        <span className={styles.tokenBarOutput} style={{ width: `${100 - inputPercent}%` }} />
      </div>
      <div className={styles.usageNote}>{t('tokenUsageEstimatedNote')}</div>
      {usage.items.length === 0 ? (
        <div className={styles.shareEmpty}>{t('tokenUsageEmpty')}</div>
      ) : (
        <div className={styles.usageList}>
          {usage.items.map((item) => (
            <div key={item.id} className={styles.usageRow}>
              <div className={styles.usageInfo}>
                <div className={styles.usageTitle}>{item.title || t('untitledChat')}</div>
                <div className={styles.usageMeta}>
                  {t('tokenUsageMessages')} {formatTokens(item.messages)}
                  <span>·</span>
                  {formatDate(item.updatedAt)}
                </div>
              </div>
              <div className={styles.usageTokens}>
                <span>{t('tokenUsageInput', { count: formatTokens(item.inputTokens) })}</span>
                <span>{t('tokenUsageOutput', { count: formatTokens(item.outputTokens) })}</span>
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}

/** 我的分享：列出当前账号创建的分享链接，可复制、打开或撤销 */
const MyShares = () => {
  const t = useTranslate()
  const [shares, setShares] = useState<ShareSummary[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [revoking, setRevoking] = useState<string | null>(null)

  const load = async () => {
    setFailed(false)
    try {
      setShares(await loadMyShares())
    } catch {
      setFailed(true)
    }
  }

  useEffect(() => {
    void load()
  }, [])

  const onRevoke = async (token: string) => {
    if (revoking) {
      return
    }
    setRevoking(token)
    try {
      await revokeShare(token)
      setShares((previous) => previous?.filter((item) => item.token !== token) ?? previous)
      showToast({ key: 'shareRevoked' })
    } catch {
      showToast({ key: 'shareRevokeFailed', type: 'error' })
    } finally {
      setRevoking(null)
    }
  }

  return (
    <div className={styles.shares}>
      <div className={styles.shareHead}>
        <div>
          <div className={styles.shareLabel}>{t('myShares')}</div>
          <div className={styles.shareDesc}>{t('mySharesDescription')}</div>
        </div>
        <Button variant="outlined" size="s" className={styles.cellButton} onClick={() => void load()}>
          {t('retry')}
        </Button>
      </div>
      {failed ? (
        <div className={styles.shareEmpty}>{t('mySharesLoadFailed')}</div>
      ) : shares === null ? (
        <div className={styles.shareEmpty} role="status" aria-live="polite">
          {t('sessionLoading')}
        </div>
      ) : shares.length === 0 ? (
        <div className={styles.shareEmpty}>{t('mySharesEmpty')}</div>
      ) : (
        <div className={styles.shareList}>
          {shares.map((share) => (
            <div key={share.token} className={styles.shareRow}>
              <div className={styles.shareInfo}>
                {share.revoked ? (
                  <span className={styles.shareTitleLink}>{share.title || t('untitledChat')}</span>
                ) : (
                  <a
                    className={styles.shareTitleLink}
                    href={share.url}
                    target="_blank"
                    rel="noopener noreferrer"
                  >
                    {share.title || t('untitledChat')}
                  </a>
                )}
                <div className={styles.shareMeta}>
                  {share.revoked ? t('shareStatusRevoked') : t('shareViews', { count: share.views })}
                  <span>·</span>
                  {formatDate(share.createdAt)}
                </div>
              </div>
              <div className={styles.shareActions}>
                <button
                  type="button"
                  className={styles.shareAction}
                  onClick={async () => {
                    const url = `${window.location.origin}${share.url}`
                    if (await copyText(url)) {
                      showToast({ key: 'shareLinkCopied' })
                    } else {
                      showToast({ key: 'copyFailed', type: 'error' })
                    }
                  }}
                >
                  {t('shareCopyLink')}
                </button>
                {share.revoked ? null : (
                  <button
                    type="button"
                    className={clsx(styles.shareAction, styles.shareActionDanger)}
                    disabled={revoking === share.token}
                    onClick={() => void onRevoke(share.token)}
                  >
                    {t('shareRevoke')}
                  </button>
                )}
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}

/** 将全部会话及图片导出为 ZIP 文件并下载 */
const ExportHistory = ({ disabled }: { disabled: boolean }) => {
  const t = useTranslate()
  const empty = useChatStore((state) => state.sessions.length === 0)
  const [busy, setBusy] = useState(false)
  const [status, setStatus] = useState<Status>(null)
  const [progress, setProgress] = useState<number | null>(null)

  const onExport = async () => {
    setBusy(true)
    setStatus(null)
    setProgress(0)
    try {
      const { name, blob } = await exportHistory(setProgress)
      const url = URL.createObjectURL(blob)
      const link = document.createElement('a')
      link.href = url
      link.download = name
      link.click()
      setTimeout(() => URL.revokeObjectURL(url), 10_000)
    } catch (error) {
      setStatus(errorStatus('historyExportFailed', error))
    } finally {
      setBusy(false)
      setProgress(null)
    }
  }

  return (
    <SettingCell
      label={t('exportAllLabel')}
      description={t('historyExportDescription')}
      status={
        busy && progress !== null
          ? { key: 'historyExporting', params: { percent: progress } }
          : status
      }
      progress={busy ? progress : null}
      action={
        <Button
          variant="outlined"
          size="m"
          className={styles.cellButton}
          disabled={disabled || busy || empty}
          onClick={() => void onExport()}
        >
          <IconDownloadOutline16 />
          {t('exportAllDownload')}
        </Button>
      }
    />
  )
}
