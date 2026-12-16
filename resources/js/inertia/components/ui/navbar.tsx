import * as React from "react"
import { mergeProps } from "@base-ui/react/merge-props"
import { useRender } from "@base-ui/react/use-render"
import { Icon, type IconVariant } from "@/components/icon"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:navbar and flux:navlist, ported class for class. A navbar
 * is a row of links with a bar under the current one, used as the section
 * tabs on Org settings; a navlist is the vertical list on Preferences.
 * Items render an <a>; pass render={<Link href="…" />} for Inertia links,
 * and `current` for the page you're on.
 */

const badgeColors: Record<string, string> = {
  zinc: "text-zinc-700 dark:text-zinc-200 bg-zinc-400/15 dark:bg-zinc-400/40",
  red: "text-red-700 dark:text-red-200 bg-red-400/20 dark:bg-red-400/40",
  amber: "text-amber-700 dark:text-amber-200 bg-amber-400/25 dark:bg-amber-400/40",
  green: "text-green-800 dark:text-green-200 bg-green-400/20 dark:bg-green-400/40",
  sky: "text-sky-800 dark:text-sky-200 bg-sky-400/20 dark:bg-sky-400/40",
}

function NavBadge({ color = "zinc", className, ...props }: React.ComponentProps<"span"> & { color?: string }) {
  return <span className={cn("min-w-5 rounded-sm px-1 py-0.5 text-center text-xs font-medium", badgeColors[color] ?? badgeColors.zinc, className)} {...props} />
}

/** flux:navbar */
function Navbar({ scrollable = false, className, ...props }: React.ComponentProps<"nav"> & { scrollable?: boolean }) {
  return <nav data-slot="navbar" className={cn("flex items-center gap-0.5 py-3", scrollable && "overflow-x-auto overflow-y-hidden", className)} {...props} />
}

type NavItemProps = useRender.ComponentProps<"a"> & {
  current?: boolean
  icon?: string | React.ReactElement
  iconTrailing?: string | React.ReactElement
  iconVariant?: IconVariant
  /** Show a dot on the icon. */
  iconDot?: boolean
  badge?: React.ReactNode
  badgeColor?: string
  /** Accent (the default) or zinc colours for the current item. */
  accent?: boolean
}

function navIcon(icon: string | React.ReactElement | undefined, variant: IconVariant, className: string, dot: boolean) {
  if (! icon) {
    return null
  }

  return (
    <div className="relative">
      {typeof icon === "string" ? <Icon name={icon} variant={variant} className={className} /> : icon}
      {dot && (
        <div className="absolute end-[-2px] top-[-2px]">
          <div className="size-[6px] rounded-full bg-zinc-500 dark:bg-zinc-400" />
        </div>
      )}
    </div>
  )
}

/** flux:navbar.item */
function NavbarItem({ current = false, icon, iconTrailing, iconVariant = "outline", iconDot = false, badge, badgeColor, accent = true, className, render, children, ...props }: NavItemProps) {
  const square = React.Children.count(children) === 0

  return useRender({
    defaultTagName: "a",
    render,
    props: mergeProps<"a">(
      {
        "data-slot": "navbar-item",
        "data-current": current ? "" : undefined,
        "aria-current": current ? "page" : undefined,
        className: cn(
          "relative flex h-8 items-center rounded-lg px-3",
          square && "px-2.5!",
          "text-zinc-500 dark:text-white/80",
          "data-current:after:absolute data-current:after:inset-x-0 data-current:after:-bottom-3 data-current:after:h-[2px]",
          "[--hover-fill:color-mix(in_oklab,_var(--color-accent-content),_transparent_90%)]",
          accent
            ? "hover:text-zinc-800 dark:hover:text-white data-current:text-(--color-accent-content) hover:data-current:text-(--color-accent-content) hover:bg-zinc-800/5 dark:hover:bg-white/10 hover:data-current:bg-(--hover-fill) data-current:after:bg-(--color-accent-content)"
            : "hover:text-zinc-800 dark:hover:text-white data-current:text-zinc-800 dark:data-current:text-zinc-100 hover:bg-zinc-100 dark:hover:bg-white/10 data-current:after:bg-zinc-800 dark:data-current:after:bg-white",
          className
        ),
        children: (
          <>
            {navIcon(icon, iconVariant, "size-5", iconDot)}
            {! square && <div className={cn(icon && "ms-3", "flex-1 text-sm leading-none font-medium whitespace-nowrap")} data-content="">{children}</div>}
            {typeof iconTrailing === "string" ? <Icon name={iconTrailing} variant={iconVariant} className="ms-1 size-5" /> : iconTrailing}
            {badge !== undefined && badge !== "" && <NavBadge color={badgeColor} className="ms-2">{badge}</NavBadge>}
          </>
        ),
      } as React.ComponentProps<"a">,
      props
    ),
  })
}

/** flux:navlist */
function Navlist({ className, ...props }: React.ComponentProps<"nav">) {
  return <nav data-slot="navlist" className={cn("flex min-h-auto flex-col overflow-visible", className)} {...props} />
}

/** flux:navlist.item (Flux's default variant). */
function NavlistItem({ current = false, icon, iconTrailing, iconVariant = "outline", iconDot = false, badge, badgeColor, accent = true, className, render, children, ...props }: NavItemProps) {
  const square = React.Children.count(children) === 0

  return useRender({
    defaultTagName: "a",
    render,
    props: mergeProps<"a">(
      {
        "data-slot": "navlist-item",
        "data-current": current ? "" : undefined,
        "aria-current": current ? "page" : undefined,
        className: cn(
          "relative flex h-10 items-center gap-3 rounded-lg lg:h-8",
          square && "px-2.5!",
          "my-px w-full px-3 py-0 text-start",
          "text-zinc-500 dark:text-white/80",
          accent
            ? "data-current:text-(--color-accent-content) hover:data-current:text-(--color-accent-content) data-current:bg-zinc-800/[4%] dark:data-current:bg-white/[7%] hover:text-zinc-800 dark:hover:text-white hover:bg-zinc-800/[4%] dark:hover:bg-white/[7%]"
            : "data-current:text-zinc-800 dark:data-current:text-zinc-100 data-current:bg-zinc-800/[4%] dark:data-current:bg-white/10 hover:text-zinc-800 dark:hover:text-white hover:bg-zinc-800/[4%] dark:hover:bg-white/10",
          className
        ),
        children: (
          <>
            {navIcon(icon, iconVariant, square ? "size-5!" : "size-4!", iconDot)}
            {! square && <div className="flex-1 text-sm leading-none font-medium whitespace-nowrap" data-content="">{children}</div>}
            {typeof iconTrailing === "string" ? <Icon name={iconTrailing} variant={iconVariant} className="size-4!" /> : iconTrailing}
            {badge !== undefined && badge !== "" && <NavBadge color={badgeColor}>{badge}</NavBadge>}
          </>
        ),
      } as React.ComponentProps<"a">,
      props
    ),
  })
}

export { Navbar, NavbarItem, Navlist, NavlistItem }
export type { NavItemProps }
