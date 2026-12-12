import { requestJson } from './http.js'

/** 一次领取的雪花 ID 数量；剩余低于阈值时自动补充 */
const BATCH_SIZE = 500
const THRESHOLD = 100

/** 服务端按顺序下发的雪花 ID，只从队首消费，保证后创建的对象拿到更大的 ID */
const pool: string[] = []
let cursor = 0
let refilling: Promise<void> | null = null

const refill = async (): Promise<void> => {
  const { ids } = await requestJson<{ ids: string[] }>('/api/ids', 'POST', { count: BATCH_SIZE })
  pool.push(...ids)
}

/** 登录后调用；失败保留现有池，下次消费时自动重试 */
export const ensureIdPool = async (): Promise<void> => {
  if (pool.length - cursor >= THRESHOLD || refilling) {
    return refilling ?? Promise.resolve()
  }
  refilling = refill()
    .catch(() => {})
    .finally(() => {
      refilling = null
    })
  return refilling
}

/** 会话、消息、附件统一使用服务端下发的雪花 ID */
export const nextSnowflakeId = (): string => {
  if (cursor >= pool.length) {
    pool.length = 0
    cursor = 0
    void ensureIdPool()
    throw new Error('ID 池已耗尽，请稍后重试')
  }
  const id = pool[cursor]
  cursor += 1
  if (pool.length - cursor < THRESHOLD) {
    void ensureIdPool()
  }
  return id
}
