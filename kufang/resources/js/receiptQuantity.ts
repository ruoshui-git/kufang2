// The allocation is expressed in the base unit. Keep multiplication exact across
// the contract's integer and fractional ranges rather than using a JS number.
export function baseQuantity(quantity: string, factor: string) {
  const decimal = /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/
  if (!decimal.test(quantity)) return null

  const [entered, enteredFraction = ''] = quantity.split('.')
  const [multiplier, factorFraction = ''] = factor.split('.')
  const product = BigInt(entered + enteredFraction) * BigInt(multiplier + factorFraction)
  const scale = enteredFraction.length + factorFraction.length
  const digits = (product < 0n ? -product : product).toString().padStart(scale + 1, '0')
  const point = digits.length - scale
  const fraction = digits.slice(point).replace(/0+$/, '')
  if (fraction.length > 6 || point > 15) return null
  return `${product < 0n ? '-' : ''}${digits.slice(0, point)}${fraction ? `.${fraction}` : ''}`
}
