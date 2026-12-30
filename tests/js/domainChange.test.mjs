/**
 * 換網域狀態判斷（issue #59）。執行：pnpm test:js
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'

import { buildSync } from 'esbuild'

// 專案沒有測試框架，用既有的 esbuild 把 .ts 轉成可載入的模組
const { outputFiles } = buildSync({
	entryPoints: ['js/src/components/DomainChange/domainChange.ts'],
	format: 'esm',
	write: false,
})
const {
	getDomainChangeState,
	restoreTracked,
	shouldPoll,
	toDomainChange,
	TRACKED_TTL_MS,
	UNKNOWN_POLL_MS,
} = await import(
	`data:text/javascript;base64,${Buffer.from(outputFiles[0].contents).toString('base64')}`
)

const NEW = 'new.example.com'
const OLD = 'old.example.com'
const failure = (at) => ({ from: OLD, to: NEW, message: '原因', rolledBack: true, at })
const idle = { pendingAction: null, lastDomainSwitchFailure: null }
const pendingHost = { pendingAction: 'SWITCH_DOMAIN', pendingRequestId: 'r1' }
const accepted = { to: NEW, phase: 'accepted', sentAt: 100, settledAt: 100, requestId: 'r1' }

const state = (site, tracked, extra = {}) =>
	getDomainChangeState({
		change: toDomainChange(site),
		domain: OLD,
		tracked,
		dataUpdatedAt: 200,
		isQueryError: false,
		...extra,
	})

test('主機端收下後是變更中，不是成功', () => {
	assert.deepEqual(state(pendingHost, accepted), { type: 'pending', to: NEW })
})

test('送出前取得的列表不能當成這一次的結果', () => {
	const stale = { dataUpdatedAt: 99 }
	assert.equal(state(idle, accepted, stale).type, 'pending')
	assert.equal(state({ ...idle, lastDomainSwitchFailure: failure('t0') }, accepted, stale).type, 'pending')
	assert.equal(state(idle, accepted, { ...stale, isQueryError: true }).type, 'unknown')
})

test('主機端網域已更新才是成功', () => {
	assert.equal(state(idle, accepted, { domain: NEW }).type, 'success')
})

test('離開頁面後沒有本機紀錄，仍看得到變更中與失敗', () => {
	assert.equal(state(pendingHost).type, 'pending')
	const failed = state({ ...idle, lastDomainSwitchFailure: failure('t1') })
	assert.equal(failed.type, 'failed')
	assert.equal(failed.reason, '原因')
	assert.equal(state(idle).type, 'idle')
})

test('上一次的失敗紀錄不會變成這一次的結果', () => {
	const old = { ...idle, lastDomainSwitchFailure: failure('t0') }
	const unconfirmed = { ...accepted, phase: 'unconfirmed', previousFailureAt: 't0' }
	assert.equal(state(old, unconfirmed).type, 'unknown')
	assert.equal(state({ ...idle, lastDomainSwitchFailure: failure('t2') }, unconfirmed).type, 'failed')

	const rejected = { ...unconfirmed, phase: 'rejected', reason: '網域已被使用' }
	assert.equal(state(old, rejected).reason, '網域已被使用')
})

test('送出時回錯誤但主機端其實已開始，以主機端為準', () => {
	const rejected = { ...accepted, phase: 'rejected', reason: 'x', requestId: undefined }
	assert.equal(state(pendingHost, rejected).type, 'pending')
	assert.equal(state(idle, rejected, { domain: NEW }).type, 'success')
})

test('變更中查詢失敗時是查不到結果，並繼續查詢', () => {
	const unknown = state(pendingHost, accepted, { isQueryError: true })
	assert.equal(unknown.type, 'unknown')
	assert.equal(shouldPoll(unknown, accepted, 100 + UNKNOWN_POLL_MS - 1), true)
	assert.equal(shouldPoll(unknown, accepted, 100 + UNKNOWN_POLL_MS), false)
})

test('主機端沒有回報狀態時是已送出', () => {
	assert.equal(state({}, accepted).type, 'submitted')
})

test('進行中的是別人送出的另一次時，不顯示自己的網域', () => {
	assert.deepEqual(state({ ...pendingHost, pendingRequestId: 'r2' }, accepted), { type: 'pending', to: undefined })
})

test('其他操作進行中不算換網域', () => {
	assert.equal(state({ ...idle, pendingAction: 'BACKUP' }).type, 'idle')
})

test('還原紀錄：過期與已看過的不留，送出途中離開的視為未確認', () => {
	const restored = restoreTracked(
		{
			a: { ...accepted, phase: 'sending' },
			b: { ...accepted, phase: 'done' },
			c: { ...accepted, sentAt: 100 - TRACKED_TTL_MS },
			d: null,
		},
		100
	)
	assert.deepEqual(Object.keys(restored), ['a'])
	assert.equal(restored.a.phase, 'unconfirmed')
	assert.deepEqual(restoreTracked('壞資料', 100), {})
})
