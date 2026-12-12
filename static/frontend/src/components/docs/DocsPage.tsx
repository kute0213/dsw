import clsx from 'clsx'
import { useEffect, useMemo, useRef, useState } from 'react'
import { useTranslate } from '../../i18n/index.js'
import { loadDoc, loadDocs, type DocItem } from '../../services/docs.js'
import { useSettings } from '../../services/settings.js'
import { loadSite, useSite } from '../../services/site.js'
import { useIsMobile } from '../../app/viewport.js'
import { IconBrowseOutline16, IconPanelLeftOutline16 } from '../base/icons.js'
import { IconButton } from '../base/IconButton.js'
import { Markdown } from '../markdown/Markdown.js'
import styles from './DocsPage.module.css'

const currentDocName = () => new URLSearchParams(window.location.search).get('doc')

/** 文档页：左侧列表与会话列表使用同一套结构、动效与响应式行为 */
export const DocsPage = () => {
  const t = useTranslate()
  const locale = useSettings((state) => state.locale)
  const siteName = useSite((state) => state.info?.siteName)
  const isMobile = useIsMobile()
  const [docs, setDocs] = useState<DocItem[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [activeBase, setActiveBase] = useState<string | null>(null)
  const [drawerOpen, setDrawerOpen] = useState(false)
  const [content, setContent] = useState<string | null>(null)
  const [contentFailed, setContentFailed] = useState(false)
  const cacheRef = useRef(new Map<string, string>())

  useEffect(() => {
    void loadSite()
    void loadDocs()
      .then((list) => {
        setDocs(list)
        const requested = currentDocName()
        const match = requested ? list.find((item) => item.name === requested) : null
        setActiveBase((previous) => previous ?? match?.base ?? list[0]?.base ?? null)
      })
      .catch(() => setFailed(true))
  }, [])

  /** 同一 base 优先当前语言版本，缺失时回退中文 */
  const grouped = useMemo(() => {
    const map = new Map<string, Partial<Record<'zh-CN' | 'en-US', DocItem>>>()
    for (const doc of docs ?? []) {
      const entry = map.get(doc.base) ?? {}
      entry[doc.lang] = doc
      map.set(doc.base, entry)
    }
    return map
  }, [docs])

  const visible = useMemo(
    () =>
      [...grouped.keys()]
        .sort((a, b) => a.localeCompare(b, 'zh-Hans-CN'))
        .map((base) => grouped.get(base)?.[locale] ?? grouped.get(base)?.['zh-CN'])
        .filter((doc): doc is DocItem => Boolean(doc)),
    [grouped, locale]
  )

  const current = useMemo(
    () =>
      (activeBase ? grouped.get(activeBase)?.[locale] ?? grouped.get(activeBase)?.['zh-CN'] : null) ??
      visible[0],
    [activeBase, grouped, locale, visible]
  )

  // 正文按需请求：切换文档时先读内存缓存，未命中再调用 /api/docs/{name}
  const currentName = current?.name ?? ''
  useEffect(() => {
    if (currentName === '') {
      return
    }
    const cached = cacheRef.current.get(currentName)
    if (cached !== undefined) {
      setContent(cached)
      setContentFailed(false)
      return
    }
    let cancelled = false
    setContent(null)
    setContentFailed(false)
    void loadDoc(currentName)
      .then((doc) => {
        if (cancelled) {
          return
        }
        cacheRef.current.set(currentName, doc.content)
        setContent(doc.content)
      })
      .catch(() => {
        if (!cancelled) {
          setContentFailed(true)
        }
      })
    return () => {
      cancelled = true
    }
  }, [currentName])

  useEffect(() => {
    if (current) {
      document.title = `${current.title} - ${siteName ?? t('appName')}`
    }
  }, [current, siteName, t])

  useEffect(() => {
    if (!isMobile) {
      setDrawerOpen(false)
    }
  }, [isMobile])

  const select = (doc: DocItem) => {
    setActiveBase(doc.base)
    setDrawerOpen(false)
    const params = new URLSearchParams(window.location.search)
    params.set('doc', doc.name)
    window.history.replaceState(null, '', `/docs?${params.toString()}`)
  }

  const sidebar = (
    <aside className={clsx(styles.sider, isMobile && styles.drawer, drawerOpen && styles.drawerOpen)}>
      <div className={styles.top}>
        <a className={styles.appName} href="/">
          <img className={styles.logo} src="/static/site/favicon.png" alt="" width={22} height={22} />
          <span className={styles.appNameText}>{siteName ?? t('appName')}</span>
        </a>
        <div className={styles.topActions}>
          <IconButton
            size="m"
            icon={<IconBrowseOutline16 />}
            tooltip={t('shareOpenApp')}
            tooltipPlacement="bottom"
            onClick={() => window.location.assign('/')}
          />
          {isMobile ? (
            <IconButton
              size="m"
              icon={<IconPanelLeftOutline16 />}
              tooltip={t('close')}
              tooltipPlacement="bottom"
              onClick={() => setDrawerOpen(false)}
            />
          ) : null}
        </div>
      </div>
      <div className={styles.listWrap}>
        <div className={styles.list}>
          <div className={styles.section}>
            <div className={styles.sectionHeader}>
              <span>{t('docsTitle')}</span>
            </div>
            {docs === null && !failed ? (
              <div className={styles.state}>{t('sessionLoading')}</div>
            ) : null}
            {visible.map((doc) => (
              <div
                key={doc.name}
                className={clsx(styles.item, current?.base === doc.base && styles.active)}
                role="link"
                tabIndex={0}
                onClick={() => select(doc)}
                onKeyDown={(event) => {
                  if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault()
                    select(doc)
                  }
                }}
              >
                <div className={styles.title}>{doc.title}</div>
              </div>
            ))}
          </div>
        </div>
      </div>
    </aside>
  )

  return (
    <div className={styles.page}>
      {isMobile ? (
        <header className={styles.mobileTopbar}>
          <a className={styles.brand} href="/">
            {siteName ?? t('appName')}
          </a>
          <IconButton
            size="m"
            icon={<IconPanelLeftOutline16 />}
            tooltip={t('docsTitle')}
            tooltipPlacement="bottom"
            onClick={() => setDrawerOpen(true)}
          />
        </header>
      ) : null}
      <div className={styles.frame}>
        {isMobile ? (
          <>
            <div
              className={clsx(styles.mask, drawerOpen && styles.maskOpen)}
              onClick={() => setDrawerOpen(false)}
              aria-hidden
            />
            {sidebar}
          </>
        ) : (
          sidebar
        )}
        <main className={styles.mainWrap}>
          {failed ? (
            <div className={styles.state} role="alert">
              {t('docsLoadFailed')}
            </div>
          ) : docs === null ? (
            <div className={styles.state} role="status" aria-live="polite">
              {t('sessionLoading')}
            </div>
          ) : current ? (
            contentFailed ? (
              <div className={styles.state} role="alert">
                {t('docsLoadFailed')}
              </div>
            ) : content === null ? (
              <div className={styles.state} role="status" aria-live="polite">
                {t('sessionLoading')}
              </div>
            ) : (
              <article className={styles.doc}>
                <Markdown
                  className="ds-assistant-message-main-content"
                  content={content}
                  loading={false}
                  cacheKey={current.name}
                  disableLink={false}
                />
              </article>
            )
          ) : (
            <div className={styles.state}>{t('docsEmpty')}</div>
          )}
        </main>
      </div>
    </div>
  )
}
