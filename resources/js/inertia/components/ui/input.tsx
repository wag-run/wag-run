import * as React from "react"
import { Input as InputPrimitive } from "@base-ui/react/input"
import { cn } from "@/lib/utils"

/** wag.run: restyled as flux:input. */
function Input({ className, type, ...props }: React.ComponentProps<"input">) {
  return (
    <InputPrimitive
      type={type}
      data-slot="input"
      className={cn(
        "block h-10 w-full min-w-0 appearance-none rounded-lg border border-zinc-200 border-b-zinc-300/80 bg-white px-3 py-2 text-base leading-[1.375rem] text-zinc-700 shadow-xs outline-none placeholder:text-zinc-400 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background disabled:pointer-events-none disabled:opacity-50 disabled:shadow-none aria-invalid:border-red-500 sm:text-sm dark:border-white/10 dark:bg-white/10 dark:text-zinc-300 dark:shadow-none dark:placeholder:text-zinc-400",
        className
      )}
      {...props}
    />
  )
}

export { Input }
