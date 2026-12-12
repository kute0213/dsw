import { requestJson } from './http.js'

/** 某个平台分类下的一个软件版本；中英文文案由前端按当前语言选择。 */
export type DownloadVersion = {
  id: string
  nameZh: string
  nameEn: string
  editionZh: string
  editionEn: string
  version: string
  size: number
  fileName: string
  notesZh: string
  notesEn: string
  downloads: number
}

/** 下载弹窗侧边栏的平台分类。 */
export type DownloadPlatform = {
  id: string
  code: string
  nameZh: string
  nameEn: string
  versions: DownloadVersion[]
}

export const loadDownloads = async (): Promise<DownloadPlatform[]> => {
  const data = await requestJson<{ platforms: DownloadPlatform[] }>('/api/downloads', 'GET')
  return Array.isArray(data.platforms) ? data.platforms : []
}
