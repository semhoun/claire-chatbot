export interface GradientStop { color: string; position: number }
export interface Gradient { angle: number; stops: GradientStop[] }

// Let the browser normalize hex, rgb(a) and hsl(a), without resolving theme references.
export function pickerColor(css: string) {
  if (css.trim().toLowerCase() === 'transparent') return { hex: '#000000', alpha: 0 }
  if (/\b(?:var|color-mix)\(/i.test(css)) return null
  const style = document.createElement('span').style
  style.color = css
  const rgb = /^rgba?\((\d+), (\d+), (\d+)(?:, ([\d.]+))?\)$/.exec(style.color)
  if (!rgb) return null
  const hex = '#' + rgb.slice(1, 4).map(n => Number(n).toString(16).padStart(2, '0')).join('')
  return { hex, alpha: Number(rgb[4] ?? 1) }
}

export function colorCss(hex: string, alpha: number) {
  if (alpha === 1) return hex
  const channels = [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16))
  return `rgba(${channels.join(', ')}, ${alpha})`
}

// Split only at the outer level: var() fallbacks and color-mix() contain commas too.
function argumentsOf(body: string) {
  const parts: string[] = []
  let start = 0, depth = 0
  for (let i = 0; i < body.length; i++) {
    if (body[i] === '(') depth++
    if (body[i] === ')' && --depth < 0) return []
    if (body[i] === ',' && !depth) {
      parts.push(body.slice(start, i).trim())
      start = i + 1
    }
  }
  return depth ? [] : [...parts, body.slice(start).trim()]
}

export function parseGradient(css: string): Gradient | null {
  const match = /^linear-gradient\((.*)\)$/is.exec(css.trim())
  if (!match) return null
  const args = argumentsOf(match[1])
  const degrees = /^([+-]?(?:\d*\.)?\d+)deg$/i.exec(args[0])
  const direction = ['to top', 'to right', 'to bottom', 'to left'].indexOf(args[0]?.toLowerCase())
  let angle = 180
  if (degrees || direction >= 0) {
    angle = degrees ? Number(degrees[1]) : direction * 90
    if (!Number.isFinite(angle)) return null
    if (angle < 0 || angle > 360) angle = (angle % 360 + 360) % 360
    args.shift()
  }
  if (args.length < 2) return null

  const stops: GradientStop[] = []
  let anchor = 0
  for (const [i, arg] of args.entries()) {
    const suffix = /\s+((?:\d*\.)?\d+)%$/.exec(arg)
    const color = suffix ? arg.slice(0, suffix.index) : arg
    // Lengths, hints and multi-position stops stay in the advanced CSS editor.
    if (!/^(?:#[a-f\d]{3,8}|[a-z]+|(?:var|color-mix|rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\(.*\))$/is.test(color)) return null
    const position = suffix ? Number(suffix[1]) : i === args.length - 1 ? 100 : 0
    if (position > 100) return null
    stops.push({ color, position })
    if (!i || (!suffix && i < args.length - 1)) continue

    // CSS fixes decreasing positions, then evenly distributes each unpositioned run.
    const left = stops[anchor].position
    stops[i].position = Math.max(left, position)
    for (let j = anchor + 1; j < i; j++) {
      stops[j].position = left + (stops[i].position - left) * (j - anchor) / (i - anchor)
    }
    anchor = i
  }
  return { angle, stops }
}

export function gradientCss({ angle, stops }: Gradient) {
  const values = stops.map(({ color, position }) => `${color} ${position}%`)
  return `linear-gradient(${angle}deg, ${values.join(', ')})`
}
