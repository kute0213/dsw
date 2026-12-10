import { translate, type TranslationMessage } from '../i18n/index.js'

/** 接口请求失败的分类 */
export type ApiErrorKind =
  /** 非 2xx 响应 */
  | 'http'
  /** 流中返回的错误帧（如等待生成超时），随后连接关闭 */
  | 'stream'
  /** 请求没有到达服务端（断网、跨域被拦截等） */
  | 'network'
  /** 流在 message_stop 之前结束 */
  | 'interrupted'
  /** 响应不符合协议（如非 SSE 响应） */
  | 'protocol'

export class ApiError extends Error {
  readonly localMessage?: TranslationMessage

  constructor(
    readonly kind: ApiErrorKind,
    message: string | TranslationMessage,
    readonly status?: number
  ) {
    super(typeof message === 'string' ? message : translate(message.key, message.params))
    this.name = 'ApiError'
    this.localMessage = typeof message === 'string' ? undefined : message
  }
}

type ErrorBody = { error: { message: string } }

const isErrorBody = (value: unknown): value is ErrorBody =>
  typeof value === 'object' &&
  value !== null &&
  'error' in value &&
  typeof (value as ErrorBody).error?.message === 'string'

let csrfToken: string | null = null

/** 登录后由 auth 服务写入；所有写请求自动携带 */
export const setCsrfToken = (token: string | null) => {
  csrfToken = token
}

let unauthorizedHandler: (() => void) | null = null

/** 会话失效（401）时由 auth 服务清空登录态 */
export const setUnauthorizedHandler = (handler: () => void) => {
  unauthorizedHandler = handler
}

/**
 * 部分服务器（如未配置伪静态的 Nginx）会把 /api/* 直接当作静态路径返回 404。
 * 首次遇到时改用入口查询参数重试，并在本次页面内沿用。
 */
const isApiPath = (url: string) => url.startsWith('/api/')
/** 查询参数必须留在查询串里，不能编进 _r，否则服务端会把 ?limit=... 当成路径的一部分。 */
const queryRouteUrl = (url: string) => {
  const index = url.indexOf('?')
  const path = index === -1 ? url : url.slice(0, index)
  const query = index === -1 ? '' : url.slice(index + 1)
  return `/index.php?_r=${encodeURIComponent(path)}${query ? `&${query}` : ''}`
}
const isHtmlResponse = (response: Response) =>
  (response.headers.get('Content-Type') ?? '').includes('text/html')
let queryRoute = false

const readErrorResponse = async (
  response: Response,
  kind: 'http' | 'protocol' = 'http'
): Promise<ApiError> => {
  if (kind === 'http' && response.status === 404) {
    const contentType = response.headers.get('Content-Type') ?? ''
    if (contentType.includes('text/html')) {
      void response.body?.cancel()
      return new ApiError('http', { key: 'apiRouteMissing', params: { status: 404 } }, 404)
    }
  }
  const text = await response.text().catch(() => '')
  let message = text || response.statusText
  try {
    const body: unknown = JSON.parse(text)
    if (isErrorBody(body)) {
      message = body.error.message
    }
  } catch {
    // 非 JSON 响应体直接展示原文
  }
  return new ApiError(kind, message, response.status)
}

const send = async (url: string, init: RequestInit): Promise<Response> => {
  try {
    return await fetch(url, init)
  } catch (error) {
    if (init.signal?.aborted) {
      throw error
    }
    throw new ApiError('network', error instanceof Error ? error.message : String(error))
  }
}

/** 同源请求：自动带 Cookie 与 CSRF 头，非 2xx 统一抛出 ApiError */
export const request = async (url: string, init: RequestInit = {}): Promise<Response> => {
  const method = (init.method ?? 'GET').toUpperCase()
  const headers = new Headers(init.headers)
  if (csrfToken && method !== 'GET' && method !== 'HEAD') {
    headers.set('X-CSRF-Token', csrfToken)
  }
  const options: RequestInit = { ...init, headers, credentials: 'same-origin' }
  let response = await send(queryRoute && isApiPath(url) ? queryRouteUrl(url) : url, options)
  if (
    !queryRoute &&
    isApiPath(url) &&
    (response.status === 404 || (response.ok && isHtmlResponse(response)))
  ) {
    void response.body?.cancel()
    response = await send(queryRouteUrl(url), options)
    if (response.ok && !isHtmlResponse(response)) {
      queryRoute = true
    }
  }
  if (!response.ok) {
    if (response.status === 401) {
      unauthorizedHandler?.()
    }
    throw await readErrorResponse(response)
  }
  return response
}

