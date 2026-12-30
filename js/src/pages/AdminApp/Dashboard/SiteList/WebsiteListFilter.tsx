import { Button, Input, Select } from 'antd'
import { useEffect, useState } from 'react'
import {
	EMPTY_FILTERS,
	hasFilters,
	normalizeKeyword,
	WebsiteFilters,
} from './websiteQuery'

const STATUS_OPTIONS = [
	{ label: '全部狀態', value: '' },
	{ label: '運行中', value: 'running' },
	{ label: '已停止', value: 'stopped' },
	{ label: '處理中', value: 'updating' },
	{ label: '建置中', value: 'creating' },
	{ label: '等待建立', value: 'pending' },
	{ label: '異常', value: 'error' },
	{ label: '刪除中', value: 'deleting' },
]

type WebsiteListFilterProps = {
	filters: WebsiteFilters
	onChange: (filters: WebsiteFilters) => void
}

const WebsiteListFilter = ({ filters, onChange }: WebsiteListFilterProps) => {
	const [input, setInput] = useState(filters.keyword)

	// 從列表的「清除條件」清空時，輸入框要跟著清空
	useEffect(() => setInput(filters.keyword), [filters.keyword])

	const search = (value: string) => {
		const keyword = normalizeKeyword(value)
		setInput(keyword)
		onChange({ ...filters, keyword })
	}

	return (
		<div className="flex flex-wrap items-center gap-2">
			<Input.Search
				style={{ width: 320, maxWidth: '100%' }}
				placeholder="搜尋網址或客戶 Email"
				aria-label="搜尋網址或客戶 Email"
				allowClear
				enterButton
				value={input}
				onChange={(event) => setInput(event.target.value)}
				onSearch={search}
			/>
			<Select
				className="w-32"
				aria-label="依狀態篩選"
				value={filters.status}
				options={STATUS_OPTIONS}
				onChange={(status) =>
					onChange({ keyword: normalizeKeyword(input), status })
				}
			/>
			{hasFilters(filters) && (
				<Button type="link" onClick={() => onChange(EMPTY_FILTERS)}>
					清除條件
				</Button>
			)}
		</div>
	)
}

export default WebsiteListFilter
