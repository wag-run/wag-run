import * as React from "react"
import { useTrans } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:toast.group with its flux:toast, ported from Flux's Blade
 * template, flux.css and ui-toast-group's script rather than drawn by
 * Sonner (whose stacking moves differently): a white card with an optional
 * heading, a variant icon and a close button, stacked bottom end with the
 * older ones tucked behind the newest, fanned out on hover, gone after five
 * seconds (paused while hovered or while the tab is hidden).
 *
 * The file keeps shadcn's name so imports don't change. Render <Toaster />
 * once, then call showToast({ text, heading, variant }) from anywhere, just
 * as the server calls Flux::toast(variant:, text:, heading:).
 */

type ToastVariant = "success" | "warning" | "danger" | "info"

type ToastOptions = {
  text: string
  heading?: string | null
  variant?: ToastVariant | null
  /** Milliseconds before it goes; 0 keeps it until it's closed. Flux's default is 5000. */
  duration?: number
}

type ToastRecord = ToastOptions & { id: number }

const listeners = new Set<(toast: ToastRecord) => void>()
let nextId = 1

/** Show a toast, as Flux::toast() does. Returns its id. */
function showToast(options: ToastOptions): number {
  const toast = { ...options, id: nextId++ }

  listeners.forEach((listener) => listener(toast))

  return toast.id
}

/** A timer that can be paused and resumed, like Flux's. */
class PausableTimer {
  private remaining: number
  private startedAt = 0
  private handle: number | null = null

  constructor(
    private readonly callback: () => void,
    duration: number
  ) {
    this.remaining = duration
  }

  resume(): void {
    if (this.handle !== null) {
      return
    }

    this.startedAt = Date.now()
    this.handle = window.setTimeout(() => {
      this.handle = null
      this.callback()
    }, this.remaining)
  }

  pause(): void {
    if (this.handle === null) {
      return
    }

    window.clearTimeout(this.handle)
    this.handle = null
    this.remaining -= Date.now() - this.startedAt
  }

  cancel(): void {
    this.pause()
  }
}

type Entry = {
  id: number
  el: HTMLDivElement
  contentEl: HTMLDivElement
  height: number
  contentHeight: number
  timer: PausableTimer | null
}

type ToasterProps = {
  /** Where the toasts stack, as on flux:toast.group: "bottom end" (the default), "top center" and so on. */
  position?: string
  /** Keep the stack fanned out instead of only on hover. */
  expanded?: boolean
  className?: string
}

const icons: Record<ToastVariant, { className: string; path: string }> = {
  success: {
    className: "text-lime-600 dark:text-lime-400",
    path: "M8 15A7 7 0 1 0 8 1a7 7 0 0 0 0 14Zm3.844-8.791a.75.75 0 0 0-1.188-.918l-3.7 4.79-1.649-1.833a.75.75 0 1 0-1.114 1.004l2.25 2.5a.75.75 0 0 0 1.15-.043l4.25-5.5Z",
  },
  warning: {
    className: "text-amber-500 dark:text-amber-400",
    path: "M6.701 2.25c.577-1 2.02-1 2.598 0l5.196 9a1.5 1.5 0 0 1-1.299 2.25H2.804a1.5 1.5 0 0 1-1.3-2.25l5.197-9ZM8 4a.75.75 0 0 1 .75.75v3a.75.75 0 1 1-1.5 0v-3A.75.75 0 0 1 8 4Zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z",
  },
  info: {
    className: "text-cyan-500 dark:text-cyan-400",
    path: "M15 8A7 7 0 1 1 1 8a7 7 0 0 1 14 0ZM9 5a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM6.75 8a.75.75 0 0 0 0 1.5h.75v1.75a.75.75 0 0 0 1.5 0v-2.5A.75.75 0 0 0 8.25 8h-1.5Z",
  },
  danger: {
    className: "text-rose-500 dark:text-rose-400",
    path: "M8 15A7 7 0 1 0 8 1a7 7 0 0 0 0 14ZM8 4a.75.75 0 0 1 .75.75v3a.75.75 0 0 1-1.5 0v-3A.75.75 0 0 1 8 4Zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z",
  },
}

const transition = "opacity 0.35s allow-discrete, transform 0.35s allow-discrete, height 0.35s allow-discrete"

