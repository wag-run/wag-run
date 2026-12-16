import { Button as ButtonPrimitive } from "@base-ui/react/button"
import { cva, type VariantProps } from "class-variance-authority"
import { cn } from "@/lib/utils"

/*
 * wag.run: variants and sizes restyled to match flux:button, so React and
 * Livewire buttons look the same side by side. Variants follow the design
 * brief: default (Flux's primary) for the main action, outline for other
 * actions, ghost for secondary and row actions, subtle for small helpers
 * beside a field, and destructive (Flux's danger, solid red) for deletes.
 */
const buttonVariants = cva(
  "group/button relative inline-flex shrink-0 items-center justify-center font-medium whitespace-nowrap outline-none select-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background disabled:pointer-events-none disabled:opacity-50 disabled:shadow-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4",
  {
    variants: {
      variant: {
        default:
          "border border-black/10 bg-primary text-primary-foreground shadow-[inset_0px_1px_--theme(--color-white/.2)] hover:bg-primary/90 dark:border-0",
        outline:
          "border border-zinc-200 border-b-zinc-300/80 bg-white text-zinc-800 shadow-xs hover:bg-zinc-50 aria-expanded:bg-zinc-50 dark:border-zinc-600 dark:bg-zinc-700 dark:text-white dark:hover:bg-zinc-600/75",
        secondary:
          "bg-secondary text-secondary-foreground hover:bg-zinc-800/10 dark:hover:bg-white/20",
        ghost:
          "bg-transparent text-zinc-800 hover:bg-zinc-800/5 aria-expanded:bg-zinc-800/5 dark:text-white dark:hover:bg-white/15 dark:aria-expanded:bg-white/15",
        subtle:
          "bg-transparent text-zinc-500 hover:bg-zinc-800/5 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/15 dark:hover:text-white",
        destructive:
          "bg-red-500 text-white shadow-[inset_0px_1px_var(--color-red-500),inset_0px_2px_--theme(--color-white/.15)] hover:bg-red-600 dark:bg-red-600 dark:shadow-none dark:hover:bg-red-500",
        link: "text-primary underline-offset-4 hover:underline",
      },
      size: {
        default:
          "h-10 gap-2 rounded-lg px-4 text-sm has-data-[icon=inline-start]:ps-3 has-data-[icon=inline-end]:pe-3",
        sm: "h-8 gap-2 rounded-md px-3 text-sm has-data-[icon=inline-start]:ps-2 has-data-[icon=inline-end]:pe-2",
        xs: "h-6 gap-1 rounded-md px-2 text-xs has-data-[icon=inline-start]:ps-1 has-data-[icon=inline-end]:pe-1 [&_svg:not([class*='size-'])]:size-3.5",
        icon: "size-10 rounded-lg [&_svg:not([class*='size-'])]:size-5",
        "icon-sm": "size-8 rounded-md [&_svg:not([class*='size-'])]:size-5",
        "icon-xs": "size-6 rounded-md",
      },
    },
    compoundVariants: [
      { variant: "outline", size: ["xs", "icon-xs"], className: "shadow-none" },
    ],
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  }
)

function Button({
  className,
  variant = "default",
  size = "default",
  ...props
}: ButtonPrimitive.Props & VariantProps<typeof buttonVariants>) {
  return (
    <ButtonPrimitive
      data-slot="button"
      className={cn(buttonVariants({ variant, size, className }))}
      {...props}
    />
  )
}

export { Button, buttonVariants }
