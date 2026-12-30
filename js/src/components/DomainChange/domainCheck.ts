/**
 * 換網域前的 DNS 檢查（issue #63）
 *
 * 只提醒、不擋住送出：最後仍以主機端的檢查為準。
 * 這個檔案不依賴 React，由 tests/js/domainCheck.test.mjs 測試。
 */

export type TDomainCheckResult =
	/** 已指向網站 IP */
	| { type: 'ok' }

	/** 查到的是 CDN 代理的 IP，看不出實際指向 */
	| { type: 'proxied'; currentIps: string[]; expectedIp: string }
	| { type: 'mismatch'; currentIps: string[]; expectedIp: string }

	/** 沒有 A 紀錄 */
	| { type: 'empty'; expectedIp: string }

	/** 平台上有其他網站在用這個網域 */
	| { type: 'taken' }

	/** 檢查服務沒有回應或回應看不懂 */
	| { type: 'unknown'; reason?: string }

/** 主機端 GET /dns/check 的回應；前台由 PHP 整理成相同格式。舊版主機端只有 records */
export type TDomainCheckResponse = {
	records?: { a?: unknown }
	expectedIp?: unknown
	available?: unknown
}

/** Cloudflare 公布的 IPv4 範圍（https://www.cloudflare.com/ips-v4） */
const CLOUDFLARE_IPV4 = [
	'173.245.48.0/20',
	'103.21.244.0/22',
	'103.22.200.0/22',
	'103.31.4.0/22',
	'141.101.64.0/18',
	'108.162.192.0/18',
	'190.93.240.0/20',
	'188.114.96.0/20',
	'197.234.240.0/22',
	'198.41.128.0/17',
	'162.158.0.0/15',
	'104.16.0.0/13',
	'104.24.0.0/14',
	'172.64.0.0/13',
	'131.0.72.0/22',
]

const isIpv4 = (value: unknown): value is string =>
	typeof value === 'string' &&
	/^\d{1,3}(\.\d{1,3}){3}$/.test(value) &&
	value.split('.').every((part) => Number(part) <= 255)

const toNumber = (ip: string) =>
	ip.split('.').reduce((sum, part) => sum * 256 + Number(part), 0)

export const isCloudflareIp = (ip: string): boolean =>
	isIpv4(ip) &&
	CLOUDFLARE_IPV4.some((range) => {
		const [base, bits] = range.split('/')
		const size = 2 ** (32 - Number(bits))
		return Math.floor(toNumber(ip) / size) === toNumber(base) / size
	})

export const evaluateDomainCheck = (
	response: TDomainCheckResponse | null | undefined,
	siteIp: string
): TDomainCheckResult => {
	if (response?.available === false) return { type: 'taken' }

	const records = response?.records?.a
	const expectedIp = [response?.expectedIp, siteIp].find(isIpv4)
	if (!Array.isArray(records) || !expectedIp) return { type: 'unknown' }

	const currentIps = records.filter(isIpv4)
	if (!currentIps.length) return { type: 'empty', expectedIp }
	if (currentIps.includes(expectedIp)) return { type: 'ok' }

	return {
		type: currentIps.some(isCloudflareIp) ? 'proxied' : 'mismatch',
		currentIps,
		expectedIp,
	}
}
