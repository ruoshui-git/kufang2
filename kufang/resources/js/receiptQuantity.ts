// The allocation is expressed in the base unit. Keep multiplication exact across
// the contract's integer and fractional ranges rather than using a JS number.
export function baseQuantity(quantity: string, factor: string, maxScale = 6) {
  const decimal = /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/
  if (!decimal.test(quantity)) return null

  const [entered, enteredFraction = ''] = quantity.split('.')
  const [multiplier, factorFraction = ''] = factor.split('.')
  const product = BigInt(entered + enteredFraction) * BigInt(multiplier + factorFraction)
  return formatQuantity(product, enteredFraction.length + factorFraction.length, maxScale)
}

export function addQuantity(left: string, right: string) {
  function millionths(value: string) {
    const match = /^(0|[1-9]\d{0,14})(?:\.(\d+))?$/.exec(value)
    if (!match) return null
    const [, integer, fraction = ''] = match
    const normalized = fraction.replace(/0+$/, '')
    if (normalized.length > 6) return null
    return BigInt(integer + normalized.padEnd(6, '0'))
  }
  const a = millionths(left)
  const b = millionths(right)
  return a === null || b === null ? null : formatQuantity(a + b, 6, 6)
}

function formatQuantity(value: bigint, scale: number, maxScale: number) {
  const digits = (value < 0n ? -value : value).toString().padStart(scale + 1, '0')
  const point = digits.length - scale
  const fraction = digits.slice(point).replace(/0+$/, '')
  if (fraction.length > maxScale || point > 15) return null
  return `${value < 0n ? '-' : ''}${digits.slice(0, point)}${fraction ? `.${fraction}` : ''}`
}
