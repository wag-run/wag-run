import * as React from "react"
import { cn } from "@/lib/utils"

/**
 * flux:card (its default variant and seamless body): a white panel with a
 * hairline border, rounded-xl, padded p-6, with Flux's faint top highlight.
 * Size sm and xs pad p-4 and round to rounded-lg.
 */
function Card({ size = "md", className, ...props }: React.ComponentProps<"div"> & { size?: "xs" | "sm" | "md" }) {
  const compact = size !== "md"

  return (
    <div
      data-slot="card"
      className={cn(
        "border bg-clip-padding dark:bg-clip-border",
        "[:where(&)]:border-zinc-900/10 dark:[:where(&)]:border-white/10",
        "[:where(&)]:shadow-xs dark:[:where(&)]:shadow-none",
        "relative after:pointer-events-none after:absolute after:inset-0 after:inset-ring after:[mask-image:linear-gradient(to_bottom,black,transparent)] [:where(&)]:after:inset-ring-white/25 dark:after:hidden",
        compact ? "rounded-lg p-4 after:rounded-[calc(var(--radius-lg)-1px)]" : "rounded-xl p-6 after:rounded-[calc(var(--radius-xl)-1px)]",
        "[:where(&)]:bg-white dark:[:where(&)]:bg-white/10",
        className
      )}
      {...props}
    />
  )
}

export { Card }
