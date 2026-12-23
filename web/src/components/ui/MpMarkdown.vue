<script lang="ts">
import { computed, defineComponent, h, type PropType, type VNode, type VNodeArrayChildren } from 'vue'
import { RouterLink } from 'vue-router'
import { parseMarkdown, withCaret, type Block, type Inline } from '../../lib/markdown'

/**
 * theme: the Markdown elements inside `.mp-bubble__body` (chat.css) - the coach's text read
 * by `lib/markdown.ts` and drawn as elements, never as
 * HTML: headings h3-h5, paragraphs, lists, quotes, rules, `pre > code`, a table inside
 * `.mp-bubble__table` (it scrolls in its bubble), links (outside: a new tab, no referrer, without
 * its query or fragment, its host printed beside it unless the words already show it; an app path:
 * the router). `streaming` ends the last text with `.mp-bubble__caret`. Put it in an
 * MpBubble's default slot.
 */
export default defineComponent({
  name: 'MpMarkdown',
  props: {
    text: { type: String, required: true },
    streaming: { type: Boolean, default: false },
    /** the accessible name of an outside link's "opens in a new tab" */
    newTabLabel: { type: String as PropType<string>, default: undefined },
  },
  setup(props) {
    const tree = computed(() => {
      const blocks = parseMarkdown(props.text)
      return props.streaming ? withCaret(blocks) : blocks
    })

    const plain = (nodes: Inline[]): string =>
      nodes.map((n) => (n.t === 'text' || n.t === 'code' ? n.v : 'c' in n ? plain(n.c) : '')).join('')

    const inlines = (nodes: Inline[]): VNodeArrayChildren =>
      nodes.map((n): VNode | string => {
        switch (n.t) {
          case 'text':
            return n.v
          case 'br':
            return h('br')
          case 'caret':
            return h('span', { class: 'mp-bubble__caret', 'aria-hidden': 'true' })
          case 'code':
            return h('code', n.v)
          case 'strong':
            return h('strong', inlines(n.c))
          case 'em':
            return h('em', inlines(n.c))
          case 'del':
            return h('del', inlines(n.c))
          case 'link': {
            if (n.internal) return h(RouterLink, { to: n.href }, () => inlines(n.c))
            const a = h('a', { href: n.href, target: '_blank', rel: 'noopener noreferrer nofollow', title: props.newTabLabel }, inlines(n.c))
            // where an outside link goes, in words, unless its words already say it
            const host = n.host && !plain(n.c).toLowerCase().includes(n.host) ? ` (${n.host})` : ''
            return host ? h('span', [a, host]) : a
          }
        }
      })

    const blocks = (list: Block[], tight = false): VNodeArrayChildren =>
      list.map((b): VNode | VNodeArrayChildren => {
        switch (b.t) {
          case 'h':
            return h(`h${b.level}`, inlines(b.c))
          case 'p':
            // a tight list item holds its words, not a paragraph
            return tight ? inlines(b.c) : h('p', inlines(b.c))
          case 'hr':
            return h('hr')
          case 'quote':
            return h('blockquote', blocks(b.c))
          case 'code':
            return h('pre', { 'data-lang': b.lang || undefined }, [h('code', b.v)])
          case 'list': {
            const items = b.items.map((item) => h('li', blocks(item, item.length === 1 || (item.length === 2 && item[1]?.t === 'list'))))
            return b.ordered ? h('ol', b.start !== 1 ? { start: b.start } : {}, items) : h('ul', items)
          }
          case 'table':
            return h('div', { class: 'mp-bubble__table', tabindex: 0 }, [
              h('table', [
                h('thead', [h('tr', b.head.map((cell, k) => h('th', { scope: 'col', 'data-align': b.align[k] ?? undefined }, inlines(cell))))]),
                h('tbody', b.rows.map((row) => h('tr', row.map((cell, k) => h('td', { 'data-align': b.align[k] ?? undefined }, inlines(cell)))))),
              ]),
            ])
        }
      })

    return () => blocks(tree.value)
  },
})
</script>
