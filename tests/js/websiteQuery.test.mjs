/**
 * 網站列表的搜尋與狀態篩選（issue #61）。執行：pnpm test:js
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'

import { buildSync } from 'esbuild'

const { outputFiles } = buildSync({
	entryPoints: ['js/src/pages/AdminApp/Dashboard/SiteList/websiteQuery.ts'],
	format: 'esm',
	write: false,
})
// 記住的拼法存在模組裡，每次載入新的一份才不會互相影響
let copy = 0
const load = () =>
	import(
		`data:text/javascript,${encodeURIComponent(`${outputFiles[0].text}\n//${copy++}`)}`
	)

const page = { page: 3, limit: 20 }

/** 模擬主機端：只認得 accepted 這個拼法，其他拼法回 400 */
const host = (accepted) => {
	const calls = []
	const get = async (params) => {
		calls.push(params)
		const unknown = Object.keys(params).some(
			(key) => /^web/.test(key) && key !== accepted
		)
		if (unknown) throw { response: { status: 400 } }
		return 'ok'
	}
	return { calls, get }
}

test('網址、Email、狀態各自和合併時，送出主機端認得的參數與目前頁數', async () => {
	const { queryWebsites } = await load()
	const { calls, get } = host('webisteKeyword')
	await queryWebsites({ keyword: '', status: '' }, page, get)
	await queryWebsites({ keyword: 'shop', status: '' }, page, get)
	await queryWebsites({ keyword: 'a@example.com', status: '' }, page, get)
	await queryWebsites({ keyword: '', status: 'stopped' }, page, get)
	await queryWebsites({ keyword: 'shop', status: 'running' }, page, get)
	assert.deepEqual(calls, [
		page,
		{ ...page, webisteKeyword: 'shop' },
		{ ...page, userKeyword: 'a@example.com' },
		{ ...page, status: 'stopped' },
		{ ...page, webisteKeyword: 'shop', status: 'running' },
	])
})

test('主機端改用正確拼法後，自動換過去並記住', async () => {
	const { queryWebsites } = await load()
	const { calls, get } = host('websiteKeyword')
	const filters = { keyword: 'shop', status: '' }
	assert.equal(await queryWebsites(filters, page, get), 'ok')
	assert.equal(await queryWebsites(filters, page, get), 'ok')
	assert.deepEqual(
		calls.map((params) => Object.keys(params)[2]),
		['webisteKeyword', 'websiteKeyword', 'websiteKeyword']
	)
})

test('與拼法無關的錯誤不重送，兩種拼法都失敗時回報原本的錯誤', async () => {
	const { queryWebsites } = await load()
	let count = 0
	const fail = (status) => async () => {
		count++
		throw { response: { status }, count }
	}
	await assert.rejects(
		queryWebsites({ keyword: 'shop', status: '' }, page, fail(500)),
		{ count: 1 }
	)
	await assert.rejects(
		queryWebsites({ keyword: '', status: 'x' }, page, fail(400)),
		{ count: 2 }
	)
	await assert.rejects(
		queryWebsites({ keyword: 'shop', status: '' }, page, fail(400)),
		{ count: 3 }
	)
	assert.equal(count, 4)
})

test('貼上完整網址時只留網域', async () => {
	const { normalizeKeyword } = await load()
	assert.equal(
		normalizeKeyword(' https://Shop.example.com:8080/wp-admin?a=1 '),
		'Shop.example.com'
	)
	assert.equal(normalizeKeyword(' a@example.com '), 'a@example.com')
})
