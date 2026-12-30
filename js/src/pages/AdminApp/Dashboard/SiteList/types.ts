export interface ILabel {
	id: string
	key: string
	value: string
	isActive: boolean
	createdAt: string
	updatedAt: string
}

export interface IWebsite {
	id: string
	name: string
	domain?: string
	primaryDomain?: string
	subDomain?: string
	wildcardDomain: string
	namespace: string
	status: string
	adminUsername: string
	adminEmail: string
	adminPassword: string
	databaseName: string
	databaseUsername: string
	databasePassword: string | null
	databaseRootPassword: string | null
	package: {
		id: string
		name: string
		description: string
		price: string
		wordpressSize: string
		mysqlSize: string
	} | null
	user: {
		id: string
		firstName: string
		lastName: string
		email: string
	} | null
	phpPodSize: number
	ipAddress: string
	dailyCost?: number
	memo?: string
	phpVersion?: string
	labels?: ILabel[]
	packageId?: string
	userId?: string
	createdAt: string
	updatedAt: string

	/** 主機端進行中的操作；舊版主機端沒有這個欄位 */
	pendingAction?: string | null
	pendingRequestId?: string | null
	lastDomainSwitchFailure?: {
		from?: string | null
		to?: string | null
		message?: string
		rolledBack?: boolean
		at?: string
	} | null
}

export interface IWebsiteResponse {
	data: IWebsite[]
	total: number
}

export type IWebsiteWithSubscription = IWebsite & {
	subscriptionIds?: string[]
}
