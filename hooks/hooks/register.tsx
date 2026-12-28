// The TíoDay panel in Claude Code (B62): a line above the prompt and a
// /tioday command that opens the list.
//
// It draws what `tomatio-hooks panel` prints and closes a task with
// `tomatio-hooks panel --done`. It never approves anything: the login on this
// computer must not be able to say yes for the person, so a request links to
// TíoDay. Task text is drawn for the person and never put in the conversation.
import { atom, read, update } from 'claude-code'
import type { EngineInterface, Register } from 'claude-code'

import type { Panel } from '../types'

const PANE = 'tioday'
const EVERY = 3 * 60_000
const AFTER_TURN = 30_000

const panel = atom({ plugin: 'tomatio-hooks', key: 'panel' } as const, { state: 'off' } as Panel, { shape: 'panel-1' })
const seen = atom({ plugin: 'tomatio-hooks', key: 'seen' } as const, '')
const isOff = atom({ plugin: 'tomatio-hooks', key: 'isOff' } as const, false)
const closing = atom({ plugin: 'tomatio-hooks', key: 'closing' } as const, [] as string[])

/** Runs `tomatio-hooks panel` and reads the JSON it prints. */
async function ask($: EngineInterface, args: string[]): Promise<Panel | { state: string }> {
  try {
    const env = await $.process.hookEnv()
    const ran = await $.process.run(['python3', `${env.CLAUDE_PLUGIN_ROOT}/bin/tomatio-hooks`, 'panel', ...args], { env, timeoutMs: 30_000 })

    return ran.exitCode === 0 ? JSON.parse(ran.stdout) : { state: 'failed' }
  } catch {
    return { state: 'failed' }
  }
}

// When the list was last read, and whether a read is under way.
let readAt = -Infinity
let reading = false

async function refresh($: EngineInterface) {
  if (reading) return
  reading = true
  try {
    readAt = await $.clock.now()
    const next = (await ask($, ['--cwd', await $.session.cwd()])) as Panel
    // A brain that does not answer once leaves the last list standing.
    await update($, panel, last => (next.state === 'failed' && last.state === 'ok' ? last : next))
  } finally {
    reading = false
  }
}

async function finish($: EngineInterface, key: string, title: string) {
  if ((await read($, closing)).includes(key)) return
  await update($, closing, keys => [...keys, key])
  const { state } = await ask($, ['--done', key])
  if (state === 'ok') {
    await update($, panel, last =>
      last.state === 'ok'
        ? { ...last, needs: last.needs.filter(n => n.key !== key), counts: { ...last.counts, needs: Math.max(0, last.counts.needs - 1) } }
        : last,
    )
    $.ui.toast(`Done on TíoDay: ${title}`)
  } else {
    $.ui.toast('TíoDay did not close it. Try again, or close it on the page.')
  }
  await update($, closing, keys => keys.filter(k => k !== key))
}

async function markSeen($: EngineInterface) {
  const now = await read($, panel)
  const at = now.state === 'ok' ? now.comments[0]?.at : undefined
  if (!at) return
  await update($, seen, () => at)
  await $.store.set('seen', at)
}

