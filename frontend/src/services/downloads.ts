import { requestJson } from './http.js'

/** 管理后台上传的 APP 安装包；说明保留中英文，由前端按当前语言选择。 */
export type AppDownload = {
  id: string
  name: string
  version: string
  platform: string
  fileName: string
  size: number
  notes: string
  notesEn: string
  createdAt: number
}

export const loadAppDownloads = async (): Promise<AppDownload[]> => {
  const data = await requestJson<{ items: AppDownload[] }>('/api/downloads', 'GET')
  return Array.isArray(data.items) ? data.items : []
}
