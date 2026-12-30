import { Popconfirm, PopconfirmProps, Tooltip, TooltipProps } from 'antd'
import { ReactNode, useState } from 'react'

/** 同時有提示與確認視窗的按鈕：確認視窗打開時收起提示，才不會蓋住確認視窗的按鈕 */
export const ConfirmWithTooltip = ({
	tooltip,
	children,
	...popconfirmProps
}: Omit<PopconfirmProps, 'open' | 'onOpenChange' | 'children'> & {
	tooltip: Omit<TooltipProps, 'open' | 'onOpenChange' | 'children'>
	children: ReactNode
}) => {
	const [isConfirmOpen, setIsConfirmOpen] = useState(false)
	const [isTooltipOpen, setIsTooltipOpen] = useState(false)

	return (
		<Popconfirm
			{...popconfirmProps}
			open={isConfirmOpen}
			onOpenChange={setIsConfirmOpen}
		>
			<Tooltip
				{...tooltip}
				open={isTooltipOpen && !isConfirmOpen}
				onOpenChange={setIsTooltipOpen}
			>
				{children}
			</Tooltip>
		</Popconfirm>
	)
}
