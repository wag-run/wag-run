import * as React from "react"
import { mergeProps } from "@base-ui/react/merge-props"
import { useRender } from "@base-ui/react/use-render"
import { Icon, type IconVariant } from "@/components/icon"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:avatar and flux:profile, ported class for class. An avatar
 * shows an image, an icon, or initials (taken from `name` the way Flux
 * does: the first letters of the first two words, or the first two
 * letters of a single word).
 */

const colors = ["red", "orange", "amber", "yellow", "lime", "green", "emerald", "teal", "cyan", "sky", "blue", "indigo", "violet", "purple", "fuchsia", "pink", "rose"] as const

type AvatarColor = (typeof colors)[number]

const colorClasses: Record<AvatarColor, string> = {
  red: "bg-red-200 text-red-800",
  orange: "bg-orange-200 text-orange-800",
  amber: "bg-amber-200 text-amber-800",
  yellow: "bg-yellow-200 text-yellow-800",
  lime: "bg-lime-200 text-lime-800",
  green: "bg-green-200 text-green-800",
  emerald: "bg-emerald-200 text-emerald-800",
  teal: "bg-teal-200 text-teal-800",
  cyan: "bg-cyan-200 text-cyan-800",
  sky: "bg-sky-200 text-sky-800",
  blue: "bg-blue-200 text-blue-800",
  indigo: "bg-indigo-200 text-indigo-800",
  violet: "bg-violet-200 text-violet-800",
  purple: "bg-purple-200 text-purple-800",
  fuchsia: "bg-fuchsia-200 text-fuchsia-800",
  pink: "bg-pink-200 text-pink-800",
  rose: "bg-rose-200 text-rose-800",
}

const badgeColorClasses: Record<string, string> = {
  red: "bg-red-500 dark:bg-red-400",
  orange: "bg-orange-500 dark:bg-orange-400",
  amber: "bg-amber-500 dark:bg-amber-400",
  yellow: "bg-yellow-500 dark:bg-yellow-400",
  lime: "bg-lime-500 dark:bg-lime-400",
  green: "bg-green-500 dark:bg-green-400",
  emerald: "bg-emerald-500 dark:bg-emerald-400",
  teal: "bg-teal-500 dark:bg-teal-400",
  cyan: "bg-cyan-500 dark:bg-cyan-400",
  sky: "bg-sky-500 dark:bg-sky-400",
  blue: "bg-blue-500 dark:bg-blue-400",
  indigo: "bg-indigo-500 dark:bg-indigo-400",
  violet: "bg-violet-500 dark:bg-violet-400",
  purple: "bg-purple-500 dark:bg-purple-400",
  fuchsia: "bg-fuchsia-500 dark:bg-fuchsia-400",
  pink: "bg-pink-500 dark:bg-pink-400",
  rose: "bg-rose-500 dark:bg-rose-400",
  zinc: "bg-zinc-400 dark:bg-zinc-300",
  gray: "bg-zinc-400 dark:bg-zinc-300",
}

/** PHP's crc32(), so color="auto" picks the same colour as Flux does for a name. */
function crc32(text: string): number {
  let crc = 0xffffffff

  for (const byte of new TextEncoder().encode(text)) {
    crc ^= byte

    for (let bit = 0; bit < 8; bit++) {
      crc = crc & 1 ? (crc >>> 1) ^ 0xedb88320 : crc >>> 1
    }
  }

  return (crc ^ 0xffffffff) >>> 0
}

/** Flux's initials: "Ada Lovelace" → "AL", "Ada" → "Ad". */
function initialsFor(name: string): string {
  const parts = name.trim().split(" ").filter(Boolean)

  if (parts.length > 1) {
    return (parts[0].charAt(0) + parts[1].charAt(0)).toUpperCase()
  }

  return parts.length === 1 ? parts[0].charAt(0).toUpperCase() + parts[0].charAt(1).toLowerCase() : ""
}

type AvatarSize = "xs" | "sm" | "md" | "lg" | "xl"

type AvatarProps = Omit<useRender.ComponentProps<"div">, "color"> & {
  name?: string
  initials?: string
  src?: string
  alt?: string
  /** A Flux icon name, shown instead of initials. */
  icon?: string
  iconVariant?: IconVariant
  size?: AvatarSize
  circle?: boolean
  /** A colour for the initials' background, or "auto" to pick one from the name. */
  color?: AvatarColor | "auto"
  /** A small status mark in a corner: true for a dot, or text. */
  badge?: React.ReactNode
  badgeColor?: string
  badgeCircle?: boolean
  badgePosition?: "top left" | "top right" | "bottom left" | "bottom right"
  badgeVariant?: "solid" | "outline"
  /** A tooltip; true shows the name. */
  tooltip?: React.ReactNode
}

