/**
 * 網站的訂閱是否已結束（issue #62）。不依賴 React，由 tests/js/siteSubscription.test.mjs 測試。
 */
export type TSiteSubscription = {
	subscriptions: { id: number; status: string; customer: string }[]

	/** 綁定的訂閱全部已取消或已過期 */
	ended: boolean

	/** 至少一筆訂閱是啟用中或待取消 */
	active: boolean

	/** 寬限期內的預計停用時間 */
	disable_at: string | null

	/**
	 * 訂閱已結束時是停用的進度，仍有效時是重新打開的進度；沒有未完成的處理時為 null。
	 * restored 是停用途中訂閱就恢復，會再確認；stopped 是因訂閱結束而停，但不會自動打開
	 */
	progress: {
		step:
			| 'verifying'
			| 'retrying'
			| 'failed'
			| 'starting'
			| 'start_failed'
			| 'restored'
			| 'stopped'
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

/** 網站沒有打開的原因，以及接下來會不會自動打開 */
const getClosedDetail = (progress: TSiteSubscription['progress']): string => {
	const { step, reason, next_at } = progress ?? {}
	switch (step) {
		case 'starting':
			return `${reason}，將於 ${next_at} 再次確認`
		case 'start_failed':
			return `自動打開失敗：${reason}。請手動啟用`
		case 'restored':
			return `停用網站的途中訂閱已恢復，${next_at ? `將於 ${next_at} 確認` : '稍後會自動確認'}，因訂閱結束而停的會自動打開`
		case 'stopped':
			return '因訂閱結束而停用，恢復後沒有自動打開。請手動啟用'
		default:
			return '不是因訂閱結束而停用，或無法確認原因，不會自動打開。如需打開請手動啟用'
	}
}

/** 訂閱有效，網站卻沒有打開 */
const getClosedFlag = (
	{ progress }: TSiteSubscription,
	openState: TOpenState
): TSiteFlag | null => {
	// 沒有在重新打開的網站查不到狀態時不標，免得每個異常的網站都出現提示
	if (openState === 'open' || (openState === 'unknown' && !progress)) return null

	return {
		color: 'warning',
		title:
			openState === 'closed'
				? '訂閱有效，網站沒有打開'
				: '訂閱有效，無法確認網站是否已打開',
		detail: getClosedDetail(progress),
	}
}

/** 要標在網站那一列的提示；不需要標示時為 null */
export const getSiteFlag = (
	site: TSiteSubscription | undefined,
	openState: TOpenState
): TSiteFlag | null => {
	if (site?.active && !site.ended) return getClosedFlag(site, openState)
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

/**
 * 手動啟用：先取消自動處理，啟用失敗時留備註並還原。
 * 只有 4xx 算明確拒絕；5xx 或沒有回應時網站可能已經在啟用，不可恢復自動停用。
 */
export const startWithRestore = async <T>({
	cancel,
	start,
	restore,
}: {
	cancel: () => Promise<string | null>
	start: () => Promise<T>
	restore: (
		token: string | null,
		isRejected: boolean,
		error: unknown
	) => Promise<unknown>
}): Promise<T> => {
	const token = await cancel()
	try {
		return await start()
	} catch (error) {
		const status =
			(error as { response?: { status?: number } })?.response?.status ?? 0
		await restore(token, status >= 400 && status < 500, error)
		throw error
	}
}

/** 純數字是舊架構的網站，其餘是新架構 */
export const isWpcdSiteId = (id: string) => /^\d+$/.test(id)
