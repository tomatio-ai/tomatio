// Types for register.tsx. Not named in plugin.json: older Claude Code versions refuse a
// manifest with a "types" key, and the secret checks would go with it.
export type Need = { key: string; id: string; title: string; asks: boolean; go: boolean }
export type Flight = { key: string; id: string; title: string; who: string }
export type Comment = { key: string; at: string; by: string; text: string }

/** What `tomatio-hooks panel` prints. */
export type Panel =
  | { state: 'off' | 'failed' }
  | {
      state: 'ok'
      url: string
      needs: Need[]
      inflight: Flight[]
      comments: Comment[]
      counts: { needs: number; inflight: number; comments: number }
    }

declare module 'claude-code' {
  interface PluginState {
    'tomatio-hooks': {
      panel: Shaped<Panel>
      /** The time of the newest comment the person has seen. */
      seen: string
      /** Whether the person switched the line off with /tioday off. */
      isOff: boolean
      /** The keys of tasks being closed. */
      closing: string[]
    }
  }
}
