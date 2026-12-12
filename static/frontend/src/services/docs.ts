import { requestJson } from './http.js'

/** docs 目录下的一篇 Markdown 文档（列表只含元数据） */
export type DocItem = {
  name: string
  /** 同一篇文档的中英文共用 base，按语言取对应版本 */
  base: string
  lang: 'zh-CN' | 'en-US'
  title: string
}

/** 文档正文：按需从 /api/docs/{name} 加载 */
export type DocDetail = DocItem & {
  content: string
}

export const loadDocs = async (): Promise<DocItem[]> => {
  const data = await requestJson<{ docs?: DocItem[] }>('/api/docs', 'GET')
  return data.docs ?? []
}

export const loadDoc = async (name: string): Promise<DocDetail> => {
  const data = await requestJson<{ doc?: DocDetail }>(`/api/docs/${encodeURIComponent(name)}`, 'GET')
  if (!data.doc) {
    throw new Error('doc missing')
  }
  return data.doc
}
