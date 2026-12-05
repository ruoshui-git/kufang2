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

export function oneBaseUnit(factor: string, entryScale: number) {
  const [integer, fraction = ''] = factor.split('.')
  const divisor = BigInt(integer + fraction)
  const dividend = 10n ** BigInt(entryScale + fraction.length)
  if (divisor <= 0n || dividend % divisor !== 0n) return null
  return formatQuantity(dividend / divisor, entryScale, entryScale)
}

export function addQuantity(left: string, right: string, maxScale = 6) {
  function millionths(value: string) {
    if (!/^(?:0|[1-9]\d{0,14})(?:\.\d{1,6})?$/.test(value)) return null
    const [integer, fraction = ''] = value.split('.')
    return BigInt(integer + fraction.padEnd(6, '0'))
  }
  const a = millionths(left)
  const b = millionths(right)
  return a === null || b === null ? null : formatQuantity(a + b, 6, maxScale)
}

function formatQuantity(value: bigint, scale: number, maxScale: number) {
  const digits = (value < 0n ? -value : value).toString().padStart(scale + 1, '0')
  const point = digits.length - scale
  const fraction = digits.slice(point).replace(/0+$/, '')
  if (fraction.length > maxScale || point > 15) return null
  return `${value < 0n ? '-' : ''}${digits.slice(0, point)}${fraction ? `.${fraction}` : ''}`
}
