import * as React from "react"
import { cn } from "@/lib/utils"

type SeparatorProps = React.ComponentProps<"div"> & {
  orientation?: "horizontal" | "vertical"
  /** subtle is fainter (zinc-800/5 / white/10). */
  variant?: "default" | "subtle"
  /** Text in the middle of the line, such as "or". */
  text?: React.ReactNode
}

/** wag.run: flux:separator, ported class for class. */
function Separator({ orientation = "horizontal", variant = "default", text, className, ...props }: SeparatorProps) {
  const classes = cn(
    "border-0 [print-color-adjust:exact]",
    variant === "subtle" ? "bg-zinc-800/5 dark:bg-white/10" : "bg-zinc-800/15 dark:bg-white/20",
    // Flux's vertical classes are "self-stretch self-center"; self-stretch wins in its CSS.
    orientation === "horizontal" ? "h-px w-full" : "self-stretch w-px"
  )

  if (text) {
    return (
      <div data-slot="separator" data-orientation={orientation} role="none" className={cn("flex w-full items-center", className)} {...props}>
        <div className={cn(classes, "grow")} />
        <span className="mx-6 shrink text-sm font-medium whitespace-nowrap text-zinc-500 dark:text-zinc-300">{text}</span>
        <div className={cn(classes, "grow")} />
      </div>
    )
  }

  return <div data-slot="separator" data-orientation={orientation} role="none" className={cn(classes, "shrink-0", className)} {...props} />
}

export { Separator }
