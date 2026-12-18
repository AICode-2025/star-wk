#!/usr/bin/env node
// 读取 JSON/JSONC（manifest.json、pages.json）中指定点路径的值；仅本地静态检查使用。
import fs from 'node:fs'

function stripJsonComments(text) {
  let out = ''
  let inString = false
  let escaped = false
  for (let i = 0; i < text.length; i += 1) {
    const ch = text[i]
    const next = text[i + 1]
    if (inString) {
      out += ch
      if (escaped) {
        escaped = false
      } else if (ch === '\\') {
        escaped = true
      } else if (ch === '"') {
        inString = false
      }
      continue
    }
    if (ch === '"') {
      inString = true
      out += ch
      continue
    }
    if (ch === '/' && next === '/') {
      while (i < text.length && text[i] !== '\n') i += 1
      out += '\n'
      continue
    }
    if (ch === '/' && next === '*') {
      i += 2
      while (i < text.length && !(text[i] === '*' && text[i + 1] === '/')) i += 1
      i += 1
      continue
    }
    out += ch
  }
  return out
}

const [file, dottedPath] = process.argv.slice(2)
if (!file || !dottedPath) {
  process.stderr.write('用法: read-manifest.mjs <json-file> <dot.path>\n')
  process.exit(2)
}

let data
try {
  const raw = fs.readFileSync(file, 'utf8')
  data = JSON.parse(stripJsonComments(raw))
} catch (err) {
  process.stderr.write(`解析失败: ${file}: ${err.message}\n`)
  process.exit(2)
}

let current = data
for (const key of dottedPath.split('.')) {
  if (current === null || current === undefined || typeof current !== 'object' || !(key in current)) {
    process.exit(3)
  }
  current = current[key]
}

if (current === null) {
  process.stdout.write('null')
} else if (typeof current === 'object') {
  process.stdout.write(JSON.stringify(current))
} else {
  process.stdout.write(String(current))
}
