import { create } from 'zustand'

/** 下载 APP 弹窗：与设置弹窗一样由侧边栏入口打开 */
export const useDownloadDialog = create(() => ({ open: false }))

export const openDownloadDialog = () => useDownloadDialog.setState({ open: true })

export const closeDownloadDialog = () => useDownloadDialog.setState({ open: false })
