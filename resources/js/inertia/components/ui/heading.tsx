import * as React from "react"
import { cn } from "@/lib/utils"

type HeadingProps = React.ComponentProps<"div"> & {
  /** base (text-sm), lg (text-base), xl (text-2xl, page titles) or 2xl (text-4xl). */
  size?: "base" | "lg" | "xl" | "2xl"
  /** Renders h1–h4; without a level it's a div, as in Flux. */
  level?: 1 | 2 | 3 | 4
  /** Use the accent colour instead of zinc-800 / white. */
  accent?: boolean
}

const headingSizes = {
  base: "text-sm",
  lg: "text-base",
  xl: "text-2xl",
  "2xl": "text-4xl",
}

/** flux:heading */
function Heading({ size = "base", level, accent = false, className, ...props }: HeadingProps) {
  const Tag = level ? (`h${level}` as const) : "div"

  return (
    <Tag
      data-slot="heading"
      className={cn(
        "font-medium",
        accent ? "text-[var(--color-accent-content)]" : "[:where(&)]:text-zinc-800 [:where(&)]:dark:text-white",
        headingSizes[size],
        "[&:has(+[data-slot=subheading])]:mb-2 [[data-slot=subheading]+&]:mt-2",
        className
      )}
      {...props}
    />
  )
}

type SubheadingProps = React.ComponentProps<"div"> & {
  size?: "sm" | "base" | "lg" | "xl"
}

/** flux:subheading */
function Subheading({ size = "base", className, ...props }: SubheadingProps) {
  return (
    <div
      data-slot="subheading"
      className={cn(
        { xl: "text-lg", lg: "text-base", base: "text-sm", sm: "text-xs" }[size],
        "[:where(&)]:text-zinc-500 [:where(&)]:dark:text-white/70",
        className
      )}
      {...props}
    />
  )
}

export { Heading, Subheading }
export type { HeadingProps, SubheadingProps }
