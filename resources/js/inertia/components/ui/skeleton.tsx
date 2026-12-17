import * as React from "react"
import { cn } from "@/lib/utils"

type Animate = "shimmer" | "pulse"

const shimmer = [
  "relative before:absolute before:inset-0 before:-translate-x-full",
  "overflow-hidden isolate",
  "[:where(&)]:[--flux-shimmer-color:white]",
  "dark:[:where(&)]:[--flux-shimmer-color:var(--color-zinc-900)]",
  "before:z-10 before:animate-[flux-shimmer_2s_infinite]",
  "before:bg-gradient-to-r before:from-transparent before:via-[var(--flux-shimmer-color)]/50 dark:before:via-[var(--flux-shimmer-color)]/50 before:to-transparent",
].join(" ")

/** flux:skeleton: a grey placeholder block (h-4 by default). */
function Skeleton({ animate, className, ...props }: React.ComponentProps<"div"> & { animate?: Animate }) {
  return (
    <div
      data-slot="skeleton"
      className={cn("[:where(&)]:h-4 [:where(&)]:rounded-md [:where(&)]:bg-zinc-400/20", animate === "shimmer" ? shimmer : animate === "pulse" ? "animate-pulse" : "", className)}
      {...props}
    />
  )
}

/** flux:skeleton.line: a placeholder line of text. */
function SkeletonLine({ size = "base", animate, className, ...props }: React.ComponentProps<"div"> & { size?: "base" | "lg"; animate?: Animate }) {
  return (
    <div
      data-slot="skeleton-line"
      className={cn("[:where(&)]:w-full", size === "lg" ? "h-6 py-[2px]" : "[:where(&)]:h-5 py-[3px]", animate === "shimmer" ? shimmer : animate === "pulse" ? "animate-pulse" : "", className)}
      {...props}
    >
      <div className="h-full [:where(&)]:rounded [:where(&)]:bg-zinc-400/20" />
    </div>
  )
}

export { Skeleton, SkeletonLine }
