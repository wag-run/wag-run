import { ContextMenu as ContextMenuPrimitive } from "@base-ui/react/context-menu"
import { DropdownMenuGroup, DropdownMenuHeading, DropdownMenuItem, DropdownMenuSeparator, menuClasses } from "@/components/ui/dropdown-menu"
import { cn } from "@/lib/utils"

/*
 * wag.run: shadcn's context-menu on Base UI's ContextMenu, drawn as the
 * dropdown menu is (flux:menu), so a right-click menu and a button's menu
 * look the same. It opens at the pointer and takes the dropdown's items.
 */

function ContextMenu({ ...props }: ContextMenuPrimitive.Root.Props) {
  return <ContextMenuPrimitive.Root data-slot="context-menu" {...props} />
}

/** The area a right-click opens the menu over. */
function ContextMenuTrigger({ ...props }: ContextMenuPrimitive.Trigger.Props) {
  return <ContextMenuPrimitive.Trigger data-slot="context-menu-trigger" {...props} />
}

/** The menu, at the pointer, kept on screen. */
function ContextMenuContent({ className, ...props }: ContextMenuPrimitive.Popup.Props) {
  return (
    <ContextMenuPrimitive.Portal>
      <ContextMenuPrimitive.Positioner className="isolate z-50 outline-none" align="start" side="bottom" sideOffset={2} collisionPadding={4}>
        {/* Same slot as the dropdown's, so items line up behind its icon indent. */}
        <ContextMenuPrimitive.Popup
          data-slot="dropdown-menu-content"
          className={cn("max-h-(--available-height) overflow-y-auto", menuClasses, className)}
          {...props}
        />
      </ContextMenuPrimitive.Positioner>
    </ContextMenuPrimitive.Portal>
  )
}

const ContextMenuItem = DropdownMenuItem
const ContextMenuSeparator = DropdownMenuSeparator
const ContextMenuGroup = DropdownMenuGroup
const ContextMenuHeading = DropdownMenuHeading

export {
  ContextMenu,
  ContextMenuTrigger,
  ContextMenuContent,
  ContextMenuItem,
  ContextMenuSeparator,
  ContextMenuGroup,
  ContextMenuHeading,
}
