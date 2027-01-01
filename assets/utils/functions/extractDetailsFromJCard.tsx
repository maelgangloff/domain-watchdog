import vCard from 'vcf'
import type {Entity} from '../api'

export const extractDetailsFromJCard = (e: { entity: Entity }): {
    fn?: string
    organization?: string
} => {
    if (e.entity.jCard.length === 0) return {fn: e.entity.handle}
    const {data} = vCard.fromJSON(e.entity.jCard)
    // The current value comes first, followed by the previous ones
    const fn = [data.fn].flat()[0]?.valueOf()
    const organization = [data.org].flat()[0]?.valueOf()

    return {fn, organization}
}