/** 发送 JSON 并解析 JSON 响应 */
export const requestJson = async <T>(url: string, method: string, body?: unknown): Promise<T> => {
  const response = await request(url, {
    method,
    ...(body === undefined
      ? {}
      : { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }),
  })
  const contentType = response.headers.get('Content-Type') ?? ''
  if (!contentType.includes('application/json')) {
    void response.body?.cancel()
    throw new ApiError('protocol', { key: 'apiRouteMissing', params: { status: response.status } })
  }
  return (await response.json()) as T
}

type UploadResponse = { status: number; text: string; contentType: string }

/** XHR 才能读取上传进度；fetch 没有 upload progress。 */
const sendForm = (
  url: string,
  form: FormData,
  onProgress?: (percent: number) => void,
  signal?: AbortSignal
): Promise<UploadResponse> =>
  new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(signal.reason ?? new DOMException('Aborted', 'AbortError'))
      return
    }
    const xhr = new XMLHttpRequest()
    const abort = () => xhr.abort()
    const cleanup = () => signal?.removeEventListener('abort', abort)
    xhr.open('POST', url)
    xhr.withCredentials = true
    if (csrfToken) {
      xhr.setRequestHeader('X-CSRF-Token', csrfToken)
    }
    // 浏览器自行设置 multipart boundary，不能手动设置 Content-Type
    xhr.upload.onprogress = (event) => {
      if (!event.lengthComputable || event.total <= 0) {
        return
      }
      onProgress?.(Math.min(99, Math.round((event.loaded / event.total) * 100)))
    }
    xhr.onload = () => {
      cleanup()
      resolve({
        status: xhr.status,
        text: xhr.responseText,
        contentType: xhr.getResponseHeader('Content-Type') ?? '',
      })
    }
    xhr.onerror = () => {
      cleanup()
      reject(new ApiError('network', 'Network error'))
    }
    xhr.onabort = () => {
      cleanup()
      reject(signal?.reason ?? new DOMException('Aborted', 'AbortError'))
    }
    signal?.addEventListener('abort', abort, { once: true })
    xhr.send(form)
  })

/**
 * multipart 上传并解析 JSON：与 request 一致支持 `/index.php?_r=` 回退，
 * 同时通过 XHR 上报浏览器到服务端的上传百分比。
 */
export const uploadForm = async <T>(
  url: string,
  form: FormData,
  options: { signal?: AbortSignal; onProgress?: (percent: number) => void } = {}
): Promise<T> => {
  const target = queryRoute && isApiPath(url) ? queryRouteUrl(url) : url
  let result = await sendForm(target, form, options.onProgress, options.signal)
  if (
    !queryRoute &&
    isApiPath(url) &&
    (result.status === 404 ||
      (result.status >= 200 && result.status < 300 && result.contentType.includes('text/html')))
  ) {
    result = await sendForm(queryRouteUrl(url), form, options.onProgress, options.signal)
    if (
      result.status >= 200 &&
      result.status < 300 &&
      !result.contentType.includes('text/html')
    ) {
      queryRoute = true
    }
  }
  if (result.status < 200 || result.status >= 300) {
    if (result.status === 401) {
      unauthorizedHandler?.()
    }
    throw await readErrorResponse(
      new Response(result.text, {
        status: result.status,
        headers: { 'Content-Type': result.contentType },
      })
    )
  }
  options.onProgress?.(100)
  if (!result.contentType.includes('application/json')) {
    throw new ApiError('protocol', { key: 'apiRouteMissing', params: { status: result.status } })
  }
  try {
    return JSON.parse(result.text) as T
  } catch {
    throw new ApiError('protocol', 'Invalid JSON response')
  }
}
