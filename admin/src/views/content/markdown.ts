/**
 * 协议文档最小 Markdown 渲染器（不引入 markdown-it / marked 等新依赖）
 * 支持标题、段落、粗体、行内代码、链接、列表、引用、分割线、表格；全部输入先转义，避免 XSS。
 */

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
}

function renderInline(raw: string): string {
  let text = escapeHtml(raw)
  text = text.replace(/`([^`]+)`/g, '<code>$1</code>')
  text = text.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
  text = text.replace(
    /\[([^\]]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+|#[^\s)]+)\)/g,
    '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>',
  )
  return text
}

function splitTableRow(line: string): string[] {
  return line
    .trim()
    .replace(/^\|/, '')
    .replace(/\|$/, '')
    .split('|')
    .map((cell) => cell.trim())
}

function isTableSeparator(line: string): boolean {
  return /^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(line)
}

function isHeading(line: string): boolean {
  return /^#{1,6}\s+/.test(line)
}

function isList(line: string): boolean {
  return /^[-*]\s+/.test(line)
}

function isOrderedList(line: string): boolean {
  return /^\d+\.\s+/.test(line)
}

export function renderContentMarkdown(source: string): string {
  const lines = source.replace(/\r\n/g, '\n').split('\n')
  const out: string[] = []
  let i = 0

  const isBlockStart = (index: number): boolean => {
    const line = lines[index] ?? ''
    if (!line.trim()) return true
    if (isHeading(line) || isList(line) || isOrderedList(line)) return true
    if (/^>\s?/.test(line) || /^-{3,}\s*$/.test(line)) return true
    if (line.includes('|') && isTableSeparator(lines[index + 1] ?? '')) return true
    return false
  }

  while (i < lines.length) {
    const line = lines[i]

    if (!line.trim()) {
      i += 1
      continue
    }

    if (/^-{3,}\s*$/.test(line)) {
      out.push('<hr />')
      i += 1
      continue
    }

    const heading = /^(#{1,6})\s+(.*)$/.exec(line)
    if (heading) {
      const level = heading[1].length
      const tag = level === 1 ? 'h2' : `h${Math.min(level, 4)}`
      out.push(`<${tag}>${renderInline(heading[2].trim())}</${tag}>`)
      i += 1
      continue
    }

    if (/^>\s?/.test(line)) {
      const quoteLines: string[] = []
      while (i < lines.length && /^>\s?/.test(lines[i])) {
        quoteLines.push(lines[i].replace(/^>\s?/, ''))
        i += 1
      }
      out.push(`<blockquote>${quoteLines.map((q) => `<p>${renderInline(q)}</p>`).join('')}</blockquote>`)
      continue
    }

    if (line.includes('|') && isTableSeparator(lines[i + 1] ?? '')) {
      const headers = splitTableRow(line)
      i += 2
      const rows: string[][] = []
      while (i < lines.length && lines[i].trim() && lines[i].includes('|')) {
        rows.push(splitTableRow(lines[i]))
        i += 1
      }
      const headHtml = `<tr>${headers.map((cell) => `<th>${renderInline(cell)}</th>`).join('')}</tr>`
      const bodyHtml = rows
        .map((row) => `<tr>${row.map((cell) => `<td>${renderInline(cell)}</td>`).join('')}</tr>`)
        .join('')
      out.push(`<div class="md-table-wrap"><table><thead>${headHtml}</thead><tbody>${bodyHtml}</tbody></table></div>`)
      continue
    }

    if (isList(line)) {
      const items: string[] = []
      while (i < lines.length && isList(lines[i])) {
        items.push(`<li>${renderInline(lines[i].replace(/^[-*]\s+/, ''))}</li>`)
        i += 1
      }
      out.push(`<ul>${items.join('')}</ul>`)
      continue
    }

    if (isOrderedList(line)) {
      const items: string[] = []
      while (i < lines.length && isOrderedList(lines[i])) {
        items.push(`<li>${renderInline(lines[i].replace(/^\d+\.\s+/, ''))}</li>`)
        i += 1
      }
      out.push(`<ol>${items.join('')}</ol>`)
      continue
    }

    const paragraph: string[] = []
    while (i < lines.length && lines[i].trim() && !isBlockStart(i)) {
      paragraph.push(renderInline(lines[i].trim()))
      i += 1
    }
    if (paragraph.length > 0) {
      out.push(`<p>${paragraph.join('<br />')}</p>`)
    } else {
      i += 1
    }
  }

  return out.join('\n')
}
