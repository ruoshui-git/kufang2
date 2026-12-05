import { Buffer } from 'node:buffer'
import console from 'node:console'
import { createHash } from 'node:crypto'
import { readFile, readdir, writeFile } from 'node:fs/promises'
import { join } from 'node:path'
import { URL } from 'node:url'
import { build } from 'vite'

const buildOnly = Object.keys(JSON.parse(
  await readFile(new URL('./build-only-licenses.json', import.meta.url), 'utf8'),
))

const implementationMarker = /axe-core|Deque Systems|lightningcss\.[\w-]+\.node/i
let javascriptChunks = 0
let cssAssets = 0

await build({
  plugins: [{
    name: 'verify-build-only-dependencies',
    generateBundle(_options, bundle) {
      for (const entry of Object.values(bundle)) {
        if (entry.type === 'chunk') javascriptChunks++
        if (entry.type === 'asset' && entry.fileName.endsWith('.css')) cssAssets++
        const sources = entry.type === 'chunk' ? Object.keys(entry.modules) : (entry.originalFileNames ?? [])
        for (const source of sources) {
          for (const dependency of buildOnly) {
            const packagePath = `/node_modules/${dependency}/`
            if (source.replaceAll('\\', '/').includes(packagePath)) {
              this.error(`Build-only dependency ${dependency} entered ${entry.fileName}`)
            }
          }
        }
        const content = entry.type === 'chunk' ? entry.code : Buffer.from(entry.source).toString('utf8')
        if (/\.[cm]?js$|\.css$/i.test(entry.fileName) && implementationMarker.test(content)) {
          this.error(`Build-only implementation marker found in ${entry.fileName}`)
        }
      }
    },
  }],
})

if (javascriptChunks === 0 || cssAssets === 0) {
  throw new Error('The served JavaScript and CSS were not both present for the license check')
}

const publicFiles = await readdir('public', { recursive: true, withFileTypes: true })
const manifest = []
for (const entry of publicFiles) {
  if (!entry.isFile()) continue
  const path = join(entry.parentPath, entry.name)
  if (!path.startsWith('public/build/') && !/\.[cm]?js$|\.css$/i.test(path)) continue
  const content = await readFile(path)
  if (/\.[cm]?js$|\.css$/i.test(path) && implementationMarker.test(content.toString('utf8'))) {
    throw new Error(`Build-only implementation marker found in served ${path}`)
  }
  const digest = createHash('sha256').update(content).digest('hex')
  manifest.push(`${digest}  ${path}\n`)
}
await writeFile('frontend-artifacts.sha256', manifest.sort().join(''))
console.log(`PASS build-only dependencies excluded from ${javascriptChunks} JavaScript chunks and ${cssAssets} CSS assets`)
