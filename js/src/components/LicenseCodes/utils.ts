import React from 'react'

export const getInfo = (selectedRowKeys:React.Key[]) => {
	const label = selectedRowKeys.length ? '修改' : '新增'
	const isEdit = !!selectedRowKeys.length
	const isCreate = !isEdit
	const isSingleEdit = selectedRowKeys.length === 1

	return {
		label,
		isEdit,
		isCreate,
		isSingleEdit
	}
}

/**
 * 把訂閱 id 統一成數字；0、空值、非數字代表沒有綁定訂閱，回傳 0
 *
 * API 在不同版本回傳過字串與數字兩種 id，比對前一律先經過這裡
 */
export const toSubscriptionId = (value: unknown): number => {
	const id = Number(value)
	return Number.isInteger(id) && id > 0 ? id : 0
}

/** 去除未綁定與重複的訂閱 id 並排序，讓相同的一組訂閱得到相同的 queryKey */
export const normalizeSubscriptionIds = (values: unknown[]): number[] =>
	Array.from(new Set(values.map(toSubscriptionId)))
		.filter((id) => id > 0)
		.sort((a, b) => a - b)
