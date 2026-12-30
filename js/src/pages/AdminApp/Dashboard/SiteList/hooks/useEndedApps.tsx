import { useQuery } from '@tanstack/react-query'
import type { TableProps } from 'antd'

import { cloudAxios } from '@/api'
import type {
	DataType,
	DataTypeWithSubscriptionIds,
} from '@/components/SiteListTable/types'
import {
	fetchAllPages,
	fetchEndedSiteIds,
	getWpcdOpenState,
	isWpcdSiteId,
	pickEndedSites,
} from '@/components/SiteSubscription'

const PAGE_SIZE = 100

/** 舊架構：訂閱已結束、網站還開著的站。雲端不知道訂閱狀態，只能抓完整份清單再比對 */
export const useEndedApps = ({
	user_id,
	enabled,
}: {
	user_id: string
	enabled: boolean
}) => {
	const { data, isFetching, isError } = useQuery({
		// 與列表共用 'apps' 前綴，手動停用後會一起更新
		queryKey: ['apps', 'ended', user_id],
		queryFn: async () => {
			const endedIds = (await fetchEndedSiteIds()).filter(isWpcdSiteId)
			if (!endedIds.length) return { rows: [], missing: 0 }

			const all = await fetchAllPages<DataType>(async (page) => {
				const response = await cloudAxios.get('/apps', {
					params: {
						user_id,
						offset: (page - 1) * PAGE_SIZE,
						numberposts: PAGE_SIZE,
					},
				})
				const { list, pagination } = response.data?.data ?? {}
				if (!Array.isArray(list)) throw new Error('雲端回應格式錯誤')
				return { rows: list, total: Number(pagination?.total ?? 0) }
			})
			return pickEndedSites(all, endedIds, (site) => ({
				id: String(site.ID),
				openState: getWpcdOpenState(site.wpapp_site_status),
			}))
		},
		enabled: enabled && !!user_id,
	})

	return {
		isError,
		missing: data?.missing ?? 0,
		tableProps: {
			loading: isFetching,
			size: 'small',
			dataSource: (data?.rows ?? []).map((site) => ({
				...site,
				subscription_ids: [],
			})),
			pagination: {
				showSizeChanger: true,
				showTotal: (total) => `共 ${total} 筆`,
			},
			scroll: { x: 860 },
			locale: isError ? undefined : { emptyText: '沒有符合條件的網站' },
		} as TableProps<DataTypeWithSubscriptionIds>,
	}
}
