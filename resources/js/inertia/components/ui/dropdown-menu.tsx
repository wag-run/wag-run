import * as React from "react"
import { Menu as MenuPrimitive } from "@base-ui/react/menu"
import { Icon, type IconVariant } from "@/components/icon"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:dropdown and flux:menu on Base UI's Menu, ported class for
 * class: items with mini icons (and a matching indent for items without one
 * when any item has an icon), danger items, headings, groups with a heading
 * between separators, submenus, and radio and checkbox items with Flux's
 * check at the start.
 */

function DropdownMenu({ ...props }: MenuPrimitive.Root.Props) {
  return <MenuPrimitive.Root data-slot="dropdown-menu" {...props} />
}

function DropdownMenuPortal({ ...props }: MenuPrimitive.Portal.Props) {
  return <MenuPrimitive.Portal data-slot="dropdown-menu-portal" {...props} />
}

/**
 * While its menu is open the trigger takes no pointer events, as Flux makes
 * the whole page inert then, so it doesn't show its hover colour. A click
 * on it still closes the menu, as a click outside it.
 */
function DropdownMenuTrigger({ className, ...props }: MenuPrimitive.Trigger.Props) {
  return <MenuPrimitive.Trigger data-slot="dropdown-menu-trigger" className={typeof className === "function" ? className : cn("data-popup-open:pointer-events-none", className)} {...props} />
}

export const menuClasses = "[:where(&)]:min-w-48 p-[.3125rem] rounded-lg shadow-xs border border-zinc-200 dark:border-zinc-600 bg-white dark:bg-zinc-700 focus:outline-hidden"

/** flux:menu, placed as flux:dropdown does: 5px from its trigger, bottom start by default. */
function DropdownMenuContent({
  align = "start",
  alignOffset = 0,
  side = "bottom",
  sideOffset = 5,
  className,
  ...props
}: MenuPrimitive.Popup.Props &
  Pick<
    MenuPrimitive.Positioner.Props,
    "align" | "alignOffset" | "side" | "sideOffset"
  >) {
  return (
    <MenuPrimitive.Portal>
      <MenuPrimitive.Positioner
        className="isolate z-50 outline-none"
        align={align}
        alignOffset={alignOffset}
        side={side}
        sideOffset={sideOffset}
      >
        <MenuPrimitive.Popup
          data-slot="dropdown-menu-content"
          className={cn("max-h-(--available-height) overflow-y-auto", menuClasses, className)}
          {...props}
        />
      </MenuPrimitive.Positioner>
    </MenuPrimitive.Portal>
  )
}

/** The w-7 indent an item or heading without an icon gets when others in the menu have one. */
function IconIndent() {
  return <div className="hidden w-7 [[data-slot=dropdown-menu-content]:has([data-has-icon])_&]:block [[data-indent-icons]_&]:block" />
}

const itemColors = {
  default: "text-zinc-800 data-highlighted:bg-zinc-50 dark:text-white dark:data-highlighted:bg-zinc-600",
  destructive: "text-zinc-800 data-highlighted:text-red-600 data-highlighted:bg-red-50 dark:text-white dark:data-highlighted:bg-red-400/20 dark:data-highlighted:text-red-400",
}

const itemIconColors = "**:data-[slot=menu-item-icon]:text-zinc-400 dark:**:data-[slot=menu-item-icon]:text-white/60 [&[data-highlighted]_[data-slot=menu-item-icon]]:text-current"

type ItemExtras = {
  /** A Flux icon name (or element) before the label. */
  icon?: string | React.ReactElement
  iconTrailing?: string | React.ReactElement
  iconVariant?: IconVariant
  /** Text at the end of the row, such as a shortcut. */
  suffix?: React.ReactNode
  kbd?: React.ReactNode
}

