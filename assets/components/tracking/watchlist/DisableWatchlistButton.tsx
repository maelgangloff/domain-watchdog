import {message, Popconfirm, theme, Typography} from 'antd'
import {t} from 'ttag'
import type { Watchlist} from '../../../utils/api'
import {patchWatchlist} from '../../../utils/api'
import {PauseCircleOutlined, PlayCircleOutlined} from '@ant-design/icons'
import React from 'react'
import type {AxiosError} from 'axios'
import {showErrorAPI} from '../../../utils/functions/showErrorAPI'

export function DisableWatchlistButton({watchlist, onChange, enabled}: {
    watchlist: Watchlist,
    onChange: () => void,
    enabled: boolean
}) {
    const {token} = theme.useToken()
    const [messageApi, contextHolder] = message.useMessage()

    const toggle = async () => await patchWatchlist(watchlist.token, {enabled: !enabled})
        .then(onChange)
        .catch((e: AxiosError) => {
            showErrorAPI(e, messageApi)
        })

    return (
        <>
            {contextHolder}
            {enabled ?
                <Popconfirm
                    title={t`Disable the Watchlist`}
                    description={t`Are you sure to disable this Watchlist?`}
                    onConfirm={toggle}
                    okText={t`Yes`}
                    cancelText={t`No`}
                    okButtonProps={{danger: true}}
                >
                    <Typography.Link>
                        <PauseCircleOutlined style={{color: token.colorText}} title={t`Disable the Watchlist`}/>
                    </Typography.Link>
                </Popconfirm> : <Typography.Link>
                    <PlayCircleOutlined style={{color: token.colorWarning}} title={t`Enable the Watchlist`}
                                         onClick={toggle}/>
                </Typography.Link>}
        </>
    )
}
