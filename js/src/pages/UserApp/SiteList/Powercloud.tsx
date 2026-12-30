import {
	EditOutlined,
	GlobalOutlined,
	LinkOutlined,
	PlayCircleOutlined,
	ReloadOutlined,
	StopOutlined,
} from '@ant-design/icons'
import { useQuery, useMutation } from '@tanstack/react-query'
import {
	Alert,
	Button,
	Empty,
	Form,
	Input,
	Modal,
	notification,
	Popconfirm,
	Space,
	Spin,
	Table,
	Tag,
	Tooltip,
	Typography,
} from 'antd'
import type { ColumnsType } from 'antd/es/table'
import { useSetAtom } from 'jotai'
import { useEffect, useRef, useState } from 'react'

import { axios } from '@/api'
import {
	DOMAIN_CHECK_TIMEOUT_MS,
	DomainChangeStatus,
	DomainCheckAlert,
	TDomainCheckResponse,
	TDomainChange,
	useDomainChanges,
	useDomainCheck,
} from '@/components/DomainChange'
import { globalLoadingAtom } from '@/pages/UserApp/atom'
import { getErrorMessage, kebab } from '@/utils'

const { Text, Link } = Typography

const statusColorMap: Record<string, string> = {
	creating: 'processing',
	running: 'success',
	stopped: 'warning',
	deleting: 'error',
	updating: 'processing',
	error: 'error',
}

const statusTextMap: Record<string, string> = {
	creating: '建置中',
	running: '運行中',
	stopped: '已停止',
	deleting: '刪除中',
	updating: '處理中',
	error: '異常',
}

/** 本站 proxy 的路徑：瀏覽器不持有 PowerCloud API key，歸屬與欄位都由 PHP 決定 */
const SITES_PATH = `/${kebab}/powercloud/sites`

/** 欄位由 CustomerSites::PUBLIC_FIELDS 決定 */
interface IWebsite {
	id: string
	name: string
	domain?: string
	primaryDomain?: string
	subDomain?: string
	wildcardDomain?: string
	status: string
	adminEmail: string
	adminPassword: string
	ipAddress: string
	memo?: string
	createdAt: string
	domainChange: TDomainChange
}

interface IWebsiteResponse {
	data: IWebsite[]
	total: number
}

const getDomain = (website: IWebsite): string => {
	return (
		website.primaryDomain ||
		website.domain ||
		website.subDomain ||
		website.wildcardDomain ||
		''
	)
}

