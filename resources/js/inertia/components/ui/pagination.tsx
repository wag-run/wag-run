import * as React from "react"
import { Icon } from "@/components/icon"
import { useTrans } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/**
 * A Laravel paginator as Inertia receives it (LengthAwarePaginator's JSON).
 * Without last_page / total it's treated as a simple paginator: previous
 * and next only, with next_page_url saying whether there's another page.
 */
type Paginator = {
  current_page: number
  last_page?: number
  from?: number | null
  to?: number | null
  total?: number
  next_page_url?: string | null
}

type PaginationProps = Omit<React.ComponentProps<"div">, "onChange"> & {
  paginator: Paginator
  onPageChange: (page: number) => void
  /** Laravel's onEachSide: how many pages to show either side of the current one. */
  onEachSide?: number
}

/** Laravel's UrlWindow: the page numbers to show, with "..." between runs. */
function pageElements(current: number, last: number, onEachSide: number): (number[] | "...")[] {
  const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => from + index)

  if (last < onEachSide * 2 + 8) {
    return [range(1, last)]
  }

  const window = onEachSide + onEachSide

  if (current <= window) {
    return [range(1, window + onEachSide), "...", range(last - 1, last)]
  }

  if (current > last - window) {
    return [range(1, 2), "...", range(last - (window + (onEachSide - 1)), last)]
  }

  return [range(1, 2), "...", range(current - onEachSide, current + onEachSide), "...", range(last - 1, last)]
}

const arrowClasses = "flex size-6 items-center justify-center rounded-[6px]"
const enabledArrowClasses = "text-zinc-400 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/20 dark:hover:text-white"
const disabledArrowClasses = "text-zinc-300 dark:text-zinc-500"

/** flux:pagination, as flux:table :paginate draws it under a table. */
function Pagination({ paginator, onPageChange, onEachSide = 3, className, ...props }: PaginationProps) {
  const __ = useTrans()
  const current = paginator.current_page
  const simple = paginator.last_page === undefined || paginator.total === undefined
  const last = paginator.last_page ?? current
  const hasMore = simple ? !! paginator.next_page_url : current < last
  const hasPages = current > 1 || hasMore

  const arrow = (direction: "previous" | "next", enabled: boolean, mobile: boolean) => (
    <button
      type="button"
      disabled={! enabled}
      aria-label={__(direction === "previous" ? "common.previous_page" : "common.next_page")}
      onClick={() => onPageChange(direction === "previous" ? current - 1 : current + 1)}
      className={cn(arrowClasses, mobile && "size-8 sm:size-6", enabled ? enabledArrowClasses : disabledArrowClasses, simple && enabled && "dark:text-white")}
    >
      <Icon name={direction === "previous" ? "chevron-left" : "chevron-right"} variant="micro" className="rtl:hidden" />
      <Icon name={direction === "previous" ? "chevron-right" : "chevron-left"} variant="micro" className="hidden rtl:inline" />
    </button>
  )

  const track = "items-center rounded-[8px] border border-zinc-200 bg-white p-[1px] dark:border-white/10 dark:bg-white/10"

  if (simple) {
    return (
      <div data-slot="pagination" className={cn("flex items-center justify-between border-t border-zinc-100 pt-3 dark:border-zinc-700", className)} {...props}>
        <div />
        {hasPages && (
          <div className={cn("flex", track)}>
            {arrow("previous", current > 1, true)}
            {arrow("next", hasMore, true)}
          </div>
        )}
      </div>
    )
  }

  return (
    <div data-slot="pagination" className={cn("@container flex items-center justify-between gap-3 border-t border-zinc-100 pt-3 dark:border-zinc-700", className)} {...props}>
      {(paginator.total ?? 0) > 0 ? (
        <div className="text-xs font-medium whitespace-nowrap text-zinc-500 dark:text-zinc-400">
          {__("common.pagination_showing", { first: paginator.from ?? 0, last: paginator.to ?? 0, total: paginator.total ?? 0 })}
        </div>
      ) : (
        <div />
      )}
      {hasPages && (
        <>
          <div className={cn("flex @[40rem]:hidden", track)}>
            {arrow("previous", current > 1, true)}
            {arrow("next", hasMore, true)}
          </div>
          <div className={cn("hidden @[40rem]:flex", track)}>
            {arrow("previous", current > 1, false)}
            {pageElements(current, last, onEachSide).map((element, index) =>
              element === "..." ? (
                <div key={`dots-${index}`} aria-disabled="true" className="flex size-6 cursor-default items-center justify-center rounded-[6px] text-xs font-medium text-zinc-400 dark:text-zinc-400">
                  ...
                </div>
              ) : (
                element.map((page) =>
                  page === current ? (
                    <div key={page} aria-current="page" className="flex h-6 cursor-default items-center justify-center rounded-[6px] px-2 text-xs font-medium text-zinc-800 dark:text-white">
                      {page}
                    </div>
                  ) : (
                    <button
                      key={page}
                      type="button"
                      onClick={() => onPageChange(page)}
                      className="h-6 rounded-[6px] px-2 text-xs font-medium text-zinc-400 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/20 dark:hover:text-white"
                    >
                      {page}
                    </button>
                  )
                )
              )
            )}
            {arrow("next", hasMore, false)}
          </div>
        </>
      )}
    </div>
  )
}

export { Pagination }
export type { Paginator, PaginationProps }
