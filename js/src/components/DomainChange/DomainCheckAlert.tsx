import { Alert, Button, Typography } from 'antd'
import { ReactNode } from 'react'

import { TDomainCheckResult } from './domainCheck'

const { Text } = Typography

const Ips = ({ current, expected }: { current: string; expected: string }) => (
	<div className="my-2">
		<div>
			目前的 IP：<Text strong>{current}</Text>
		</div>
		<div>
			應改成的 IP：
			<Text strong copyable>
				{expected}
			</Text>
		</div>
	</div>
)

const getContent = (
	result: Exclude<TDomainCheckResult, { type: 'ok' }>
): { type: 'info' | 'warning'; title: string; description: ReactNode } => {
	switch (result.type) {
		case 'proxied':
			return {
				type: 'info',
				title: '這個網域使用了 CDN 代理',
				description: (
					<>
						<div>
							查到的是代理（Cloudflare）的 IP，無法確認實際指向哪裡，不代表設定錯誤。
						</div>
						<Ips
							current={`${result.currentIps.join('、')}（代理）`}
							expected={result.expectedIp}
						/>
						<div>
							變更時主機要能直接查到網站 IP，否則會失敗。請先關閉代理（改成「僅
							DNS」），變更成功後再開啟。
						</div>
					</>
				),
			}
		case 'mismatch':
			return {
				type: 'warning',
				title: '網域還沒有指向這個網站',
				description: (
					<>
						<Ips
							current={result.currentIps.join('、')}
							expected={result.expectedIp}
						/>
						<div>
							請先修改網域的 A 紀錄再變更，否則會失敗。剛改好的話要等一段時間才會生效；如果有使用
							CDN 代理，請先關閉代理。
						</div>
					</>
				),
			}
		case 'empty':
			return {
				type: 'warning',
				title: '查不到這個網域的 A 紀錄',
				description: (
					<>
						<Ips current="沒有紀錄" expected={result.expectedIp} />
						<div>
							請確認網域沒有打錯，並新增 A 紀錄。剛設定好的話要等一段時間才會生效。
						</div>
					</>
				),
			}
		case 'taken':
			return {
				type: 'warning',
				title: '這個網域已被其他網站使用',
				description: '請改用其他網域，或先從原本的網站移除這個網域。',
			}
		case 'unknown':
			return {
				type: 'info',
				title: '目前無法檢查',
				description: `${result.reason || '檢查服務沒有回應'}。仍可以變更，請先自行確認 A 紀錄已指向網站 IP。`,
			}
	}
}

/** 變更域名視窗內的檢查結果 */
export const DomainCheckAlert = ({
	result,
	isChecking,
	onRecheck,
}: {
	result: TDomainCheckResult | null
	isChecking: boolean
	onRecheck: () => void
}) => {
	if (!result || result.type === 'ok') return null
	const { type, title, description } = getContent(result)

	return (
		<Alert
			type={type}
			showIcon
			role="status"
			message={title}
			description={
				<>
					<div>{description}</div>
					<Button
						size="small"
						className="mt-3"
						loading={isChecking}
						onClick={onRecheck}
					>
						重新檢查
					</Button>
				</>
			}
		/>
	)
}