const Powercloud = () => {
	const setGlobalLoading = useSetAtom(globalLoadingAtom)

	const {
		data,
		isLoading,
		isError,
		error,
		refetch,
		isFetching,
		dataUpdatedAt,
	} = useQuery({
		queryKey: ['powercloud-websites-user'],
		queryFn: () => axios.get<IWebsiteResponse>(SITES_PATH),
	})

	// Shadow DOM 容器與通知 context（App2 前臺包在 react-shadow Shadow Root 內，
	// antd 彈層需綁定 containerRef 才不會逸出而樣式失效）
	const containerRef = useRef<HTMLDivElement>(null)
	const [api, contextHolder] = notification.useNotification({
		placement: 'bottomRight',
		duration: 10,
		getContainer: () => containerRef.current as HTMLElement,
	})

	const { mutate: startWebsite } = useMutation({
		mutationFn: (id: string) => axios.post(`${SITES_PATH}/${id}/start`),
		onSuccess: () => refetch(),
		onError: (mutationError) => {
			api.error({
				message: '啟動站台失敗',
				description: getErrorMessage(mutationError, '請稍後再試'),
			})
		},
	})

	const { mutate: stopWebsite } = useMutation({
		mutationFn: (id: string) => axios.post(`${SITES_PATH}/${id}/stop`),
		onSuccess: () => refetch(),
		onError: (mutationError) => {
			api.error({
				message: '停止站台失敗',
				description: getErrorMessage(mutationError, '請稍後再試'),
			})
		},
	})

	// 變更域名 Modal 狀態與表單
	const [isChangeDomainModalOpen, setIsChangeDomainModalOpen] = useState(false)
	const [selectedWebsite, setSelectedWebsite] = useState<IWebsite | null>(null)
	const [form] = Form.useForm()
	const domainCheck = useDomainCheck()

	/**
	 * 開啟變更域名 Modal
	 * @param website 目標站台
	 */
	const handleShowChangeDomainModal = (website: IWebsite) => {
		setSelectedWebsite(website)
		setIsChangeDomainModalOpen(true)
		form.setFieldsValue({ newDomain: '' })
		domainCheck.reset()
	}

	const closeChangeDomainModal = () => {
		setIsChangeDomainModalOpen(false)
		form.resetFields()
		domainCheck.reset()
	}

	const submitChangeDomain = (website: IWebsite, newDomain: string) => {
		closeChangeDomainModal()
		domainChanges.submit(toChangeTarget(website), newDomain, async () => {
			const response = await axios.post<{ request_id?: string }>(
				`${SITES_PATH}/${website.id}/domain`,
				{ domain: newDomain }
			)
			return response.data?.request_id
		})
	}

	/** 先檢查網域指向；已指對就直接送出，否則顯示結果 */
	const handleCheckDomain = async () => {
		const values = await form.validateFields().catch(() => null)
		if (!values || !selectedWebsite) return
		const website = selectedWebsite
		const newDomain: string = values.newDomain

		const isReady = await domainCheck.run(website.ipAddress, () =>
			axios.post<TDomainCheckResponse>(
				`${SITES_PATH}/${website.id}/domain-check`,
				{ domain: newDomain },
				{ timeout: DOMAIN_CHECK_TIMEOUT_MS }
			)
		)
		if (isReady) submitChangeDomain(website, newDomain)
	}

	/** 看過檢查結果後仍要送出，不擋住 */
	const handleChangeDomain = async () => {
		if (!domainCheck.result) {
			handleCheckDomain()
			return
		}
		const values = await form.validateFields().catch(() => null)
		if (values && selectedWebsite) {
			submitChangeDomain(selectedWebsite, values.newDomain)
		}
	}

	const websites = data?.data?.data || []

	const toChangeTarget = (website: IWebsite) => ({
		id: website.id,
		domain: getDomain(website),
		change: website.domainChange,
	})
	const domainChanges = useDomainChanges({
		sites: websites.map(toChangeTarget),
		dataUpdatedAt,
		isError,
		refetch,
	})

	const { mutate: dismissDomainFailure } = useMutation({
		mutationFn: (id: string) =>
			axios.post(`${SITES_PATH}/${id}/domain-failure/dismiss`),
		onSuccess: () => refetch(),
		onError: (mutationError) => {
			api.error({
				message: '關閉提示失敗',
				description: getErrorMessage(mutationError, '請稍後再試'),
			})
		},
	})

	const handleDismissDomainChange = (website: IWebsite) => {
		domainChanges.forget(website.id)
		if (website.domainChange.failure) dismissDomainFailure(website.id)
	}

	/** 換網域失敗後網站可能停在「異常」，要讓客戶能重新送出 */
	const canChangeDomain = (website: IWebsite) => {
		const state = domainChanges.states[website.id]?.type
		if (state === 'pending') return false
		return (
			website.status === 'running' ||
			(website.status === 'error' && state === 'failed')
		)
	}

	useEffect(() => {
		if (!isLoading) {
			setGlobalLoading({
				isLoading: false,
				label: '',
			})
		}
	}, [isLoading])

	const columns: ColumnsType<IWebsite> = [
		{
			title: '網站名稱',
			dataIndex: 'name',
			key: 'name',
			ellipsis: true,
			width: 300,
			render: (name: string, record) => (
				<Space direction="vertical" size={0}>
					<Link
						href={`https://${getDomain(record)}`}
						target="_blank"
						style={{ fontSize: 14 }}
					>
						<LinkOutlined /> {getDomain(record)}
					</Link>
					<Text className="text-xs text-gray-500">{name}</Text>
					<DomainChangeStatus
						state={domainChanges.states[record.id]}
						onDismiss={() => handleDismissDomainChange(record)}
					/>
				</Space>
			),
		},
		{
			title: '狀態',
			dataIndex: 'status',
			key: 'status',
			width: 100,
			render: (status: string) => (
				<Tag color={statusColorMap[status] || 'default'}>
					{statusTextMap[status] || status}
				</Tag>
			),
		},
		{
			title: 'IP 位址',
			dataIndex: 'ipAddress',
			key: 'ipAddress',
			width: 150,
			render: (ipAddress: string) => (
				<Text copyable={{ text: ipAddress }}>{ipAddress}</Text>
			),
		},
		{
			title: 'WordPress 管理員信箱',
			dataIndex: 'adminEmail',
			key: 'adminEmail',
			ellipsis: true,
			width: 250,
			render: (email: string) => (
				<Text copyable ellipsis>
					{email}
				</Text>
			),
		},
		{
			title: 'WordPress 管理員密碼',
			key: 'adminPassword',
			width: 250,
			render: (_, record) => (
				<Text copyable={{ text: record.adminPassword }}>••••••••</Text>
			),
		},
		{
			title: '備註',
			dataIndex: 'memo',
			key: 'memo',
			width: 150,
			ellipsis: true,
			render: (memo?: string) => (
				<Text ellipsis={{ tooltip: memo }}>{memo || '-'}</Text>
			),
		},
		{
			title: '建立時間',
			dataIndex: 'createdAt',
			key: 'createdAt',
			width: 200,
			render: (date: string) => (
				<Text type="secondary">
					{new Date(date).toLocaleString('zh-TW', {
						year: 'numeric',
						month: '2-digit',
						day: '2-digit',
						hour: '2-digit',
						minute: '2-digit',
					})}
				</Text>
			),
		},
		{
			title: '操作',
			key: 'actions',
			fixed: 'right',
			width: 120,
			render: (_, record) => {
				return (
					<Space>
						<Tooltip
							title="前往後台"
							getPopupContainer={() => containerRef.current as HTMLElement}
						>
							<Button
								type="link"
								size="small"
								icon={<GlobalOutlined />}
								href={`https://${getDomain(record)}/wp-admin`}
								target="_blank"
							/>
						</Tooltip>
						<Tooltip
							title="變更域名"
							getPopupContainer={() => containerRef.current as HTMLElement}
						>
							<Button
								type="link"
								size="small"
								icon={<EditOutlined />}
								disabled={!canChangeDomain(record)}
								onClick={() => handleShowChangeDomainModal(record)}
							/>
						</Tooltip>
						{record.status === 'stopped' && (
							<Popconfirm
								title="確認啟動站台"
								description={`確定要啟動站台 ${getDomain(record)} 嗎？`}
								onConfirm={() => startWebsite(record.id)}
								okText="確認啟動"
								cancelText="取消"
								getPopupContainer={() => containerRef.current as HTMLElement}
							>
								<Tooltip
									title="啟動站台"
									getPopupContainer={() => containerRef.current as HTMLElement}
								>
									<Button
										type="link"
										size="small"
										icon={<PlayCircleOutlined />}
									/>
								</Tooltip>
							</Popconfirm>
						)}
						{record.status === 'running' && (
							<Popconfirm
								title="確認停止站台"
								description={`確定要停止站台 ${getDomain(record)} 嗎？`}
								onConfirm={() => stopWebsite(record.id)}
								okText="確認停止"
								cancelText="取消"
								okButtonProps={{ danger: true }}
								getPopupContainer={() => containerRef.current as HTMLElement}
							>
								<Tooltip
									title="停止站台"
									getPopupContainer={() => containerRef.current as HTMLElement}
								>
									<Button
										type="link"
										size="small"
										danger
										icon={<StopOutlined />}
									/>
								</Tooltip>
							</Popconfirm>
						)}
					</Space>
				)
			},
		},
	]

	if (isLoading) {
		return (
			<div style={{ textAlign: 'center', padding: '60px 0' }}>
				<Spin size="large" />
				<div style={{ marginTop: 16 }}>
					<Text type="secondary">載入網站列表中...</Text>
				</div>
			</div>
		)
	}

	// 載入失敗不可顯示成「尚無網站」；已有列表時（自動查詢失敗）保留列表，由各站顯示「目前查不到結果」
	if (isError && !data) {
		return (
			<Alert
				type="error"
				showIcon
				message="無法載入新架構網站列表"
				description={getErrorMessage(error, '請稍後再試')}
			/>
		)
	}

	if (!websites.length) {
		return (
			<Empty description="尚無新架構網站資料" style={{ padding: '60px 0' }} />
		)
	}

	return (
		<div ref={containerRef}>
			{contextHolder}
			<div
				style={{
					marginBottom: 16,
					display: 'flex',
					justifyContent: 'space-between',
					alignItems: 'center',
				}}
			>
				<Text type="secondary">共 {websites.length} 個網站</Text>
				<Button
					icon={<ReloadOutlined spin={isFetching} />}
					onClick={() => refetch()}
					loading={isFetching}
				>
					重新整理
				</Button>
			</div>
			<Table
				columns={columns}
				dataSource={websites}
				rowKey="id"
				loading={isFetching && !domainChanges.isPolling}
				scroll={{ x: 1000 }}
				pagination={{
					showSizeChanger: true,
					showQuickJumper: true,
					pageSizeOptions: ['10', '20', '50'],
					showTotal: (total, range) =>
						`第 ${range[0]}-${range[1]} 筆，共 ${total} 筆`,
				}}
			/>

			<Modal
				title="變更域名 (Domain Name)"
				open={isChangeDomainModalOpen}
				onCancel={closeChangeDomainModal}
				onOk={handleChangeDomain}
				okText={domainCheck.result ? '仍要變更' : '確認變更域名'}
				cancelText="取消"
				// 不用 confirmLoading：檢查時會連「取消」一起擋住
				okButtonProps={{ danger: true, loading: domainCheck.isChecking }}
				getContainer={() => containerRef.current as HTMLElement}
			>
				<Form form={form} layout="vertical" className="mt-8">
					<Alert
						message="提醒："
						description={`請先將網域 DNS 設定中的 A 紀錄 (A Record) 指向 ${selectedWebsite?.ipAddress}，再變更網域`}
						type="info"
						showIcon
						className="mb-4"
					/>
					<div className="mb-6">
						<p className="mt-0 mb-2 text-sm font-medium">當前域名</p>
						<div className="px-3 py-2 bg-gray-100 rounded-md border border-gray-300">
							<Text copyable>
								{selectedWebsite ? getDomain(selectedWebsite) : ''}
							</Text>
						</div>
					</div>
					<Form.Item
						label="新域名"
						name="newDomain"
						rules={[
							{ required: true, message: '請輸入新的 domain name' },
							{
								pattern:
									/^(?!http(s)?:\/\/)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/g,
								message: (
									<>
										請輸入不含 <Tag>http(s)://</Tag> 的合格的網址
									</>
								),
							},
						]}
					>
						<Input
							placeholder="example.com"
							disabled={domainCheck.isChecking}
							onChange={domainCheck.reset}
						/>
					</Form.Item>
					<DomainCheckAlert
						result={domainCheck.result}
						isChecking={domainCheck.isChecking}
						onRecheck={handleCheckDomain}
					/>
				</Form>
			</Modal>
		</div>
	)
}

export default Powercloud
