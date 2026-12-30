import { useQueries } from '@tanstack/react-query'
import { chunk } from 'lodash-es'

import { axios } from '@/api'
import { kebab } from '@/utils'

import { TSiteSubscription } from './siteSubscription'

const QUERY_KEY = 'get_site_subscriptions'

/** 端點一次最多查 100 個；分小一點，網址也不會太長 */
const CHUNK_SIZE = 50

/** 查詢網站對應的訂閱狀態，只讀本站資料；沒有綁定訂閱的網站不在 map 裡 */
export const useSiteSubscriptions = (siteIds: string[], enabled = true) =>
	useQueries({
		queries: chunk(siteIds, CHUNK_SIZE).map((ids) => ({
			queryKey: [QUERY_KEY, ids],
			queryFn: async () => {
				const { data } = await axios.get<Record<string, TSiteSubscription>>(
					`/${kebab}/site-subscriptions`,
					{ params: { site_ids: ids } }
				)
				return data
			},
			enabled,
		})),
		combine: (results) => ({
			siteSubscriptions: Object.assign(
				{},
				...results.map(({ data }) => data)
			) as Record<string, TSiteSubscription | undefined>,
			isReady: results.every(({ isSuccess }) => isSuccess),
			refetch: () => results.forEach((result) => result.refetch()),
		}),
	})

/** 訂閱已結束、而且不在寬限期內的網站 id */
export const fetchEndedSiteIds = async (): Promise<string[]> => {
	const { data } = await axios.get<{ site_ids: string[] }>(
		`/${kebab}/ended-sites`
	)
	return data.site_ids
}

/**
 * 手動啟用或停止新架構網站前呼叫：之後不再自動停用或打開。失敗時不擋住操作，重試前仍會再查主機端狀態
 *
 * @return 啟用失敗時還原用的 token
 */
export const cancelDisableRetry = (siteId: string): Promise<string | null> =>
	axios
		.post<{ token?: string }>(`/${kebab}/site-disable-retry/cancel`, {
			site_id: siteId,
		})
		.then(({ data }) => data.token ?? null)
		.catch(() => null)

/** 手動啟用失敗後呼叫：留下訂單備註，並恢復原本的自動處理 */
export const restoreDisableRetry = (params: {
	site_id: string
	token: string | null
	reason: string
	rejected: boolean
}) =>
	axios
		.post(`/${kebab}/site-disable-retry/restore`, params)
		.catch(() => null)
