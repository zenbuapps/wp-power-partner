/**
 * 網站列表的「訂閱已結束」標示與篩選（issue #62）。執行：pnpm test:js
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'

import { buildSync } from 'esbuild'

const { outputFiles } = buildSync({
	entryPoints: ['js/src/components/SiteSubscription/siteSubscription.ts'],
	format: 'esm',
	write: false,
})
const {
	fetchAllPages,
	getPowercloudOpenState,
	getSiteFlag,
	getWpcdOpenState,
	isWpcdSiteId,
	pickEndedSites,
	startWithRestore,
} = await import(
	`data:text/javascript,${encodeURIComponent(outputFiles[0].text)}`
)

const site = (extra = {}) => ({
	subscriptions: [{ id: 1, status: '已取消', customer: '客戶' }],
	ended: true,
	active: false,
	disable_at: null,
	progress: null,
	...extra,
})
const progress = (step) =>
	site({ progress: { step, reason: '主機端忙碌', next_at: '2026-12-31 10:00' } })

test('只標示訂閱已結束、而且沒有停用的網站', () => {
	assert.equal(getSiteFlag(undefined, 'open'), null)
	assert.equal(getSiteFlag(site({ ended: false }), 'open'), null)
	assert.equal(getSiteFlag(progress('failed'), 'closed'), null)
	assert.equal(getSiteFlag(site(), 'open').title, '訂閱已結束，網站還開著')
})

test('寬限期內只寫預計停用日期，不當成異常', () => {
	const flag = getSiteFlag(site({ disable_at: '2027-01-06 10:00' }), 'open')
	assert.deepEqual(flag, {
		color: 'default',
		title: '訂閱已結束',
		detail: '預計 2027-01-06 10:00 停用網站',
	})
})

test('停用進度：確認中、重試中、不再重試', () => {
	assert.match(getSiteFlag(progress('verifying'), 'open').title, /停用中/)
	assert.equal(
		getSiteFlag(progress('retrying'), 'open').detail,
		'停用失敗：主機端忙碌。將於 2026-12-31 10:00 自動重試'
	)
	assert.equal(
		getSiteFlag(progress('failed'), 'open').detail,
		'已不再自動重試停用：主機端忙碌。如需停用請手動處理'
	)
})

test('查不到目前狀態時寫無法確認，不當成已停用', () => {
	assert.equal(getPowercloudOpenState(undefined), 'unknown')
	assert.equal(getPowercloudOpenState('error'), 'unknown')
	assert.equal(getPowercloudOpenState('running'), 'open')
	assert.equal(getPowercloudOpenState('stopped'), 'closed')
	assert.equal(getWpcdOpenState('off'), 'closed')
	assert.equal(getWpcdOpenState(undefined), 'open')
	assert.equal(getWpcdOpenState('broken'), 'unknown')
	assert.match(getSiteFlag(site(), 'unknown').title, /無法確認/)
})

test('訂閱有效但網站停著時提示，開著或沒有有效訂閱時不提示', () => {
	const live = (step) => ({ ...progress(step), ended: false, active: true })
	const idle = site({ ended: false, active: true })
	assert.equal(getSiteFlag(idle, 'open'), null)
	assert.equal(getSiteFlag(idle, 'unknown'), null)
	assert.equal(getSiteFlag(live('starting'), 'open'), null)
	assert.equal(getSiteFlag(site({ ended: false }), 'closed'), null)

	assert.equal(getSiteFlag(idle, 'closed').title, '訂閱有效，網站沒有打開')
	assert.match(getSiteFlag(idle, 'closed').detail, /不會自動打開/)
	assert.equal(
		getSiteFlag(live('starting'), 'closed').detail,
		'主機端忙碌，將於 2026-12-31 10:00 再次確認'
	)
	assert.equal(
		getSiteFlag(live('start_failed'), 'closed').detail,
		'自動打開失敗：主機端忙碌。請手動啟用'
	)
	assert.match(getSiteFlag(live('start_failed'), 'unknown').title, /無法確認/)
})

test('停用途中或停用後恢復訂閱：說明是因訂閱結束而停的', () => {
	const live = (step, next_at) =>
		site({ ended: false, active: true, progress: { step, reason: 'x', next_at } })
	const restored = getSiteFlag(live('restored', '2026-12-31 10:00'), 'closed')
	assert.equal(restored.title, '訂閱有效，網站沒有打開')
	assert.equal(
		restored.detail,
		'停用網站的途中訂閱已恢復，將於 2026-12-31 10:00 確認，因訂閱結束而停的會自動打開'
	)
	assert.equal(
		getSiteFlag(live('restored', null), 'closed').detail,
		'停用網站的途中訂閱已恢復，稍後會自動確認，因訂閱結束而停的會自動打開'
	)
	assert.equal(
		getSiteFlag(live('stopped', null), 'closed').detail,
		'因訂閱結束而停用，恢復後沒有自動打開。請手動啟用'
	)
	assert.equal(getSiteFlag(live('stopped', null), 'open'), null)
	assert.equal(getSiteFlag(live('restored', null), 'open'), null)
})

test('篩選：只留還開著或無法確認的，清單裡沒有的另外計數', () => {
	const sites = [
		{ id: 'a', openState: 'open' },
		{ id: 'b', openState: 'closed' },
		{ id: 'c', openState: 'unknown' },
		{ id: 'd', openState: 'open' },
	]
	const { rows, missing } = pickEndedSites(
		sites,
		['a', 'b', 'c', 'gone'],
		(row) => row
	)
	assert.deepEqual(
		rows.map(({ id }) => id),
		['a', 'c']
	)
	assert.equal(missing, 1)
	assert.equal(isWpcdSiteId('5001'), true)
	assert.equal(isWpcdSiteId('aaaaaaaa-0000'), false)
})

test('逐頁抓完；抓不完時拋錯，不當成只有這些', async () => {
	const pages = [[1, 2], [3]]
	assert.deepEqual(
		await fetchAllPages(async (page) => ({ rows: pages[page - 1], total: 3 })),
		[1, 2, 3]
	)
	await assert.rejects(
		fetchAllPages(async (page) => ({ rows: page === 1 ? [1] : [], total: 3 }))
	)
	assert.deepEqual(await fetchAllPages(async () => ({ rows: [], total: 0 })), [])
})

test('手動啟用：先取消自動處理再送出，失敗時才還原', async () => {
	const run = async (start) => {
		const calls = []
		const result = await startWithRestore({
			cancel: async () => calls.push('cancel') && 'token-1',
			start: async () => {
				calls.push('start')
				return start()
			},
			restore: async (...args) => calls.push(args),
		}).catch((error) => error)
		return { calls, result }
	}
	const fail = (response) => async () => {
		throw Object.assign(new Error('Network Error'), { response })
	}

	assert.deepEqual(await run(async () => 'ok'), {
		calls: ['cancel', 'start'],
		result: 'ok',
	})

	const rejected = await run(fail({ status: 409 }))
	assert.deepEqual(rejected.calls.at(-1), ['token-1', true, rejected.result])
	assert.equal(rejected.result.response.status, 409)

	// 5xx 或沒有回應：可能已經開始啟用
	assert.equal((await run(fail({ status: 502 }))).calls.at(-1)[1], false)
	assert.equal((await run(fail(undefined))).calls.at(-1)[1], false)
})
