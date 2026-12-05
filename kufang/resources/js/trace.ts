import type { LotEvidence, OperationAttribution } from './wire'

export function emptyLotEvidence(): LotEvidence {
  return { manufacturedOn: null, precision: 'unknown', first: null, last: null, sourceNote: null }
}

export function lotEvidence(value: LotEvidence): LotEvidence {
  const { manufacturedOn, precision, first, last, sourceNote } = value
  return { manufacturedOn, precision, first, last, sourceNote }
}

export function operationAttribution(input: OperationAttribution): OperationAttribution {
  const { activityId, recorderId, handlerId, witnessId } = input
  return { activityId, recorderId, handlerId, witnessId }
}
