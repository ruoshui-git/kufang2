import { createHash } from 'node:crypto'
import { readFile, writeFile } from 'node:fs/promises'

const dist = new URL('../dist/', import.meta.url)
const hash = createHash('sha256')
for (const name of ['p3b.js', 'p3b.css']) {
  const bytes = await readFile(new URL(name, dist))
  hash.update(`${name}:${bytes.length}\n`)
  hash.update(bytes)
}
await writeFile(new URL('version.txt', dist), `${hash.digest('hex')}\n`)
