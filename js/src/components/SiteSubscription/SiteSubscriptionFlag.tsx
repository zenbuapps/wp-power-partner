import { Tag } from 'antd'

import { getSiteFlag, TOpenState, TSiteSubscription } from './siteSubscription'

/** 顯示在該站那一列：訂閱已結束但網站還開著，或訂閱有效但網站沒有打開 */
export const SiteSubscriptionFlag = ({
	site,
	openState,
}: {
	site?: TSiteSubscription
	openState: TOpenState
}) => {
	const flag = getSiteFlag(site, openState)
	if (!flag) return null

	return (
		<div
			style={{
				marginTop: 4,

				// 手機上右側是固定的操作欄，太寬會被蓋住
				maxWidth: 'min(248px, calc(100vw - 240px))',
				whiteSpace: 'normal',
				overflowWrap: 'anywhere',
			}}
		>
			<Tag
				color={flag.color}
				style={{ whiteSpace: 'normal', marginInlineEnd: 0 }}
			>
				{flag.title}
			</Tag>
			{flag.detail && (
				<div className="mt-1 text-xs text-gray-500">{flag.detail}</div>
			)}
		</div>
	)
}

/** 停用前的確認內容：網址、客戶、訂閱狀態 */
export const StopSiteDescription = ({
	domain,
	customer,
	site,
	isReady,
}: {
	domain: string

	/** 沒有綁定訂閱時顯示的客戶資料 */
	customer?: string
	site?: TSiteSubscription
	isReady: boolean
}) => {
	const names = [
		...new Set(site?.subscriptions.map((item) => item.customer).filter(Boolean)),
	]
	const subscriptions = site?.subscriptions
		.map(({ id, status }) => `#${id}（${status}）`)
		.join('、')

	return (
		<div style={{ maxWidth: 280, overflowWrap: 'anywhere' }}>
			<div>網址：{domain}</div>
			<div>客戶：{names.join('、') || customer || '查不到客戶資料'}</div>
			<div>
				訂閱：
				{subscriptions || (isReady ? '沒有綁定訂閱' : '目前查不到訂閱狀態')}
			</div>
			{site && !site.ended && (
				<div className="mt-1 text-red-500">
					這個網站還綁著有效的訂閱，停用後客戶的網站會無法開啟。
				</div>
			)}
		</div>
	)
}

/** 篩選結果的補充說明：主機端清單查不到的網站，不可當成已停用 */
export const MissingSitesNote = ({ count }: { count: number }) =>
	count > 0 ? (
		<div className="text-xs text-gray-500">
			另有 {count}{' '}
			個網站的訂閱已結束，但主機端的清單裡查不到，無法確認是否已停用（可能已刪除）。
		</div>
	) : null
