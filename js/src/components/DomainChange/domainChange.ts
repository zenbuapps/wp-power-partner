/**
 * 換網域狀態的判斷（issue #59）
 *
 * 主機端收到換網域只是排進佇列，幾分鐘後才有結果，所以以主機端回報的狀態為準，
 * 不以「送出成功」當成「變更成功」。這個檔案不依賴 React，由 tests/js/domainChange.test.mjs 測試。
 */

export type TDomainChangeFailure = {
	from: string | null
	to: string | null
	reason: string

	/** true：已退回原本的網域，網站照常運作 */
	rolledBack: boolean
	at: string
}

/** 主機端回報的狀態；前台由 PHP（CustomerSites::domain_change）整理成相同格式 */
export type TDomainChange = {
	/** false：主機端沒有回報換網域狀態（舊版），查不到結果 */
	supported: boolean
	pending: boolean
	requestId: string | null
	failure: TDomainChangeFailure | null
}

/** 這個瀏覽器送出的換網域；存在 localStorage，離開頁面再回來仍能對照結果 */
export type TTrackedChange = {
	to: string
	phase: 'sending' | 'accepted' | 'rejected' | 'unconfirmed' | 'done'
	sentAt: number

	/** 送出有回應（或確定沒有回應）的時間；比它早取得的列表不能用來判斷結果 */
	settledAt: number
	requestId?: string
	reason?: string

	/** 送出前就存在的失敗紀錄，不可當成這一次的結果 */
	previousFailureAt?: string
}

export type TDomainChangeState =
	| { type: 'idle' }
	| { type: 'pending'; to?: string }
	| { type: 'success'; to: string }
	| {
			type: 'failed'
			to?: string
			reason: string
			rolledBack?: boolean

			/** host：主機端的紀錄；local：送出時就被拒絕 */
			source: 'host' | 'local'
	  }
	| { type: 'unknown'; to?: string }
	| { type: 'submitted'; to: string }

export const TRACKED_TTL_MS = 24 * 60 * 60 * 1000

/** 查不到結果時，送出後這段時間內繼續自動查詢 */
export const UNKNOWN_POLL_MS = 5 * 60 * 1000

type TRawSite = {
	pendingAction?: string | null
	pendingRequestId?: string | null
	lastDomainSwitchFailure?: {
		from?: string | null
		to?: string | null
		message?: string
		rolledBack?: boolean
		at?: string
	} | null
}

/** 後台直接讀主機端的網站資料，轉成與前台相同的格式 */
export const toDomainChange = (site: TRawSite): TDomainChange => {
	const failure = site.lastDomainSwitchFailure
	const pending = site.pendingAction === 'SWITCH_DOMAIN'

	return {
		supported: site.pendingAction !== undefined,
		pending,
		requestId: pending ? site.pendingRequestId ?? null : null,
		failure: failure
			? {
					from: failure.from ?? null,
					to: failure.to ?? null,
					reason: failure.message || '主機沒有完成網域變更',
					rolledBack: !!failure.rolledBack,
					at: failure.at ?? '',
				}
			: null,
	}
}

export const getDomainChangeState = ({
	change,
	domain,
	tracked,
	dataUpdatedAt,
	isQueryError,
}: {
	change: TDomainChange
	domain: string
	tracked?: TTrackedChange
	dataUpdatedAt: number
	isQueryError: boolean
}): TDomainChangeState => {
	if (tracked?.phase === 'sending') return { type: 'pending', to: tracked.to }

	// 手上的列表比送出還早，不能判斷這一次的結果
	if (tracked && dataUpdatedAt < tracked.settledAt) {
		return { type: isQueryError ? 'unknown' : 'pending', to: tracked.to }
	}

	if (change.pending) {
		const isOther =
			!!tracked?.requestId &&
			!!change.requestId &&
			tracked.requestId !== change.requestId
		const to = isOther ? undefined : tracked?.to
		return { type: isQueryError ? 'unknown' : 'pending', to }
	}

	const { failure } = change
	if (failure && (!tracked || failure.at !== tracked.previousFailureAt)) {
		return {
			type: 'failed',
			to: failure.to ?? undefined,
			reason: failure.reason,
			rolledBack: failure.rolledBack,
			source: 'host',
		}
	}

	if (!tracked) return { type: 'idle' }
	if (domain === tracked.to) return { type: 'success', to: tracked.to }
	if (tracked.phase === 'done') return { type: 'idle' }
	if (tracked.phase === 'rejected') {
		return {
			type: 'failed',
			to: tracked.to,
			reason: tracked.reason || '操作失敗，請稍後再試',
			source: 'local',
		}
	}
	return { type: change.supported ? 'unknown' : 'submitted', to: tracked.to }
}

export const shouldPoll = (
	state: TDomainChangeState,
	tracked: TTrackedChange | undefined,
	now: number
): boolean =>
	state.type === 'pending' ||
	(state.type === 'unknown' &&
		(!tracked || now - tracked.sentAt < UNKNOWN_POLL_MS))

/** 還原 localStorage 的紀錄：過期、已看過結果的不留；送出途中離開頁面的視為沒有收到回應 */
export const restoreTracked = (
	raw: unknown,
	now: number
): Record<string, TTrackedChange> => {
	const restored: Record<string, TTrackedChange> = {}
	if (!raw || typeof raw !== 'object') return restored

	Object.entries(raw as Record<string, TTrackedChange>).forEach(
		([id, item]) => {
			if (!item || typeof item.to !== 'string') return
			if (item.phase === 'done' || !(now - item.sentAt < TRACKED_TTL_MS)) return
			restored[id] =
				item.phase === 'sending' ? { ...item, phase: 'unconfirmed' } : item
		}
	)
	return restored
}