function Avatar({
  name,
  initials,
  src,
  alt,
  icon,
  iconVariant = "solid",
  size = "md",
  circle = false,
  color,
  badge,
  badgeColor,
  badgeCircle = false,
  badgePosition = "bottom right",
  badgeVariant,
  tooltip,
  className,
  render,
  children,
  ...props
}: AvatarProps) {
  const resolvedInitials = initials ?? (name ? initialsFor(name) : undefined)
  const hasText = icon !== undefined || resolvedInitials !== undefined || React.Children.count(children) > 0
  const resolvedIcon = ! hasText && ! src ? "user" : icon
  const resolvedColor = color === "auto" ? colors[crc32(name ?? icon ?? resolvedInitials ?? "") % colors.length] : color

  const element = useRender({
    defaultTagName: "div",
    render,
    props: mergeProps<"div">(
      {
        "data-slot": "avatar",
        "data-size": size,
        "data-circle": circle ? "true" : undefined,
        className: cn(
          {
            xl: "[:where(&)]:size-16 [:where(&)]:text-base",
            lg: "[:where(&)]:size-12 [:where(&)]:text-base",
            md: "[:where(&)]:size-10 [:where(&)]:text-sm",
            sm: "[:where(&)]:size-8 [:where(&)]:text-sm",
            xs: "[:where(&)]:size-6 [:where(&)]:text-xs",
          }[size],
          circle
            ? "[--avatar-radius:calc(infinity*1px)]"
            : { xl: "[--avatar-radius:var(--radius-xl)]", lg: "[--avatar-radius:var(--radius-lg)]", md: "[--avatar-radius:var(--radius-lg)]", sm: "[--avatar-radius:var(--radius-md)]", xs: "[--avatar-radius:var(--radius-sm)]" }[size],
          "relative flex-none isolate flex items-center justify-center",
          "[:where(&)]:font-medium",
          "rounded-[var(--avatar-radius)]",
          "[:where(&)]:bg-zinc-200 [:where(&)]:dark:bg-zinc-600 [:where(&)]:text-zinc-800 [:where(&)]:dark:text-white",
          resolvedColor && colorClasses[resolvedColor],
          "after:absolute after:inset-0 after:inset-ring-[1px] after:inset-ring-black/7 dark:after:inset-ring-white/10",
          circle ? "after:rounded-full" : { xl: "after:rounded-xl", lg: "after:rounded-lg", md: "after:rounded-lg", sm: "after:rounded-md", xs: "after:rounded-sm" }[size],
          className
        ),
        children: (
          <>
            {src ? (
              <img src={src} alt={alt ?? name ?? ""} className="size-full rounded-[var(--avatar-radius)] object-cover" />
            ) : resolvedIcon ? (
              <Icon name={resolvedIcon} variant={iconVariant} className={cn("opacity-75", { lg: "size-8", sm: "size-5", xs: "size-4" }[size as string] ?? "size-6")} />
            ) : (
              <span className="select-none">{resolvedInitials ?? children}</span>
            )}
            {badge && (
              <div
                aria-hidden="true"
                className={cn(
                  "absolute z-10 ring-[2px] ring-white dark:ring-zinc-900",
                  size === "sm" || size === "xs" ? "h-2 min-w-2" : "h-3 min-w-3",
                  "flex items-center justify-center overflow-hidden tabular-nums",
                  "text-[.625rem] font-medium text-zinc-800 dark:text-white",
                  badgeCircle ? "rounded-full" : "rounded-[3px]",
                  badgeVariant === "outline" && ["after:absolute after:inset-[3px] after:bg-white dark:after:bg-zinc-900", badgeCircle ? "after:rounded-full" : "after:rounded-[1px]"],
                  { "top left": "top-0 left-0", "top right": "top-0 right-0", "bottom left": "bottom-0 left-0", "bottom right": "bottom-0 right-0" }[badgePosition],
                  (badgeColor && badgeColorClasses[badgeColor]) ?? "bg-white dark:bg-zinc-900"
                )}
              >
                {typeof badge === "string" ? badge : null}
              </div>
            )}
          </>
        ),
      } as React.ComponentProps<"div">,
      props
    ),
  })

  if (! tooltip) {
    return element
  }

  return (
    <Tooltip>
      <TooltipTrigger render={element} />
      <TooltipContent>{tooltip === true ? name : tooltip}</TooltipContent>
    </Tooltip>
  )
}

type ProfileProps = React.ComponentProps<"button"> & {
  name?: string
  initials?: string
  /** An image URL for the avatar, or a whole <Avatar>. */
  avatar?: string | React.ReactElement
  circle?: boolean
  /** Show the chevron (the default) or not. */
  chevron?: boolean
  iconTrailing?: string
  iconVariant?: IconVariant
  /** Extra props for the generated avatar, such as its badge. */
  avatarProps?: Partial<AvatarProps>
}

/** flux:profile: an avatar, an optional name and a chevron, as a button that opens a menu. */
function Profile({ name, initials, avatar, circle, chevron = true, iconTrailing, iconVariant = "micro", avatarProps, className, ...props }: ProfileProps) {
  const trailing = iconTrailing ?? (chevron ? "chevron-down" : undefined)

  return (
    <button
      type="button"
      data-slot="profile"
      className={cn(
        "group flex items-center",
        "rounded-lg has-data-[circle=true]:rounded-full",
        "p-1 hover:bg-zinc-800/5 dark:hover:bg-white/15",
        className
      )}
      {...props}
    >
      <div className="shrink-0">
        {React.isValidElement(avatar) ? avatar : <Avatar src={avatar} size="sm" circle={circle} name={name} initials={initials} {...avatarProps} />}
      </div>
      {name && <span className="mx-2 truncate text-sm font-medium text-zinc-500 group-hover:text-zinc-800 dark:text-white/80 dark:group-hover:text-white">{name}</span>}
      {trailing && (
        <div className="ms-auto flex size-8 shrink-0 items-center justify-center">
          <Icon name={trailing} variant={iconVariant} className={cn("text-zinc-400 group-hover:text-zinc-800 dark:text-white/80 dark:group-hover:text-white", iconVariant === "outline" && "size-4")} />
        </div>
      )}
    </button>
  )
}

export { Avatar, Profile, initialsFor }
export type { AvatarProps, ProfileProps }