/** The toast card itself, as flux/toast/index.blade.php draws it. */
function ToastCard({ toast, onClose }: { toast: ToastRecord; onClose: () => void }) {
  const __ = useTrans()
  const icon = toast.variant ? icons[toast.variant] : null
  const hasHeading = !! toast.heading

  return (
    <div className="flex rounded-xl border border-zinc-200 border-b-zinc-300/80 bg-white p-2 shadow-lg dark:border-zinc-600 dark:bg-zinc-700" style={{ transition }}>
      <div className="flex flex-1 items-start gap-4 overflow-hidden">
        <div className="flex flex-1 gap-2 py-1.5 ps-2.5">
          {icon && (
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true" className={cn("mt-0.5 size-4 shrink-0", icon.className)}>
              <path fillRule="evenodd" d={icon.path} clipRule="evenodd" />
            </svg>
          )}
          <div>
            <div className={cn("text-sm font-medium text-zinc-800 dark:text-white", hasHeading && "pb-2")}>{toast.heading}</div>
            <div className={cn("text-sm", hasHeading ? "font-normal text-zinc-500 dark:text-zinc-300" : "font-medium text-zinc-800 dark:text-white")}>{toast.text}</div>
          </div>
        </div>
        <div className="flex items-center gap-1">
          <div className="flex items-center">
            <button
              type="button"
              onClick={onClose}
              aria-label={__("common.close")}
              className="inline-flex h-8 w-8 items-center justify-center gap-2 truncate rounded-md bg-transparent text-sm font-medium text-zinc-400 hover:bg-zinc-800/5 hover:text-zinc-800 disabled:cursor-default disabled:opacity-50 dark:text-zinc-400 dark:hover:bg-white/15 dark:hover:text-white dark:disabled:opacity-75"
            >
              <div>
                <svg className="size-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" data-slot="icon">
                  <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" />
                </svg>
              </div>
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}

/** flux:toast.group: renders the toasts showToast() sends. Render it once per page. */
function Toaster({ position = "bottom end", expanded: initiallyExpanded = false, className }: ToasterProps) {
  const [toasts, setToasts] = React.useState<ToastRecord[]>([])
  const entries = React.useRef<Entry[]>([])
  const hovered = React.useRef(false)
  const expanded = React.useRef(false)

  const vertical = /\btop\b/.test(position) ? "top" : "bottom"
  const horizontal = /\b(left|start)\b/.test(position) ? "start" : /\bcenter\b/.test(position) ? "center" : "end"
  const direction = vertical === "top" ? 1 : -1

  const updateList = React.useCallback(() => {
    if (initiallyExpanded || expanded.current) {
      let offset = 0

      for (const entry of entries.current) {
        entry.el.style.transform = `translateY(${direction * offset}px)`
        entry.el.style.opacity = "100"
        entry.contentEl.style.height = `${entry.contentHeight}px`
        entry.contentEl.style.overflow = "auto"
        offset += entry.height
      }

      return
    }

    const frontHeight = entries.current[0]?.contentHeight ?? 0

    entries.current.forEach((entry, index) => {
      entry.el.style.zIndex = String(5000 - index)
      entry.el.style.opacity = index >= 3 ? "0" : "100"
      entry.contentEl.style.height = `${frontHeight}px`
      entry.contentEl.style.overflow = "hidden"
      entry.el.style.transform = `scaleX(${index >= 3 ? 1 - 0.05 * 2 : 1 - 0.05 * index}) translateY(${10 * direction * index}px)`
    })
  }, [direction, initiallyExpanded])

  const syncTimers = React.useCallback(() => {
    for (const entry of entries.current) {
      if (document.hidden || hovered.current) {
        entry.timer?.pause()
      } else {
        entry.timer?.resume()
      }
    }
  }, [])

  const remove = React.useCallback((id: number) => setToasts((current) => current.filter((toast) => toast.id !== id)), [])

  const hide = React.useCallback(
    (id: number) => {
      const entry = entries.current.find((candidate) => candidate.id === id)

      if (! entry) {
        return
      }

      entry.timer?.cancel()
      entry.contentEl.style.transform = `translateY(${0.5 * direction}rem)`
      entry.contentEl.style.opacity = "0"
      entries.current = entries.current.filter((candidate) => candidate !== entry)

      const finish = () => {
        remove(id)

        if (entries.current.length === 0) {
          expanded.current = false
          hovered.current = false
        }
      }

      if (entry.contentEl.getAnimations().length) {
        entry.contentEl.addEventListener("transitionend", finish, { once: true })
      } else {
        finish()
      }

      updateList()
    },
    [direction, remove, updateList]
  )

  /** The close button: gone at once, as ui-close's destroyToast is. */
  const destroy = React.useCallback(
    (id: number) => {
      const entry = entries.current.find((candidate) => candidate.id === id)

      entry?.timer?.cancel()
      entries.current = entries.current.filter((candidate) => candidate !== entry)

      if (entries.current.length === 0) {
        expanded.current = false
        hovered.current = false
      }

      remove(id)
      updateList()
    },
    [remove, updateList]
  )

  /** Called as each toast mounts: Flux's animateIn, then restack. */
  const register = React.useCallback(
    (toast: ToastRecord, el: HTMLDivElement, contentEl: HTMLDivElement) => {
      contentEl.style.opacity = "0"
      contentEl.style.transform = `translateY(${1.5 * -direction}rem)`
      el.style.zIndex = "5001"
      void contentEl.offsetHeight

      const duration = Number(toast.duration ?? 5000)
      const entry: Entry = { id: toast.id, el, contentEl, contentHeight: contentEl.offsetHeight, height: el.offsetHeight, timer: null }

      entry.timer = duration !== 0 ? new PausableTimer(() => hide(toast.id), duration) : null
      // Newest first, whatever order a batch of toasts mounts in.
      entries.current = [entry, ...entries.current].sort((first, second) => second.id - first.id)

      contentEl.style.opacity = "100"
      contentEl.style.transform = "translateY(0)"

      updateList()
      syncTimers()
    },
    [direction, hide, syncTimers, updateList]
  )

  React.useEffect(() => {
    const listener = (toast: ToastRecord) => setToasts((current) => [toast, ...current])

    listeners.add(listener)
    document.addEventListener("visibilitychange", syncTimers)

    return () => {
      listeners.delete(listener)
      document.removeEventListener("visibilitychange", syncTimers)
    }
  }, [syncTimers])

  const hover = (isHovered: boolean) => {
    hovered.current = isHovered
    syncTimers()

    if (! initiallyExpanded) {
      expanded.current = isHovered
      updateList()
    }
  }

  return (
    <div
      role="status"
      data-slot="toaster"
      data-position={position}
      className={cn(
        "pointer-events-none fixed z-[100] m-6 flex h-0 w-96 max-w-[calc(100%-3rem)]",
        vertical === "top" ? "top-0" : "bottom-0",
        horizontal === "start" && "start-0 justify-start",
        horizontal === "center" && "inset-x-0 mx-auto justify-center",
        horizontal === "end" && "end-0 justify-end",
        className
      )}
    >
      {toasts.map((toast) => (
        <ToastItem key={toast.id} toast={toast} vertical={vertical} register={register} onClose={() => destroy(toast.id)} onHover={hover} />
      ))}
    </div>
  )
}

function ToastItem({
  toast,
  vertical,
  register,
  onClose,
  onHover,
}: {
  toast: ToastRecord
  vertical: "top" | "bottom"
  register: (toast: ToastRecord, el: HTMLDivElement, contentEl: HTMLDivElement) => void
  onClose: () => void
  onHover: (hovered: boolean) => void
}) {
  const ref = React.useRef<HTMLDivElement>(null)

  React.useLayoutEffect(() => {
    const el = ref.current
    const contentEl = el?.firstElementChild

    if (el && contentEl instanceof HTMLDivElement) {
      register(toast, el, contentEl)
    }
    // Register once, as the toast mounts.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return (
    <div
      ref={ref}
      aria-atomic="true"
      data-slot="toast"
      data-variant={toast.variant ?? ""}
      className={cn("pointer-events-auto absolute w-xs max-w-sm sm:w-sm", vertical === "top" ? "top-0 pb-3" : "bottom-0 pt-3")}
      style={{ transition }}
      onMouseEnter={() => onHover(true)}
      onMouseLeave={() => onHover(false)}
    >
      <ToastCard toast={toast} onClose={onClose} />
    </div>
  )
}

export { Toaster, showToast }
export type { ToastOptions, ToastVariant, ToasterProps }
