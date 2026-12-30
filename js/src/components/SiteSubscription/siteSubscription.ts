/**
 * 網站的訂閱是否已結束（issue #62）。不依賴 React，由 tests/js/siteSubscription.test.mjs 測試。
 */
export type TSiteSubscription = {
	subscriptions: { id: number; status: string; customer: string }[]

	/** 綁定的訂閱全部已取消或已過期 */
	ended: boolean

	/** 寬限期內的預計停用時間 */
	disable_at: string | null

	/** 停用送出後的進度；沒有未完成的停用時為 null */
	progress: {
		step: 'verifying' | 'retrying' | 'failed'
		reason: string
		next_at: string | null
	} | null
}

/** 網站目前是否還開著；unknown 是查不到或無法判斷，不可當成已停用 */
export type TOpenState = 'open' | 'closed' | 'unknown'

/** 新架構的網站狀態 */
export const getPowercloudOpenState = (status?: string): TOpenState => {
	if (!status || status === 'error') return 'unknown'
	return status === 'stopped' || status === 'deleting' ? 'closed' : 'open'
}

/** 舊架構：沒有停用過的網站沒有這個欄位，雲端也把它當成開著 */
export const getWpcdOpenState = (status?: string): TOpenState => {
	if (status === 'off') return 'closed'
	return !status || status === 'on' ? 'open' : 'unknown'
}

export type TSiteFlag = {
	color: 'default' | 'processing' | 'warning' | 'error'
	title: string
	detail?: string
}

/** 要標在網站那一列的提示；不需要標示時為 null */
export const getSiteFlag = (
	site: TSiteSubscription | undefined,
	openState: TOpenState
): TSiteFlag | null => {
	if (!site?.ended || openState === 'closed') return null

	if (site.disable_at) {
		return {
			color: 'default',
			title: '訂閱已結束',
			detail: `預計 ${site.disable_at} 停用網站`,
		}
	}

	const { step, reason, next_at } = site.progress ?? {}
	if (step === 'verifying') {
		return {
			color: 'processing',
			title: '訂閱已結束，停用中',
			detail: `${reason ? `${reason}，` : '已送出停用，'}將於 ${next_at} 確認結果`,
		}
	}

	const detail =
		step === 'retrying'
			? `停用失敗：${reason}。將於 ${next_at} 自動重試`
			: step === 'failed'
				? `已不再自動重試停用：${reason}。如需停用請手動處理`
				: undefined

	return openState === 'unknown'
		? {
				color: 'warning',
				title: '訂閱已結束，無法確認網站是否已停用',
				detail,
			}
		: { color: 'error', title: '訂閱已結束，網站還開著', detail }
}

/** 逐頁抓完整份清單，一次只送一個請求；抓不完就拋錯，不可當成只有這些網站 */
export const fetchAllPages = async <T>(
	getPage: (page: number) => Promise<{ rows: T[]; total: number }>,
	maxPages = 100
): Promise<T[]> => {
	const all: T[] = []
	for (let page = 1; page <= maxPages; page++) {
		const { rows, total } = await getPage(page)
		all.push(...rows)
		if (all.length >= total) return all
		if (!rows.length) break
	}
	throw new Error('網站清單沒有抓完，請稍後再試')
}

/** 從完整清單挑出訂閱已結束、還開著（或無法確認）的網站 */
export const pickEndedSites = <T>(
	sites: T[],
	endedIds: string[],
	getSite: (site: T) => { id: string; openState: TOpenState }
): { rows: T[]; missing: number } => {
	const ids = new Set(sites.map((site) => getSite(site).id))
	const ended = new Set(endedIds)
	return {
		rows: sites.filter((site) => {
			const { id, openState } = getSite(site)
			return ended.has(id) && openState !== 'closed'
		}),
		missing: endedIds.filter((id) => !ids.has(id)).length,
	}
}

/** 純數字是舊架構的網站，其餘是新架構 */
export const isWpcdSiteId = (id: string) => /^\d+$/.test(id)
