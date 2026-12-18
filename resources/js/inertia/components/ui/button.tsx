import * as React from "react"
import { Button as ButtonPrimitive } from "@base-ui/react/button"
import { Icon, LoadingIcon, type IconVariant } from "@/components/icon"
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:button, ported class for class from Flux's Blade component,
 * so buttons keep the look they had before the move to React.
 *
 * Variants (Flux's name in brackets where it differs): default (primary) for
 * the main action, outline, filled (also "secondary"), ghost, subtle,
 * destructive (danger) and link. Sizes: default (base, h-10), sm (h-8) and
 * xs (h-6); icon, icon-sm and icon-xs are the square versions of those.
 *
 * Like Flux, an icon-only button is square, icons are micro (16px) beside
 * text and mini (20px) on their own, and xs buttons always use micro icons.
 */

type ButtonVariant = "default" | "primary" | "outline" | "filled" | "secondary" | "ghost" | "subtle" | "destructive" | "danger" | "link"
type ButtonSize = "default" | "base" | "sm" | "xs" | "icon" | "icon-sm" | "icon-xs"
type FluxSize = "base" | "sm" | "xs"
type Side = "top" | "right" | "bottom" | "left"

type ButtonOptions = {
  variant?: ButtonVariant | null
  size?: ButtonSize | null
  /** Square (icon-only) sizing. Defaults to true when there are no children. */
  square?: boolean
  /** Pull the button into its surroundings by its padding: true for every side, or e.g. "left right". */
  inset?: boolean | string
  hasIconLeading?: boolean
  hasIconTrailing?: boolean
  align?: "start" | "center" | "end"
  className?: string
}

const fluxSizes: Record<ButtonSize, FluxSize> = {
  default: "base",
  base: "base",
  sm: "sm",
  xs: "xs",
  icon: "base",
  "icon-sm": "sm",
  "icon-xs": "xs",
}

/** Flux::applyInset: negative margins on the named sides. */
function applyInset(inset: boolean | string | undefined, classes: Record<Side, string>): string {
  if (! inset) {
    return ""
  }

  const sides = inset === true ? ["top", "right", "bottom", "left"] : inset.split(" ")

  return (sides as Side[]).filter((side) => side in classes).map((side) => classes[side]).join(" ")
}

const variantClasses: Record<Exclude<ButtonVariant, "primary" | "secondary" | "danger">, string> = {
  default:
    "bg-[var(--color-accent)] hover:bg-[color-mix(in_oklab,_var(--color-accent),_transparent_10%)] text-[var(--color-accent-foreground)] border border-black/10 dark:border-0 shadow-[inset_0px_1px_--theme(--color-white/.2)] [[data-slot=button-group]_&]:border-e-0 [:is([data-slot=button-group]>&:last-child,_[data-slot=button-group]_:last-child>&)]:border-e-[1px] dark:[:is([data-slot=button-group]>&:last-child,_[data-slot=button-group]_:last-child>&)]:border-e-0 [:is([data-slot=button-group]>&:not(:first-child),_[data-slot=button-group]_:not(:first-child)>&)]:border-s-[1px]! [:is([data-slot=button-group]>&:not(:first-child),_[data-slot=button-group]_:not(:first-child)>&)]:border-s-[color-mix(in_srgb,var(--color-accent-foreground),transparent_85%)]",
  filled:
    "bg-zinc-800/5 hover:bg-zinc-800/10 dark:bg-white/10 dark:hover:bg-white/20 text-zinc-800 dark:text-white [[data-slot=button-group]_&]:border-e [:is([data-slot=button-group]>&:last-child,_[data-slot=button-group]_:last-child>&)]:border-e-0 [[data-slot=button-group]_&]:border-zinc-200/80 dark:[[data-slot=button-group]_&]:border-zinc-900/50",
  outline:
    "bg-white hover:bg-zinc-50 dark:bg-zinc-700 dark:hover:bg-zinc-600/75 text-zinc-800 dark:text-white border border-zinc-200 hover:border-zinc-200 disabled:border-zinc-200 border-b-zinc-300/80 dark:border-zinc-600 dark:hover:border-zinc-600 dark:disabled:border-zinc-600 [[data-slot=button-group]_&]:border-s-0 [:is([data-slot=button-group]>&:first-child,_[data-slot=button-group]_:first-child>&)]:border-s-[1px]",
  destructive:
    "bg-red-500 hover:bg-red-600 dark:bg-red-600 dark:hover:bg-red-500 text-white shadow-[inset_0px_1px_var(--color-red-500),inset_0px_2px_--theme(--color-white/.15)] dark:shadow-none [[data-slot=button-group]_&]:border-e [:is([data-slot=button-group]>&:last-child,_[data-slot=button-group]_:last-child>&)]:border-e-0 [[data-slot=button-group]_&]:border-red-600 dark:[[data-slot=button-group]_&]:border-red-900/25",
  ghost:
    "bg-transparent hover:bg-zinc-800/5 dark:hover:bg-white/15 text-zinc-800 dark:text-white",
  subtle:
    "bg-transparent hover:bg-zinc-800/5 dark:hover:bg-white/15 text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-white",
  link: "text-[var(--color-accent-content)] underline-offset-4 hover:underline",
}

function canonicalVariant(variant: ButtonVariant): keyof typeof variantClasses {
  return variant === "primary" ? "default" : variant === "secondary" ? "filled" : variant === "danger" ? "destructive" : variant
}

/** The classes for a button, as flux:button builds them. */
function buttonVariants({
  variant = "default",
  size = "default",
  square,
  inset,
  hasIconLeading = false,
  hasIconTrailing = false,
  align = "center",
  className,
}: ButtonOptions = {}): string {
  const fluxSize = fluxSizes[size ?? "default"]
  const isSquare = square ?? (size === "icon" || size === "icon-sm" || size === "icon-xs")
  const canonical = canonicalVariant(variant ?? "default")

  const sizeClasses = {
    base: "h-10 text-sm rounded-lg gap-2 " + (isSquare ? "w-10" : `${hasIconLeading ? "ps-3" : "ps-4"} ${hasIconTrailing ? "pe-3" : "pe-4"}`),
    sm: "h-8 text-sm rounded-md gap-2 " + (isSquare ? "w-8" : `${hasIconLeading ? "ps-2" : "ps-3"} ${hasIconTrailing ? "pe-2" : "pe-3"}`),
    xs: "h-6 text-xs rounded-md gap-1 " + (isSquare ? "w-6" : `${hasIconLeading ? "ps-1" : "ps-2"} ${hasIconTrailing ? "pe-1" : "pe-2"}`),
  }[fluxSize]

  const insetClasses = {
    base: isSquare
      ? applyInset(inset, { top: "-mt-2.5", right: "-me-2.5", bottom: "-mb-2.5", left: "-ms-2.5" })
      : applyInset(inset, { top: "-mt-2.5", right: hasIconTrailing ? "-me-3" : "-me-4", bottom: "-mb-3", left: hasIconLeading ? "-ms-3" : "-ms-4" }),
    sm: isSquare
      ? applyInset(inset, { top: "-mt-1.5", right: "-me-1.5", bottom: "-mb-1.5", left: "-ms-1.5" })
      : applyInset(inset, { top: "-mt-1.5", right: hasIconTrailing ? "-me-2" : "-me-3", bottom: "-mb-1.5", left: hasIconLeading ? "-ms-2" : "-ms-3" }),
    xs: isSquare
      ? applyInset(inset, { top: "-mt-1", right: "-me-1", bottom: "-mb-1", left: "-ms-1" })
      : applyInset(inset, { top: "-mt-1", right: hasIconTrailing ? "-me-1" : "-me-2", bottom: "-mb-1", left: hasIconLeading ? "-ms-1" : "-ms-2" }),
  }[fluxSize]

  const shadow = canonical === "outline" ? (fluxSize === "xs" ? "shadow-none" : "shadow-xs") : ""

  return cn(
    "group/button relative items-center font-medium justify-center whitespace-nowrap",
    "disabled:opacity-50 dark:disabled:opacity-50 disabled:cursor-default disabled:pointer-events-none disabled:shadow-none",
    { start: "justify-start", center: "justify-center", end: "justify-end" }[align],
    sizeClasses,
    "inline-flex",
    insetClasses,
    variantClasses[canonical],
    shadow,
    // Loading: hide the contents and show the spinner over them.
    "*:transition-opacity [&[data-loading]>:not([data-slot=button-loading])]:opacity-0 [&[data-loading]>[data-slot=button-loading]]:opacity-100 data-loading:pointer-events-none",
    "[&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4",
    className
  )
}

type ButtonProps = Omit<ButtonPrimitive.Props, "className"> & {
  className?: string
  variant?: ButtonVariant | null
  size?: ButtonSize | null
  /** A Flux icon name (or an element) before the label. */
  icon?: string | React.ReactElement
  /** A Flux icon name (or an element) after the label. */
  iconTrailing?: string | React.ReactElement
  /** The icons' variant; by default micro beside text and mini on its own (micro at xs). */
  iconVariant?: IconVariant
  /** Replace the contents with Flux's spinner and ignore clicks. */
  loading?: boolean
  square?: boolean
  inset?: boolean | string
  align?: "start" | "center" | "end"
  /** A keyboard hint after the label, in zinc-400. */
  kbd?: React.ReactNode
  /** Wrap the button in a tooltip with this text, as flux:button's tooltip attribute. */
  tooltip?: React.ReactNode
  tooltipPosition?: "top" | "right" | "bottom" | "left"
}

function Button({
  className,
  variant = "default",
  size = "default",
  icon,
  iconTrailing,
  iconVariant,
  loading = false,
  square,
  inset,
  align,
  kbd,
  tooltip,
  tooltipPosition = "top",
  children,
  ...props
}: ButtonProps) {
  const fluxSize = fluxSizes[size ?? "default"]
  const hasChildren = React.Children.count(children) > 0
  const isSquare = square ?? (size === "icon" || size === "icon-sm" || size === "icon-xs" || (! hasChildren && ! (icon && iconTrailing)))
  const resolvedIconVariant: IconVariant = iconVariant ?? (fluxSize === "xs" ? "micro" : isSquare ? "mini" : "micro")
  const outlineIconSize = resolvedIconVariant === "outline" ? (isSquare && fluxSize !== "xs" ? "size-5" : "size-4") : undefined

  const renderIcon = (value: string | React.ReactElement | undefined, extra?: string) =>
    typeof value === "string" && value !== "" ? <Icon name={value} variant={resolvedIconVariant} className={cn(outlineIconSize, extra)} /> : value

  const button = (
    <ButtonPrimitive
      data-slot="button"
      data-group-target={canonicalVariant(variant ?? "default") === "ghost" || canonicalVariant(variant ?? "default") === "subtle" ? undefined : ""}
      data-square={isSquare ? "" : undefined}
      data-loading={loading ? "" : undefined}
      aria-busy={loading || undefined}
      className={buttonVariants({
        variant,
        size,
        square: isSquare,
        inset,
        align,
        hasIconLeading: !! icon,
        hasIconTrailing: !! iconTrailing,
        className,
      })}
      {...props}
    >
      {loading && (
        <div className="absolute inset-0 flex items-center justify-center opacity-0" data-slot="button-loading">
          <LoadingIcon variant={resolvedIconVariant} className={outlineIconSize} />
        </div>
      )}
      {renderIcon(icon)}
      {(loading || icon || iconTrailing) && hasChildren ? <span>{children}</span> : children}
      {kbd && <div className="text-xs text-zinc-400 dark:text-zinc-400">{kbd}</div>}
      {/* Flux means to pull a trailing icon in by -ms-1 but adds it to the wrong class list, so it never applies; neither does it here. */}
      {renderIcon(iconTrailing)}
    </ButtonPrimitive>
  )

  if (! tooltip) {
    return button
  }

  return (
    <Tooltip>
      <TooltipTrigger render={button} />
      <TooltipContent side={tooltipPosition}>{tooltip}</TooltipContent>
    </Tooltip>
  )
}

export { Button, buttonVariants }
export type { ButtonProps, ButtonVariant, ButtonSize }
