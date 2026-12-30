/**
 * 新架構網站列表的查詢條件。不依賴 React，由 tests/js/websiteQuery.test.mjs 測試。
 */
export type WebsiteFilters = {
	keyword: string
	status: string

	/** 只看訂閱已結束、網站還開著的站（issue #62） */
	endedOnly: boolean
}

export const EMPTY_FILTERS: WebsiteFilters = {
	keyword: '',
	status: '',
	endedOnly: false,
}

/**
 * 主機端目前的網站關鍵字參數名是拼錯的 webisteKeyword，而且收到不認得的參數會回 400
 * （這也是搜尋當初失效的原因）。兩種拼法都支援，主機端日後改名時外掛不必更新。
 */
const SITE_KEYWORD_PARAMS = ['webisteKeyword', 'websiteKeyword'] as const

let siteKeywordParam: string = SITE_KEYWORD_PARAMS[0]

/** 貼上完整網址時只留網域，其餘輸入只去頭尾空白 */
export const normalizeKeyword = (input: string): string => {
	const keyword = input.trim()
	return /^https?:\/\//i.test(keyword)
		? keyword.replace(/^https?:\/\//i, '').replace(/[/?#:].*$/, '')
		: keyword
}

/** 有 @ 就是找客戶 Email，否則找網址 */
const isEmailKeyword = (keyword: string) => keyword.includes('@')

export const hasFilters = ({ keyword, status, endedOnly }: WebsiteFilters) =>
	!!keyword || !!status || endedOnly

const toParams = (
	{ keyword, status }: WebsiteFilters,
	{ page, limit }: { page: number; limit: number },
	keywordParam: string
): Record<string, string | number> => ({
	page,
	limit,
	...(keyword && {
		[isEmailKeyword(keyword) ? 'userKeyword' : keywordParam]: keyword,
	}),
	...(status && { status }),
})

export const isBadRequest = (error: unknown): boolean =>
	(error as { response?: { status?: number } } | null)?.response?.status === 400

/** 依條件查詢；主機端不認得網站關鍵字的參數名時，換另一種拼法並記住 */
export const queryWebsites = async <T>(
	filters: WebsiteFilters,
	pagination: { page: number; limit: number },
	get: (params: Record<string, string | number>) => Promise<T>
): Promise<T> => {
	const { keyword } = filters
	try {
		return await get(toParams(filters, pagination, siteKeywordParam))
	} catch (error) {
		if (!keyword || isEmailKeyword(keyword) || !isBadRequest(error)) throw error
		const other =
			SITE_KEYWORD_PARAMS.find((param) => param !== siteKeywordParam) ??
			siteKeywordParam
		try {
			const result = await get(toParams(filters, pagination, other))
			siteKeywordParam = other
			return result
		} catch {
			throw error
		}
	}
}
