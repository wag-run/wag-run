import * as React from "react"
import { cn } from "@/lib/utils"

/** flux:spacer: takes up the free space in a flex row, pushing what follows to the end. */
function Spacer({ className, ...props }: React.ComponentProps<"div">) {
  return <div data-slot="spacer" className={cn("flex-1", className)} {...props} />
}

export { Spacer }