function itemContent({ icon, iconTrailing, iconVariant = "mini", suffix, kbd }: ItemExtras, children: React.ReactNode) {
  const outlineSize = iconVariant === "outline" ? "size-5" : undefined
  const end = kbd ?? suffix

  return (
    <>
      {typeof icon === "string" && icon !== "" ? <Icon name={icon} variant={iconVariant} className={cn("me-2", outlineSize)} data-slot="menu-item-icon" /> : icon ? icon : <IconIndent />}
      {children}
      {typeof end === "string" && end !== "" ? <div className="ms-auto text-xs text-zinc-400">{end}</div> : end}
      {typeof iconTrailing === "string" && iconTrailing !== "" ? (
        <Icon name={iconTrailing} variant={iconVariant} className={cn("ms-auto text-zinc-400 [[data-highlighted]_&]:text-current", outlineSize)} data-slot="menu-item-icon" />
      ) : (
        iconTrailing
      )}
    </>
  )
}

/** flux:menu.item. variant="destructive" (or "danger") turns it red when highlighted. */
function DropdownMenuItem({
  className,
  inset,
  variant = "default",
  icon,
  iconTrailing,
  iconVariant,
  suffix,
  kbd,
  children,
  ...props
}: MenuPrimitive.Item.Props &
  ItemExtras & {
    inset?: boolean
    variant?: "default" | "destructive" | "danger"
  }) {
  const resolved = variant === "danger" ? "destructive" : variant

  return (
    <MenuPrimitive.Item
      data-slot="dropdown-menu-item"
      data-inset={inset}
      data-variant={resolved}
      data-has-icon={icon ? "" : undefined}
      className={cn(
        "flex w-full items-center px-2 py-1.5 select-none focus:outline-hidden",
        "rounded-md",
        "text-start text-sm font-medium",
        "data-disabled:opacity-50",
        itemColors[resolved],
        itemIconColors,
        "data-inset:ps-9",
        className
      )}
      {...props}
    >
      {itemContent({ icon, iconTrailing, iconVariant, suffix, kbd }, children)}
    </MenuPrimitive.Item>
  )
}

const separatorBand = "-mx-[.3125rem] my-[.3125rem] h-px"
const separatorLine = "h-px w-full shrink-0 border-0 bg-zinc-800/15 [print-color-adjust:exact] dark:bg-zinc-600!"

/** flux:menu.separator */
function DropdownMenuSeparator({ className, ...props }: MenuPrimitive.Separator.Props) {
  return (
    <MenuPrimitive.Separator data-slot="dropdown-menu-separator" className={cn(separatorBand, className)} {...props}>
      <div className={separatorLine} />
    </MenuPrimitive.Separator>
  )
}

/** flux:menu.heading: a small grey heading inside the menu. */
function DropdownMenuHeading({ className, children, ...props }: React.ComponentProps<"div">) {
  return (
    <div data-slot="dropdown-menu-heading" className={cn("flex w-full items-center p-2 pb-1 text-start text-xs font-medium text-zinc-500 dark:text-zinc-300", className)} {...props}>
      <IconIndent />
      <div>{children}</div>
    </div>
  )
}

/** A heading for a DropdownMenuGroup, read out as the group's name. */
function DropdownMenuLabel({ className, children, inset: _inset, ...props }: MenuPrimitive.GroupLabel.Props & { inset?: boolean }) {
  return (
    <MenuPrimitive.GroupLabel data-slot="dropdown-menu-label" className={cn("flex w-full items-center p-2 pb-1 text-start text-xs font-medium text-zinc-500 dark:text-zinc-300", className)} {...props}>
      <IconIndent />
      <div>{children}</div>
    </MenuPrimitive.GroupLabel>
  )
}

/**
 * flux:menu.group: items under an optional heading, set off from the rest
 * of the menu by separators (none at the menu's edges or between two groups).
 */
