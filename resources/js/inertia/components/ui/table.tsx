import * as React from "react"
import { Pagination, type Paginator } from "@/components/ui/pagination"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:table, ported class for class: no row hover, hairline rules
 * between rows, the first and last columns flush with the page, header
 * cells in zinc-800 and body cells in zinc-500 (variant="strong" for the
 * row's name). Pass paginator and onPageChange to draw Flux's pagination
 * under it, as :paginate does.
 *
 *     Table > TableHeader (flux:table.columns) > TableRow > TableHead (column)
 *     Table > TableBody (rows) > TableRow (row) > TableCell (cell)
 */

type TableProps = React.ComponentProps<"table"> & {
  paginator?: Paginator
  onPageChange?: (page: number) => void
  containerClassName?: string
}

function Table({ className, paginator, onPageChange, containerClassName, ...props }: TableProps) {
  return (
    <div data-slot="table-container" className={cn("flex flex-col", containerClassName)}>
      <div className="overflow-auto">
        <table
          data-slot="table"
          className={cn(
            "[:where(&)]:min-w-full table-fixed border-separate border-spacing-0 isolate",
            "text-zinc-800",
            "whitespace-nowrap [&_dialog]:whitespace-normal [&_[popover]]:whitespace-normal",
            className
          )}
          {...props}
        />
      </div>
      {paginator && onPageChange && <Pagination className="shrink-0" paginator={paginator} onPageChange={onPageChange} />}
    </div>
  )
}

/** flux:table.columns: the <thead>. Put the TableHeads in a TableRow. */
function TableHeader({ className, sticky = false, ...props }: React.ComponentProps<"thead"> & { sticky?: boolean }) {
  return <thead data-slot="table-header" className={cn(sticky && "sticky top-0 z-20", className)} {...props} />
}

/** flux:table.rows */
function TableBody({ className, ...props }: React.ComponentProps<"tbody">) {
  return <tbody data-slot="table-body" className={className} {...props} />
}

function TableFooter({ className, ...props }: React.ComponentProps<"tfoot">) {
  return <tfoot data-slot="table-footer" className={className} {...props} />
}

/** flux:table.row */
function TableRow({ className, ...props }: React.ComponentProps<"tr">) {
  return <tr data-slot="table-row" className={className} {...props} />
}

type Align = "start" | "center" | "end"

/** flux:table.column */
function TableHead({ className, align = "start", children, ...props }: Omit<React.ComponentProps<"th">, "align"> & { align?: Align }) {
  return (
    <th
      data-slot="table-head"
      className={cn(
        "px-3 py-3 first:ps-0 last:pe-0",
        "text-start text-sm font-medium text-zinc-800 dark:text-white",
        "border-b border-zinc-800/10 dark:border-white/20",
        className
      )}
      {...props}
    >
      <div className={cn("flex", align === "center" && "justify-center", align === "end" && "justify-end")}>{children}</div>
    </th>
  )
}

/** flux:table.cell */
function TableCell({ className, align = "start", variant = "default", ...props }: Omit<React.ComponentProps<"td">, "align"> & { align?: Align; variant?: "default" | "strong" }) {
  return (
    <td
      data-slot="table-cell"
      className={cn(
        "[:where(&)]:px-3 [:where(&)]:py-3 text-sm first:ps-0 last:pe-0",
        align === "center" && "text-center [&>*]:mx-auto",
        align === "end" && "text-end [&>*]:ms-auto",
        variant === "strong" ? "font-medium text-zinc-800 dark:text-white" : "text-zinc-500 dark:text-zinc-300",
        "border-zinc-800/10 not-in-[tr:first-child]:border-t dark:border-white/20",
        className
      )}
      {...props}
    />
  )
}

function TableCaption({ className, ...props }: React.ComponentProps<"caption">) {
  return <caption data-slot="table-caption" className={cn("mt-4 text-sm text-zinc-500 dark:text-zinc-400", className)} {...props} />
}

export { Table, TableHeader, TableBody, TableFooter, TableHead, TableRow, TableCell, TableCaption }
