import { mergeProps } from "@base-ui/react/merge-props"
import { useRender } from "@base-ui/react/use-render"
import { cva, type VariantProps } from "class-variance-authority"
import { cn } from "@/lib/utils"

/*
 * wag.run: restyled as flux:badge, with a colour per meaning from the design
 * brief: zinc (none), red (failed), amber (waiting), green (done) and sky
 * (in progress). Size sm is the one tables and toolbars use.
 */
const badgeVariants = cva(
  "group/badge inline-flex w-fit shrink-0 items-center justify-center gap-1 overflow-hidden rounded-md px-2 py-1 font-medium whitespace-nowrap [print-color-adjust:exact] [&>svg]:pointer-events-none",
  {
    variants: {
      variant: {
        zinc: "bg-zinc-400/15 text-zinc-700 dark:bg-zinc-400/40 dark:text-zinc-200",
        red: "bg-red-400/20 text-red-700 dark:bg-red-400/40 dark:text-red-200",
        amber: "bg-amber-400/25 text-amber-700 dark:bg-amber-400/40 dark:text-amber-200",
        green: "bg-green-400/20 text-green-800 dark:bg-green-400/40 dark:text-green-200",
        sky: "bg-sky-400/20 text-sky-800 dark:bg-sky-400/40 dark:text-sky-200",
      },
      size: {
        default: "text-sm [&>svg]:size-4",
        sm: "text-xs [&>svg]:size-3",
      },
    },
    defaultVariants: {
      variant: "zinc",
      size: "default",
    },
  }
)

function Badge({
  className,
  variant = "zinc",
  size = "default",
  render,
  ...props
}: useRender.ComponentProps<"span"> & VariantProps<typeof badgeVariants>) {
  return useRender({
    defaultTagName: "span",
    props: mergeProps<"span">(
      {
        className: cn(badgeVariants({ variant, size }), className),
      },
      props
    ),
    render,
    state: {
      slot: "badge",
      variant,
    },
  })
}

export { Badge, badgeVariants }
