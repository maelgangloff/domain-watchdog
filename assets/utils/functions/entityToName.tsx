import type {Entity} from '../api'
import {extractDetailsFromJCard} from './extractDetailsFromJCard'

export const entityToName = (e: { entity: Entity }): string => {
    const {fn, organization} = extractDetailsFromJCard(e)

    return [fn, organization].find(name => name !== undefined && name !== '') ?? e.entity.handle
}
