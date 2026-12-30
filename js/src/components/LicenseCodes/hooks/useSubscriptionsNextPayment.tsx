import React from 'react'
import { useQuery } from '@tanstack/react-query'
import { axios } from '@/api'
import { kebab } from '@/utils'
import { normalizeSubscriptionIds } from '../utils'

export type TSubscriptionsNextPayment = {
	id: number | string
	time: number
}

/** 只有 success 時，查無下次付款日才代表已關閉自動續約 */
export type TNextPaymentsStatus = 'loading' | 'error' | 'success'

/** 固定同一個參照，避免每次 render 都讓表格欄位重算 */
const NO_NEXT_PAYMENTS: TSubscriptionsNextPayment[] = []

type TUseSubscriptionsNextPaymentParams = {
	subscription_ids: unknown[]
}

export const useSubscriptionsNextPayment = ({
	subscription_ids: raw_subscription_ids,
}: TUseSubscriptionsNextPaymentParams): {
	nextPayments: TSubscriptionsNextPayment[]
	status: TNextPaymentsStatus
} => {
	const subscription_ids = normalizeSubscriptionIds(raw_subscription_ids)
	const result = useQuery({
		queryKey: ['subscriptions/next-payment', subscription_ids],
		queryFn: () =>
			axios.get(
				`${kebab}/subscriptions/next-payment?${subscription_ids.map((id) => `ids[]=${id}`).join('&')}`,
			),
		staleTime: 1000 * 60 * 60 * 24,
		gcTime: 1000 * 60 * 60 * 24,
		enabled: !!subscription_ids.length,
	})
	const data: unknown = result.data?.data
	const nextPayments: TSubscriptionsNextPayment[] = Array.isArray(data)
		? data
		: NO_NEXT_PAYMENTS

	// 重新查詢期間手上可能是舊資料，也算載入中，避免用舊的空值判斷成已關閉
	let status: TNextPaymentsStatus = 'success'
	if (result.isPending || result.isFetching) {
		status = 'loading'
	} else if (result.isError || !Array.isArray(data)) {
		status = 'error'
	}

	return { nextPayments, status }
}