function DropdownMenuGroup({ heading, className, children, ...props }: MenuPrimitive.Group.Props & { heading?: React.ReactNode }) {
  if (heading === undefined) {
    return <MenuPrimitive.Group data-slot="dropdown-menu-group" className={className} {...props}>{children}</MenuPrimitive.Group>
  }

  return (
    <MenuPrimitive.Group
      data-slot="dropdown-menu-group"
      className={cn(
        "-mx-[.3125rem] px-[.3125rem]",
        "[&+&>[data-slot=menu-separator-top]]:hidden [&:first-child>[data-slot=menu-separator-top]]:hidden [&:last-child>[data-slot=menu-separator-bottom]]:hidden",
        className
      )}
      {...props}
    >
      <div className={separatorBand} data-slot="menu-separator-top" role="none">
        <div className={separatorLine} />
      </div>
      <DropdownMenuLabel>{heading}</DropdownMenuLabel>
      {children}
      <div className={separatorBand} data-slot="menu-separator-bottom" role="none">
        <div className={separatorLine} />
      </div>
    </MenuPrimitive.Group>
  )
}

/**
 * Flux's submenus sit inside their parent menu's markup, so they take its
 * icon indent: when the parent has items with icons, the submenu's items
 * line up with theirs. The trigger tells its submenu through this context.
 */
const SubmenuIndentContext = React.createContext<{ indent: boolean; setIndent: (indent: boolean) => void } | null>(null)

function DropdownMenuSub({ ...props }: MenuPrimitive.SubmenuRoot.Props) {
  const [indent, setIndent] = React.useState(false)
  const context = React.useMemo(() => ({ indent, setIndent }), [indent])

  return (
    <SubmenuIndentContext.Provider value={context}>
      <MenuPrimitive.SubmenuRoot data-slot="dropdown-menu-sub" {...props} />
    </SubmenuIndentContext.Provider>
  )
}

/** flux:menu.submenu's item: a menu item with a chevron that opens the submenu. */
function DropdownMenuSubTrigger({
  className,
  inset,
  icon,
  iconVariant = "mini",
  children,
  ...props
}: MenuPrimitive.SubmenuTrigger.Props &
  Pick<ItemExtras, "icon" | "iconVariant"> & {
    inset?: boolean
  }) {
  const indentContext = React.useContext(SubmenuIndentContext)
  const triggerRef = React.useRef<HTMLDivElement | null>(null)

  React.useEffect(() => {
    const menu = triggerRef.current?.closest("[data-slot=dropdown-menu-content]")

    indentContext?.setIndent(!! menu?.querySelector(":scope > [data-has-icon], :scope > [data-slot=dropdown-menu-group] > [data-has-icon]"))
  })

  const chevronClasses = cn("ms-auto text-zinc-400 [[data-highlighted]>&]:text-current [[data-popup-open]>&]:text-current", iconVariant === "outline" && "size-5")

  return (
    <MenuPrimitive.SubmenuTrigger
      ref={triggerRef}
      data-slot="dropdown-menu-sub-trigger"
      data-inset={inset}
      data-has-icon={icon ? "" : undefined}
      className={cn(
        "flex w-full items-center rounded-md px-2 py-1.5 text-start text-sm font-medium select-none focus:outline-hidden data-disabled:opacity-50",
        itemColors.default,
        "data-popup-open:bg-zinc-50 dark:data-popup-open:bg-zinc-600",
        itemIconColors,
        className
      )}
      {...props}
    >
      {itemContent({ icon, iconVariant }, children)}
      <Icon name="chevron-right" variant={iconVariant} className={cn(chevronClasses, "rtl:hidden")} />
      <Icon name="chevron-left" variant={iconVariant} className={cn(chevronClasses, "hidden rtl:inline")} />
    </MenuPrimitive.SubmenuTrigger>
  )
}

