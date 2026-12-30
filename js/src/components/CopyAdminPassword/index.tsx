import { CheckOutlined, CopyOutlined } from '@ant-design/icons'
import { Button, Typography } from 'antd'
import { isAxiosError } from 'axios'
import { useState } from 'react'

import { powerCloudAxios, usePowerCloudAxiosWithApiKey } from '@/api'

const { Text } = Typography

type TCopyPasswordProps = {
	/** 按下複製時才呼叫；主機每次都會留存取紀錄 */
	fetchPassword: () => Promise<string>
	mask?: string
	/** 把錯誤轉成要顯示的文字；回傳空值時用預設說明 */
	getError?: (error: unknown) => string | undefined
}

/** 經銷商後台直接打主機的錯誤說明；本站 proxy（前台）的說明由 PHP 決定 */
const ADMIN_ERROR_MESSAGES: Record<number, string> = {
	401: 'Powercloud 連線已失效，請到「新架構權限」重新登入',
	403: '這個 Powercloud 帳號沒有權限查看此網站的密碼',
	404: '這個網站沒有保存管理員密碼',
}

/**
 * 複製 WordPress 管理員密碼。
 * 新架構的網站清單不再帶明文密碼，按下複製時才取，複製成功後不留在畫面或 state。
 * 結果直接顯示在按鈕旁，不用 antd 的 message：前台在 Shadow DOM 裡，全域 message 會逸出而沒有樣式。
 */
export const CopyPassword = ({
	fetchPassword,
	mask = '••••••••',
	getError,
}: TCopyPasswordProps) => {
	const [loading, setLoading] = useState(false)
	const [copied, setCopied] = useState(false)
	const [error, setError] = useState('')
	/** 瀏覽器不讓程式寫入剪貼簿時（http 網站、Safari），直接顯示讓使用者自己選取 */
	const [fallback, setFallback] = useState('')

	const handleCopy = async () => {
		setLoading(true)
		setCopied(false)
		setError('')
		setFallback('')
		let password: string
		try {
			password = await fetchPassword()
		} catch (e) {
			setError(getError?.(e) || '無法取得密碼，請稍後再試')
			setLoading(false)
			return
		}
		try {
			await navigator.clipboard.writeText(password)
			setCopied(true)
			setTimeout(() => setCopied(false), 3000)
		} catch {
			setFallback(password)
		} finally {
			setLoading(false)
		}
	}

	return (
		<span>
			{fallback ? (
				<Text code className="select-all">
					{fallback}
				</Text>
			) : (
				<Text>{mask}</Text>
			)}
			<Button
				type="link"
				size="small"
				title="複製密碼（會留下查看紀錄）"
				aria-label="複製管理員密碼"
				loading={loading}
				icon={copied ? <CheckOutlined /> : <CopyOutlined />}
				onClick={handleCopy}
			/>
			{copied && <Text type="success">已複製</Text>}
			{fallback && <Text type="secondary">請手動選取複製</Text>}
			{error && <Text type="danger">{error}</Text>}
		</span>
	)
}

/** wp-admin 用：以經銷商的 API key 直接向主機取。前台沒有 key，要走本站 proxy */
export const CopyAdminPassword = ({
	websiteId,
	mask,
}: {
	websiteId: string
	mask?: string
}) => {
	const instance = usePowerCloudAxiosWithApiKey(powerCloudAxios)
	return (
		<CopyPassword
			mask={mask}
			getError={(e) =>
				isAxiosError(e)
					? ADMIN_ERROR_MESSAGES[e.response?.status ?? 0]
					: undefined
			}
			fetchPassword={() =>
				instance
					.post<{
						password: string
					}>(`/wordpress/${websiteId}/admin-password`, {})
					.then((res) => res.data.password)
			}
		/>
	)
}
