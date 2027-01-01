import type {AxiosError} from 'axios'
import type {MessageInstance, MessageType} from 'antd/lib/message/interface'
import {t} from 'ttag'

export function showErrorAPI(e: AxiosError, messageApi: MessageInstance): MessageType | undefined {
    const response = e.response
    const data = response?.data

    // No response at all, or the error page of a proxy
    if (response === undefined || typeof data !== 'object' || data === null) {
        return messageApi.error(t`Unable to contact the server, please reload the page.`)
    }

    if ('message' in data) {
        return messageApi.error(data.message as string)
    }

    if (!('detail' in data)) return
    const detail = data.detail as string

    if (response.status === 429) {
        const duration = response.headers['retry-after']
        return messageApi.error(t`Please retry after ${duration} seconds`)
    }

    if (response.status.toString()[0] === '4') {
        return messageApi.warning(detail !== '' ? detail : t`An error occurred`)
    }

    return messageApi.error(detail !== '' ? detail : t`An error occurred`)
}
