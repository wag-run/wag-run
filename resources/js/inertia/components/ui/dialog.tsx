import * as React from "react"
import { Dialog as DialogPrimitive } from "@base-ui/react/dialog"
import { Button } from "@/components/ui/button"
import { useTrans } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:modal on Base UI's Dialog, ported class for class: a white
 * (zinc-800) card, p-6, rounded-xl, centred the way a native <dialog> is,
 * over Flux's 10% black backdrop, fading and scaling in from 95%. Sizes are
 * the design brief's md:w-md, md:w-lg and md:w-xl; without one it's as wide
 * as its content (up to max-w-xl). variant="flyout" slides in from the end
 * as a full-height panel.
 *
 * Content has no spacing of its own; wrap it in space-y-6 as the Blade
 * modals do. The close button is Flux's ghost x-mark in the corner.
 */

function Dialog({ ...props }: DialogPrimitive.Root.Props) {
  return <DialogPrimitive.Root data-slot="dialog" {...props} />
}

function DialogTrigger({ ...props }: DialogPrimitive.Trigger.Props) {
  return <DialogPrimitive.Trigger data-slot="dialog-trigger" {...props} />
}

function DialogPortal({ ...props }: DialogPrimitive.Portal.Props) {
  return <DialogPrimitive.Portal data-slot="dialog-portal" {...props} />
}

function DialogClose({ ...props }: DialogPrimitive.Close.Props) {
  return <DialogPrimitive.Close data-slot="dialog-close" {...props} />
}

/** [data-flux-modal] > dialog::backdrop */
function DialogOverlay({ className, ...props }: DialogPrimitive.Backdrop.Props) {
  return (
    <DialogPrimitive.Backdrop
      data-slot="dialog-overlay"
      className={cn(
        "fixed inset-0 isolate z-50 bg-black/10 transition-opacity duration-150 data-ending-style:opacity-0 data-ending-style:duration-75 data-starting-style:opacity-0",
        className
      )}
      {...props}
    />
  )
}

const modalSizes = {
  auto: "",
  md: "md:w-md",
  lg: "md:w-lg",
  xl: "md:w-xl",
}

type ModalOptions = {
  size?: keyof typeof modalSizes
  variant?: "default" | "flyout"
}

/** The classes of the modal's card, shared with AlertDialogContent. */
function modalClasses({ size = "md", variant = "default" }: ModalOptions = {}): string {
  if (variant === "flyout") {
    return cn(
      "fixed inset-y-0 end-0 z-50 m-0 max-h-dvh min-h-dvh overflow-y-auto border-s border-transparent bg-white p-8 outline-none md:[:where(&)]:min-w-[25rem] dark:border-zinc-700 dark:bg-zinc-800",
      "transition-[opacity,translate] duration-150 data-ending-style:translate-x-[50px] data-ending-style:opacity-0 data-ending-style:duration-75 data-starting-style:translate-x-[50px] data-starting-style:opacity-0 rtl:data-ending-style:-translate-x-[50px] rtl:data-starting-style:-translate-x-[50px]",
      modalSizes[size]
    )
  }

  return cn(
    // A native <dialog>: fixed, centred by auto margins, as wide as its content...
    "fixed inset-0 z-50 m-auto h-fit max-h-[calc(100%-6px-2em)] w-fit max-w-[calc(100%-6px-2em)] overflow-auto outline-none",
    "p-6 [:where(&)]:max-w-xl [:where(&)]:min-w-xs rounded-xl bg-white shadow-lg ring ring-black/5 dark:bg-zinc-800 dark:ring-zinc-700",
    "transition-[opacity,scale] duration-150 data-ending-style:scale-95 data-ending-style:opacity-0 data-ending-style:duration-75 data-starting-style:scale-95 data-starting-style:opacity-0",
    modalSizes[size]
  )
}

/** Flux's close button in the modal's top corner. */
function ModalCloseButton({ close: Close }: { close: typeof DialogPrimitive.Close }) {
  const __ = useTrans()

  return (
    <div className="absolute end-0 top-0 me-4 mt-4">
      <Close
        render={
          <Button
            variant="ghost"
            size="sm"
            icon="x-mark"
            aria-label={__("common.close")}
            className="text-zinc-400! hover:text-zinc-800! dark:text-zinc-500! dark:hover:text-white!"
          />
        }
      />
    </div>
  )
}

function DialogContent({
  className,
  children,
  size = "md",
  variant = "default",
  showCloseButton = true,
  initialFocus,
  ref,
  ...props
}: DialogPrimitive.Popup.Props &
  ModalOptions & {
    showCloseButton?: boolean
  }) {
  const popupRef = React.useRef<HTMLDivElement | null>(null)

  const setRefs = (element: HTMLDivElement | null) => {
    popupRef.current = element

    if (typeof ref === "function") {
      ref(element)
    } else if (ref) {
      ref.current = element
    }
  }

  // Like Flux's modal, opening doesn't jump into the first field: focus
  // stays on the modal itself unless something inside has autoFocus.
  const focusLikeFlux = () => {
    const popup = popupRef.current
    const active = document.activeElement

    return popup && active instanceof HTMLElement && popup.contains(active) ? active : (popup ?? true)
  }

  return (
    <DialogPortal>
      <DialogOverlay />
      <DialogPrimitive.Popup
        ref={setRefs}
        data-slot="dialog-content"
        initialFocus={initialFocus ?? focusLikeFlux}
        className={cn(modalClasses({ size, variant }), className)}
        {...props}
      >
        {children}
        {showCloseButton && <ModalCloseButton close={DialogPrimitive.Close} />}
      </DialogPrimitive.Popup>
    </DialogPortal>
  )
}

/** The title and the text under it. */
function DialogHeader({ className, ...props }: React.ComponentProps<"div">) {
  return <div data-slot="dialog-header" className={cn("flex flex-col gap-2", className)} {...props} />
}

/** The actions, bottom right: ghost Cancel, then the primary (or danger) action. */
function DialogFooter({
  className,
  showCloseButton = false,
  children,
  ...props
}: React.ComponentProps<"div"> & {
  showCloseButton?: boolean
}) {
  const __ = useTrans()

  return (
    <div data-slot="dialog-footer" className={cn("flex justify-end gap-2", className)} {...props}>
      {showCloseButton && <DialogPrimitive.Close render={<Button variant="ghost" />}>{__("common.close")}</DialogPrimitive.Close>}
      {children}
    </div>
  )
}

/** flux:heading size="lg" */
function DialogTitle({ className, ...props }: DialogPrimitive.Title.Props) {
  return <DialogPrimitive.Title data-slot="dialog-title" className={cn("text-base font-medium text-zinc-800 dark:text-white", className)} {...props} />
}

/** flux:text */
function DialogDescription({ className, ...props }: DialogPrimitive.Description.Props) {
  return <DialogPrimitive.Description data-slot="dialog-description" className={cn("text-sm font-normal text-zinc-500 dark:text-white/70", className)} {...props} />
}

export {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogOverlay,
  DialogPortal,
  DialogTitle,
  DialogTrigger,
  ModalCloseButton,
  modalClasses,
}