export const register: Register = on => {
  on('session.start', async ($, e, next) => {
    const started = await next(e)
    if (!e.isInteractive) return started

    await $.command.register({ name: 'tioday', description: 'Open your TíoDay: what needs you, what is in flight, new comments (off and on hide and show the line)' })
    const [off, at] = [await $.store.get('isOff'), await $.store.get('seen')]
    await update($, isOff, () => off === true)
    await update($, seen, () => (typeof at === 'string' ? at : ''))
    void refresh($)
    $.clock.every(EVERY, () => void refresh($))

    return started
  })

  on('turn.complete', async ($, e, next) => {
    if (readAt > -Infinity && (await $.clock.now()) - readAt > AFTER_TURN) void refresh($)

    return next(e)
  })

  on('command.run', { command: 'tioday' }, async ($, e) => {
    const word = e.args.trim().toLowerCase()
    if (word === 'off' || word === 'on') {
      await update($, isOff, () => word === 'off')
      await $.store.set('isOff', word === 'off')

      return { text: word === 'off' ? 'The TíoDay line is hidden. /tioday on brings it back.' : 'The TíoDay line is back.', isTextDisplayOnly: true }
    }
    await refresh($)
    const now = await read($, panel)
    if (now.state !== 'ok') {
      return {
        text: now.state === 'off' ? 'TíoDay is not connected here. Run tomatio-hooks check in a terminal to see why.' : 'Your brain did not answer. Try again in a moment.',
        isTextDisplayOnly: true,
      }
    }
    const { isPlaced } = await $.ui.open({ id: PANE, title: 'TíoDay' })

    return { text: isPlaced ? 'TíoDay opened.' : `This window has no room for the list. Your TíoDay: ${now.url}`, isTextDisplayOnly: true }
  })

  on('ui.render', { component: 'AbovePrompt' }, async ($, e, next) => {
    const now = await read($, panel)
    const [last, off, busy] = [await read($, seen), await read($, isOff), await read($, closing)]
    if (off || e.props.hasSurvey || now.state !== 'ok') return next(e)

    const fresh = now.comments.filter(c => c.at > last).length
    const parts = [
      now.counts.needs > 0 && `${now.counts.needs} need${now.counts.needs === 1 ? 's' : ''} you`,
      now.counts.inflight > 0 && `${now.counts.inflight} in flight`,
      fresh > 0 && `${fresh} new comment${fresh === 1 ? '' : 's'}`,
    ].filter(Boolean)
    const first = now.needs[0]
    if (!first && fresh === 0) return next(e)

    const { Box, Button, Link, Text } = $.ui.resolve(e)

    return (
      <Box gap={1}>
        <Text dimColor wrap="truncate-end">
          TíoDay: {parts.join(' · ')}
        </Text>
        {first && (
          <Text wrap="truncate-end">
            {first.id} {first.title}
          </Text>
        )}
        {first && (first.asks || first.go) && now.url && <Link href={now.url}>{first.asks ? 'Answer on TíoDay' : 'Approve on TíoDay'}</Link>}
        {first && !first.asks && <Button key="done" label={busy.includes(first.key) ? 'Closing' : 'Done'} onPress={() => finish($, first.key, first.title)} />}
        <Button key="open" label="Open" onPress={() => $.ui.open({ id: PANE, title: 'TíoDay' })} />
      </Box>
    )
  })

  on('ui.render', { component: 'Pane', requestId: PANE }, async ($, e) => {
    const { Box, Button, Link, Text } = $.ui.resolve(e)
    const now = await read($, panel)
    const [last, busy] = [await read($, seen), await read($, closing)]
    if (now.state !== 'ok') return <Text dimColor>TíoDay did not answer.</Text>
    const fresh = now.comments.filter(c => c.at > last)
    const more = (shown: number, all: number) => all > shown && <Text dimColor>and {all - shown} more on the page</Text>

    return (
      <Box flexDirection="column" gap={1}>
        <Box flexDirection="column">
          <Text bold>Needs you · {now.counts.needs}</Text>
          {now.needs.map(n => (
            <Box gap={1}>
              <Text wrap="truncate-end">
                {n.id} {n.title}
              </Text>
              {(n.asks || n.go) && now.url && <Link href={now.url}>{n.asks ? 'Answer on TíoDay' : 'Approve on TíoDay'}</Link>}
              {!n.asks && <Button key={`done-${n.key}`} label={busy.includes(n.key) ? 'Closing' : 'Done'} onPress={() => finish($, n.key, n.title)} />}
            </Box>
          ))}
          {more(now.needs.length, now.counts.needs)}
        </Box>
        <Box flexDirection="column">
          <Text bold>In flight · {now.counts.inflight}</Text>
          {now.inflight.map(f => (
            <Text wrap="truncate-end">
              {f.id} {f.title} <Text dimColor>{f.who}</Text>
            </Text>
          ))}
          {more(now.inflight.length, now.counts.inflight)}
        </Box>
        <Box flexDirection="column">
          <Text bold>New comments · {fresh.length}</Text>
          {fresh.map(c => (
            <Text wrap="truncate-end">
              <Text dimColor>{c.by}</Text> {c.text}
            </Text>
          ))}
          {fresh.length > 0 && <Button key="seen" label="Mark as seen" onPress={() => markSeen($)} />}
        </Box>
        <Box gap={1}>
          {now.url && <Link href={now.url}>Open TíoDay</Link>}
          <Button key="refresh" label="Refresh" onPress={() => refresh($)} />
          <Button key="close" label="Close" role="dismiss" onPress={() => $.ui.close({ id: PANE })} />
        </Box>
      </Box>
    )
  })
}