/** The submenu itself: a flux:menu beside its item, overlapping it by 5px as Flux's does. */
function DropdownMenuSubContent({
  align = "start",
  alignOffset = 0,
  side = "inline-end",
  sideOffset = -5,
  ...props
}: React.ComponentProps<typeof DropdownMenuContent>) {
  const indent = React.useContext(SubmenuIndentContext)?.indent ?? false

  return <DropdownMenuContent data-slot="dropdown-menu-sub-content" data-indent-icons={indent ? "" : undefined} align={align} alignOffset={alignOffset} side={side} sideOffset={sideOffset} {...props} />
}

const checkableClasses = cn(
  "flex w-full items-center rounded-md px-2 py-1.5 text-start text-sm font-medium focus:outline-hidden",
  "data-disabled:opacity-50",
  itemColors.default,
  itemIconColors
)

/** flux:menu.checkbox: Flux's check in the indent while it's on. */
function DropdownMenuCheckboxItem({
  className,
  children,
  iconTrailing,
  iconVariant = "mini",
  suffix,
  kbd,
  inset: _inset,
  ...props
}: MenuPrimitive.CheckboxItem.Props & Omit<ItemExtras, "icon"> & { inset?: boolean }) {
  return (
    <MenuPrimitive.CheckboxItem data-slot="dropdown-menu-checkbox-item" data-has-icon="" className={cn("group/menu-checkbox", checkableClasses, className)} {...props}>
      <div className="w-7">
        <div className="hidden group-data-checked/menu-checkbox:block">
          <Icon name="check" variant={iconVariant} className={iconVariant === "outline" ? "size-5" : undefined} data-slot="menu-item-icon" />
        </div>
      </div>
      {children}
      {(kbd ?? suffix) && <div className="ms-auto text-xs opacity-50">{kbd ?? suffix}</div>}
      {typeof iconTrailing === "string" ? <Icon name={iconTrailing} variant={iconVariant} className="ms-auto" data-slot="menu-item-icon" /> : iconTrailing}
    </MenuPrimitive.CheckboxItem>
  )
}

function DropdownMenuRadioGroup({ ...props }: MenuPrimitive.RadioGroup.Props) {
  return (
    <MenuPrimitive.RadioGroup
      data-slot="dropdown-menu-radio-group"
      {...props}
    />
  )
}

/** flux:menu.radio: Flux's check in the indent while it's the chosen one. */
function DropdownMenuRadioItem({
  className,
  children,
  iconTrailing,
  iconVariant = "mini",
  suffix,
  kbd,
  inset: _inset,
  ...props
}: MenuPrimitive.RadioItem.Props & Omit<ItemExtras, "icon"> & { inset?: boolean }) {
  return (
    <MenuPrimitive.RadioItem data-slot="dropdown-menu-radio-item" data-has-icon="" className={cn("group/menu-radio", checkableClasses, className)} {...props}>
      <div className="w-7">
        <div className="hidden group-data-checked/menu-radio:block">
          <Icon name="check" variant={iconVariant} className={iconVariant === "outline" ? "size-5" : undefined} data-slot="menu-item-icon" />
        </div>
      </div>
      {children}
      {(kbd ?? suffix) && <div className="ms-auto text-xs opacity-50">{kbd ?? suffix}</div>}
      {typeof iconTrailing === "string" ? <Icon name={iconTrailing} variant={iconVariant} className="ms-auto" data-slot="menu-item-icon" /> : iconTrailing}
    </MenuPrimitive.RadioItem>
  )
}

/** A keyboard hint at the end of an item; DropdownMenuItem's kbd prop does the same. */
function DropdownMenuShortcut({
  className,
  ...props
}: React.ComponentProps<"span">) {
  return <span data-slot="dropdown-menu-shortcut" className={cn("ms-auto text-xs text-zinc-400", className)} {...props} />
}

export {
  DropdownMenu,
  DropdownMenuPortal,
  DropdownMenuTrigger,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuHeading,
  DropdownMenuLabel,
  DropdownMenuItem,
  DropdownMenuCheckboxItem,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuShortcut,
  DropdownMenuSub,
  DropdownMenuSubTrigger,
  DropdownMenuSubContent,
}
