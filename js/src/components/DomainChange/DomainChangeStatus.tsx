import {
	CheckCircleFilled,
	CloseCircleFilled,
	ExclamationCircleFilled,
	InfoCircleFilled,
	LoadingOutlined,
} from '@ant-design/icons'
import { Alert, Button } from 'antd'

import { TDomainChangeState } from './domainChange'

const ICONS = {
	info: <InfoCircleFilled style={{ color: '#1677ff' }} />,
	success: <CheckCircleFilled style={{ color: '#52c41a' }} />,
	warning: <ExclamationCircleFilled style={{ color: '#faad14' }} />,
	error: <CloseCircleFilled style={{ color: '#ff4d4f' }} />,
}

const getContent = (
	state: Exclude<TDomainChangeState, { type: 'idle' }>
): {
	type: 'info' | 'success' | 'warning' | 'error'
	title: string
	description?: string
} => {
	const target = state.to ? `新網域：${state.to}` : ''

	switch (state.type) {
		case 'pending':
			return {
				type: 'info',
				title: '網域變更中',
				description: `${target ? `${target}。` : ''}通常需要幾分鐘，可以先離開此頁`,
			}
		case 'success':
			return {
				type: 'success',
				title: '網域變更成功',
				description: target,
			}
		case 'submitted':
			return {
				type: 'info',
				title: '已送出，請稍後確認',
				description: target,
			}
		case 'unknown':
			return {
				type: 'warning',
				title: '目前查不到結果',
				description: `${target ? `${target}。` : ''}變更可能仍在進行，請稍後重新整理確認`,
			}
		case 'failed': {
			const effect =
				state.source === 'host' && !state.rolledBack
					? '網站可能無法正常開啟，請聯絡網站服務商'
					: '網站仍使用原本的網域'
			return {
				type: 'error',
				title: '網域變更失敗',
				description: `${target ? `${target}。` : ''}${effect}。原因：${state.reason}`,
			}
		}
	}
}

/** 顯示在該站那一列的換網域狀態 */
export const DomainChangeStatus = ({
	state,
	onDismiss,
}: {
	state?: TDomainChangeState
	onDismiss: () => void
}) => {
	if (!state || state.type === 'idle') return null
	const { type, title, description } = getContent(state)

	return (
		<Alert
			type={type}
			message={
				<span style={{ fontSize: 14, fontWeight: 600 }}>
					{state.type === 'pending' ? <LoadingOutlined /> : ICONS[type]} {title}
				</span>
			}
			description={
				<div style={{ fontSize: 13 }}>
					<div>{description}</div>
					{state.type !== 'pending' && (
						<Button
							type="link"
							size="small"
							style={{ padding: 0 }}
							onClick={onDismiss}
						>
							我知道了
						</Button>
					)}
				</div>
			}
			style={{
				marginTop: 8,
				padding: '8px 10px',

				// 手機上右側是固定的操作欄，框太寬會被蓋住
				width: 'min(248px, calc(100vw - 240px))',
				whiteSpace: 'normal',
				overflowWrap: 'anywhere',
			}}
		/>
	)
}
