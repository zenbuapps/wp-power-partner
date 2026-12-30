/**
 * 換網域前的 DNS 檢查（issue #63）。執行：pnpm test:js
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'

import { buildSync } from 'esbuild'

const { outputFiles } = buildSync({
	entryPoints: ['js/src/components/DomainChange/domainCheck.ts'],
	format: 'esm',
	write: false,
})
const { evaluateDomainCheck, isCloudflareIp } = await import(
	`data:text/javascript;base64,${Buffer.from(outputFiles[0].contents).toString('base64')}`
)

const SITE_IP = '203.0.113.10'
const check = (a, extra = {}) =>
	evaluateDomainCheck(
		{ records: { a }, expectedIp: SITE_IP, available: true, ...extra },
		SITE_IP
	)

test('已指向網站 IP', () => {
	assert.deepEqual(check([SITE_IP]), { type: 'ok' })
	assert.deepEqual(check(['198.51.100.7', SITE_IP]), { type: 'ok' })
})

test('沒指對時列出目前與應改成的 IP', () => {
	assert.deepEqual(check(['198.51.100.7']), {
		type: 'mismatch',
		currentIps: ['198.51.100.7'],
		expectedIp: SITE_IP,
	})
})

test('CDN 代理不判定為錯誤', () => {
	assert.equal(check(['104.21.5.6', '172.67.1.2']).type, 'proxied')
})

test('沒有 A 紀錄', () => {
	assert.deepEqual(check([]), { type: 'empty', expectedIp: SITE_IP })
})

test('網域被其他網站使用時優先提示', () => {
	assert.equal(check([SITE_IP], { available: false }).type, 'taken')
})

test('回應看不懂時是無法檢查，不是沒指對', () => {
	for (const response of [null, undefined, '', '<html>', {}, { records: {} }]) {
		assert.equal(evaluateDomainCheck(response, SITE_IP).type, 'unknown')
	}
	assert.equal(evaluateDomainCheck({ records: { a: ['1.1.1.1'] } }, '').type, 'unknown')
})

test('舊版主機端只有紀錄時，用網站自己的 IP 比對', () => {
	assert.equal(evaluateDomainCheck({ records: { a: [SITE_IP] } }, SITE_IP).type, 'ok')
	assert.equal(
		evaluateDomainCheck({ records: { a: ['198.51.100.7'] }, expectedIp: null, available: null }, SITE_IP).type,
		'mismatch'
	)
})

test('Cloudflare 範圍的邊界', () => {
	for (const ip of ['104.16.0.0', '104.27.255.255', '172.64.0.0', '172.71.255.255', '198.41.128.0']) {
		assert.equal(isCloudflareIp(ip), true, ip)
	}
	for (const ip of ['104.15.255.255', '104.28.0.0', '172.72.0.0', '198.41.127.255', '999.1.1.1', '2606:4700::1']) {
		assert.equal(isCloudflareIp(ip), false, ip)
	}
})
