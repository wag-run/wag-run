import type * as React from "react"
import { mergeProps } from "@base-ui/react/merge-props"
import { useRender } from "@base-ui/react/use-render"
import { cn } from "@/lib/utils"

type LinkProps = useRender.ComponentProps<"a"> & {
  /** default (underlined), ghost (underlined on hover) or subtle (grey, no underline). */
  variant?: "default" | "ghost" | "subtle"
  /** The accent colour (the default) or zinc. */
  accent?: boolean
  /** Open in a new tab. */
  external?: boolean
}

/**
 * flux:link. Renders an <a>; pass render={<Link href="…" />} for an Inertia
 * link or render={<button type="button" />} for a link-styled button.
 */
function TextLink({ variant = "default", accent = true, external = false, className, render, ...props }: LinkProps) {
  return useRender({
    defaultTagName: "a",
    render,
    props: mergeProps<"a">(
      {
        "data-slot": "link",
        target: external ? "_blank" : undefined,
        className: cn(
          "inline font-medium underline-offset-[6px] hover:decoration-current",
          { ghost: "no-underline hover:underline", subtle: "no-underline", default: "underline" }[variant],
          "[[data-color]>&]:text-inherit [[data-color]>&]:decoration-current/20 dark:[[data-color]>&]:decoration-current/50 [[data-color]>&]:hover:decoration-current",
          variant === "subtle"
            ? "text-zinc-500 dark:text-white/70 hover:text-zinc-800 dark:hover:text-white"
            : accent
              ? "text-[var(--color-accent-content)] decoration-[color-mix(in_oklab,var(--color-accent-content),transparent_80%)]"
              : "text-zinc-800 dark:text-white decoration-zinc-800/20 dark:decoration-white/20",
          className
        ),
      } as React.ComponentProps<"a">,
      props
    ),
  })
}

export { TextLink }
export type { LinkProps }
