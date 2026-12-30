import { isAxiosError } from 'axios'
import { useCallback, useEffect, useRef, useState } from 'react'

import {
	getDomainChangeState,
	restoreTracked,
	shouldPoll,
	TDomainChange,
	TDomainChangeState,
	TTrackedChange,
} from './domainChange'

import { currentUserId, kebab } from '@/utils'

const STORAGE_KEY = `${kebab}-domain-changes-${currentUserId}`
const POLL_INTERVAL_MS = 15 * 1000

type TSite = { id: string; domain: string; change: TDomainChange }

type TUseDomainChangesParams = {
	sites: TSite[]
	dataUpdatedAt: number
	isError: boolean
	refetch: (options?: { cancelRefetch?: boolean }) => unknown
}

const load = (): Record<string, TTrackedChange> => {
	try {
		return restoreTracked(
			JSON.parse(window.localStorage.getItem(STORAGE_KEY) || '{}'),
			Date.now()
		)
	} catch {
		return {}
	}
}

/** 對方明確拒絕時的原因；沒有收到回應、或回應不是本站與主機端產生的，回傳 undefined */
const getRejectReason = (error: unknown): string | undefined => {
	if (!isAxiosError<{ code?: string; message?: unknown }>(error)) {
		return undefined
	}
	const { code, message } = error.response?.data ?? {}
	if (code === 'pp_upstream_unavailable') return undefined
	if (Array.isArray(message)) return message.join('；') || undefined
	return typeof message === 'string' && message ? message : undefined
}

/** 追蹤列表上各站的換網域狀態，有進行中的就定時重新查詢列表 */
export const useDomainChanges = ({
	sites,
	dataUpdatedAt,
	isError,
	refetch,
}: TUseDomainChangesParams) => {
	const [tracked, setTracked] = useState(load)
	const refetchRef = useRef(refetch)
	refetchRef.current = refetch

	useEffect(() => {
		try {
			window.localStorage.setItem(STORAGE_KEY, JSON.stringify(tracked))
		} catch {
			// 無法存取 localStorage 時，離開頁面後改由主機端狀態顯示
		}
	}, [tracked])

	const states: Record<string, TDomainChangeState> = {}
	sites.forEach(({ id, domain, change }) => {
		states[id] = getDomainChangeState({
			change,
			domain,
			tracked: tracked[id],
			dataUpdatedAt,
			isQueryError: isError,
		})
	})

	// 已經看到結果的不再追蹤，之後在別處換網域才不會被拿來對照；失敗原因由主機端保存
	const finishedIds = sites
		.map(({ id }) => id)
		.filter((id) => {
			const state = states[id]
			return (
				!!tracked[id] &&
				tracked[id].phase !== 'done' &&
				(state.type === 'success' ||
					(state.type === 'failed' && state.source === 'host'))
			)
		})
		.join(',')
	useEffect(() => {
		if (!finishedIds) return
		setTracked((prev) => {
			const next = { ...prev }
			finishedIds.split(',').forEach((id) => {
				if (next[id]) {
					next[id] = {
						...next[id],
						phase: 'done',
						previousFailureAt: undefined,
					}
				}
			})
			return next
		})
	}, [finishedIds])

	const isPolling = sites.some(({ id }) =>
		shouldPoll(states[id], tracked[id], Date.now())
	)
	useEffect(() => {
		if (!isPolling) return undefined
		const timer = window.setInterval(() => {
			// 列表可能要查很久，不可中斷還沒回來的那一次
			if (!document.hidden) refetchRef.current({ cancelRefetch: false })
		}, POLL_INTERVAL_MS)
		return () => window.clearInterval(timer)
	}, [isPolling])

	const submit = async (
		site: TSite,
		to: string,
		request: () => Promise<string | undefined>
	) => {
		if (states[site.id]?.type === 'pending') return
		const now = Date.now()
		const base: TTrackedChange = {
			to,
			phase: 'sending',
			sentAt: now,
			settledAt: now,
			previousFailureAt: site.change.failure?.at,
		}
		const settle = (patch: Partial<TTrackedChange>) =>
			setTracked((prev) => ({
				...prev,
				[site.id]: { ...base, ...patch, settledAt: Date.now() },
			}))

		setTracked((prev) => ({ ...prev, [site.id]: base }))
		try {
			settle({ phase: 'accepted', requestId: await request() })
		} catch (error) {
			const reason = getRejectReason(error)
			settle(reason ? { phase: 'rejected', reason } : { phase: 'unconfirmed' })
		}
		refetchRef.current()
	}

	const forget = useCallback((id: string) => {
		setTracked(({ [id]: _, ...rest }) => rest)
	}, [])

	return { states, isPolling, submit, forget }
}
