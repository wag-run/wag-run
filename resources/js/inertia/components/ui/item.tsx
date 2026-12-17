import * as React from "react"
import { cn } from "@/lib/utils"

/*
 * wag.run: shadcn's item, for lists of rows you click to open: a bordered
 * group with a line between rows, each row a button with a title, a
 * description under it, and actions or a badge at the end.
 */

/** The bordered box around the rows. */
function ItemGroup({ className, ...props }: React.ComponentProps<"div">) {
  return <div data-slot="item-group" className={cn("divide-y divide-zinc-200 overflow-hidden rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700", className)} {...props} />
}

const sizes = {
  default: "gap-3 px-4 py-3",
  sm: "gap-2 px-3 py-2 text-sm",
}

/** One row: a button that opens it. */
function Item({ className, size = "default", type = "button", ...props }: React.ComponentProps<"button"> & { size?: keyof typeof sizes }) {
  return (
    <button
      type={type}
      data-slot="item"
      className={cn("flex w-full cursor-pointer text-start hover:bg-zinc-50 focus-visible:bg-zinc-50 focus-visible:outline-hidden dark:hover:bg-zinc-700/40 dark:focus-visible:bg-zinc-700/40", sizes[size], className)}
      {...props}
    />
  )
}

function ItemMedia({ className, ...props }: React.ComponentProps<"span">) {
  return <span data-slot="item-media" className={cn("shrink-0", className)} {...props} />
}

/** The title and description, taking the room left. */
function ItemContent({ className, ...props }: React.ComponentProps<"span">) {
  return <span data-slot="item-content" className={cn("min-w-0 flex-1", className)} {...props} />
}

function ItemTitle({ className, ...props }: React.ComponentProps<"span">) {
  return <span data-slot="item-title" className={cn("block truncate font-medium", className)} {...props} />
}

function ItemDescription({ className, ...props }: React.ComponentProps<"span">) {
  return <span data-slot="item-description" className={cn("block truncate text-xs text-zinc-500 dark:text-zinc-400", className)} {...props} />
}

/** Badges, times or buttons at the end of the row. */
function ItemActions({ className, ...props }: React.ComponentProps<"span">) {
  return <span data-slot="item-actions" className={cn("flex shrink-0 items-center gap-2", className)} {...props} />
}

export { ItemGroup, Item, ItemMedia, ItemContent, ItemTitle, ItemDescription, ItemActions }
