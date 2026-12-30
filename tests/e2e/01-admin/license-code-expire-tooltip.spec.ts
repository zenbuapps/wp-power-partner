/**
 * 授權碼「期限」提示 — 下次付款日
 *
 * 雲端與下次付款日 API 都以 page.route 攔截，不會連到外部。
 * /wp-json/ 與純文字永久連結（?rest_route=）兩種網址格式都能執行。
 */
import { test, expect, type Page, type Route } from '@playwright/test'
import { API, URLS } from '../fixtures/test-data.js'

const PAGE_SIZE = 10
const TOTAL = 12
const FIRST_SUBSCRIPTION_ID = 501

/** 2027-03-15 12:00 UTC，任何時區都落在 2027 年 3 月 */
const NEXT_PAYMENT_TIME = 1805112000

type NextPayment = { id: number | string; time: number }

const licenseCodes = Array.from({ length: TOTAL }, (_, i) => ({
	id: i + 1,
	post_status: 'activated',
	code: `E2E-CODE-${String(i + 1).padStart(4, '0')}`,
	is_subscription: true,
	subscription_id: FIRST_SUBSCRIPTION_ID + i,
	customer_id: 1,
	expire_date: 0,
	domain: 'e2e.example.test',
	product_slug: 'e2e',
	product_name: 'E2E 商品',
	post_date: '2026-01-01 00:00:00',
	post_modified: '2026-01-01 00:00:00',
	rate: 1,
	limit_type: 'unlimited',
	limit_value: '',
	limit_unit: '',
}))

/** REST 路徑；純文字永久連結時路徑在 rest_route 參數裡 */
const restPath = (url: URL): string =>
	url.searchParams.get('rest_route') ?? url.pathname

const requestedIds = (route: Route): number[] =>
	[...new URL(route.request().url()).searchParams.entries()]
		.filter(([key]) => key.startsWith('ids'))
		.map(([, value]) => Number(value))

/** 攔截 API 並開啟授權碼管理 tab */
const openLicenseCodes = async (
	page: Page,
	handleNextPayment: (route: Route) => Promise<void>,
) => {
	await page.route('**/power-partner/connection*', (route) =>
		route.fulfill({
			json: {
				status: 200,
				message: '',
				data: { user_id: '1', email: 'e2e@example.test' },
				connection: { mode: 'dealer', migration: 'done', message: '' },
			},
		}),
	)
	await page.route('**/power-partner/cloud/**', (route) => {
		const url = new URL(route.request().url())
		if (restPath(url).endsWith('/license-codes/products')) {
			return route.fulfill({ json: [] })
		}
		if (!restPath(url).endsWith('/cloud/license-codes')) {
			return route.fulfill({
				json: { data: { list: [], pagination: { total: 0 } } },
			})
		}
		const offset = Number(url.searchParams.get('offset') ?? 0)
		return route.fulfill({
			json: {
				data: {
					list: licenseCodes.slice(offset, offset + PAGE_SIZE),
					pagination: {
						current: offset / PAGE_SIZE + 1,
						pageSize: PAGE_SIZE,
						total: TOTAL,
					},
				},
			},
		})
	})
	await page.route(`**/${API.subscriptionsNextPayment}*`, handleNextPayment)

	await page.goto(URLS.adminPartner)
	await page.getByRole('tab', { name: '授權碼管理' }).click()
}

/** 移到指定授權碼的期限圖示上，檢查提示文字 */
const expectTooltip = async (page: Page, code: string, text: string | RegExp) => {
	await page.mouse.move(0, 0)
	await page
		.getByRole('row')
		.filter({ hasText: code })
		.locator('.anticon-info-circle')
		.hover()
	await expect(
		page.locator('.ant-tooltip:not(.ant-tooltip-hidden)').filter({ hasText: text }),
	).toBeVisible()
}

test.describe('授權碼期限提示', () => {
	for (const [label, toId] of [
		['數字', (id: number) => id],
		['字串', (id: number) => String(id)],
	] as const) {
		test(`P0: API 回傳${label} id 時顯示下次付款日，沒有下次付款日才顯示已關閉`, async ({ page }) => {
			await openLicenseCodes(page, (route) =>
				route.fulfill({
					json: requestedIds(route).map(
						(id): NextPayment => ({
							id: toId(id),
							time: id === FIRST_SUBSCRIPTION_ID + 1 ? 0 : NEXT_PAYMENT_TIME,
						}),
					),
				}),
			)

			await expectTooltip(page, 'E2E-CODE-0001', /於 2027-03-1\d .* 自動續約/)
			await expectTooltip(page, 'E2E-CODE-0002', '已關閉自動續約')
		})
	}

	test('P0: 換到第 2 頁會查詢該頁的訂閱', async ({ page }) => {
		const requests: number[][] = []
		await openLicenseCodes(page, (route) => {
			const ids = requestedIds(route)
			requests.push(ids)
			return route.fulfill({
				json: ids.map((id): NextPayment => ({ id, time: NEXT_PAYMENT_TIME })),
			})
		})
		await expectTooltip(page, 'E2E-CODE-0001', /於 2027-03/)

		await page.locator('.ant-pagination-item-2').click()

		await expectTooltip(page, 'E2E-CODE-0011', /於 2027-03/)
		expect(requests.at(-1)).toEqual([511, 512])
	})

	test('P1: 查詢完成前顯示載入中，不顯示已關閉', async ({ page }) => {
		let release = () => {}
		const held = new Promise<void>((resolve) => {
			release = resolve
		})
		await openLicenseCodes(page, async (route) => {
			await held
			await route.fulfill({
				json: requestedIds(route).map((id): NextPayment => ({ id, time: 0 })),
			})
		})

		await expectTooltip(page, 'E2E-CODE-0001', '下次付款日載入中')
		release()
		await expectTooltip(page, 'E2E-CODE-0001', '已關閉自動續約')
	})

	test('P1: 查詢失敗時提示無法取得，不顯示已關閉', async ({ page }) => {
		await openLicenseCodes(page, (route) =>
			route.fulfill({ status: 500, json: { code: 'e2e', message: 'e2e' } }),
		)

		await expectTooltip(page, 'E2E-CODE-0001', '暫時無法取得下次付款日')
	})
})
