import { isAxiosError } from 'axios'
import { useRef, useState } from 'react'

import {
	evaluateDomainCheck,
	TDomainCheckResponse,
	TDomainCheckResult,
} from './domainCheck'

/** 檢查太久就放棄，不可讓客戶等在視窗上 */
export const DOMAIN_CHECK_TIMEOUT_MS = 20 * 1000

/** 變更域名視窗的 DNS 檢查：有疑慮時先顯示結果，再按一次才送出 */
export const useDomainCheck = () => {
	const [result, setResult] = useState<TDomainCheckResult | null>(null)
	const [isChecking, setIsChecking] = useState(false)
	const runIdRef = useRef(0)

	/** 關閉視窗或改了網域：清掉結果，還沒回來的檢查也不再採用 */
	const reset = () => {
		runIdRef.current += 1
		setResult(null)
		setIsChecking(false)
	}

	/** 回傳 true 表示已指對，可以直接送出 */
	const run = async (
		siteIp: string,
		request: () => Promise<{ data: TDomainCheckResponse }>
	): Promise<boolean> => {
		runIdRef.current += 1
		const runId = runIdRef.current
		setIsChecking(true)

		let next: TDomainCheckResult
		try {
			next = evaluateDomainCheck((await request()).data, siteIp)
		} catch (error) {
			const isLimited =
				isAxiosError<{ message?: string }>(error) &&
				error.response?.status === 429
			next = {
				type: 'unknown',
				reason: isLimited ? error.response?.data?.message : undefined,
			}
		}

		if (runId !== runIdRef.current) return false
		setIsChecking(false)
		if (next.type === 'ok') return true
		setResult(next)
		return false
	}

	return { result, isChecking, run, reset }
}
