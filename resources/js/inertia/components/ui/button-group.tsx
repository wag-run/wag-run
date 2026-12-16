import * as React from "react"
import { cn } from "@/lib/utils"

/**
 * wag.run: flux:button.group: buttons (and inputs or selects) welded into
 * one control, with the inner corners squared and the shared borders
 * merged. Ghost and subtle buttons keep their own corners, as in Flux.
 */
function ButtonGroup({ className, ...props }: React.ComponentProps<"div">) {
  return (
    <div
      role="group"
      data-slot="button-group"
      className={cn(
        "group/button flex",
        // Input borders...
        "[&>[data-slot=input]:last-child:not(:first-child)>[data-group-target]:not([data-invalid])]:border-s-0",
        "[&>[data-slot=input]:not(:first-child):not(:last-child)>[data-group-target]:not([data-invalid])]:border-s-0",
        // Selects and other wrapped controls...
        "[&>*:last-child:not(:first-child)>[data-group-target]:not([data-invalid])]:border-s-0",
        "[&>*:not(:first-child):not(:last-child)>[data-group-target]:not([data-invalid])]:border-s-0",
        // Button borders...
        "[&>[data-group-target]:last-child:not(:first-child)]:border-s-0",
        "[&>[data-group-target]:not(:first-child):not(:last-child)]:border-s-0",
        // Weld the corners together...
        "[&>[data-group-target]:not(:first-child):not(:last-child)]:rounded-none",
        "[&>[data-group-target]:first-child:not(:last-child)]:rounded-e-none",
        "[&>[data-group-target]:last-child:not(:first-child)]:rounded-s-none",
        "[&>*:not(:first-child):not(:last-child):not(:only-child)>[data-group-target]]:rounded-none",
        "[&>*:first-child:not(:last-child)>[data-group-target]]:rounded-e-none",
        "[&>*:last-child:not(:first-child)>[data-group-target]]:rounded-s-none",
        className
      )}
      {...props}
    />
  )
}

export { ButtonGroup }
