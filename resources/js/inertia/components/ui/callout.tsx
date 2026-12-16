import * as React from "react"
import { Icon, type IconVariant } from "@/components/icon"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:callout, ported class for class. Variants are Flux's:
 * success (green), danger (red), warning (yellow), secondary (zinc on grey)
 * and the default (zinc on white). `color` picks any other Flux colour.
 *
 *     <Callout icon="exclamation-triangle" variant="warning" heading="…">
 *         <CalloutText>…</CalloutText>
 *     </Callout>
 */
const colors = {
  blue: "[--callout-border:var(--color-blue-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-blue-400),transparent_50%)] [--callout-background:var(--color-blue-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-blue-400),transparent_90%)] [--callout-heading:var(--color-blue-600)] dark:[--callout-heading:var(--color-blue-200)] [--callout-text:var(--color-blue-600)] dark:[--callout-text:var(--color-blue-300)] [--callout-icon:var(--color-blue-500)] dark:[--callout-icon:var(--color-blue-400)]",
  sky: "[--callout-border:var(--color-sky-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-sky-400),transparent_50%)] [--callout-background:var(--color-sky-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-sky-400),transparent_90%)] [--callout-heading:var(--color-sky-600)] dark:[--callout-heading:var(--color-sky-200)] [--callout-text:var(--color-sky-600)] dark:[--callout-text:var(--color-sky-300)] [--callout-icon:var(--color-sky-500)] dark:[--callout-icon:var(--color-sky-400)]",
  red: "[--callout-border:var(--color-red-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-red-400),transparent_50%)] [--callout-background:var(--color-red-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-red-400),transparent_90%)] [--callout-heading:var(--color-red-700)] dark:[--callout-heading:var(--color-red-200)] [--callout-text:var(--color-red-700)] dark:[--callout-text:var(--color-red-300)] [--callout-icon:var(--color-red-400)] dark:[--callout-icon:var(--color-red-400)]",
  orange: "[--callout-border:var(--color-orange-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-orange-400),transparent_50%)] [--callout-background:var(--color-orange-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-orange-400),transparent_90%)] [--callout-heading:var(--color-orange-600)] dark:[--callout-heading:var(--color-orange-200)] [--callout-text:var(--color-orange-600)] dark:[--callout-text:var(--color-orange-300)] [--callout-icon:var(--color-orange-500)] dark:[--callout-icon:var(--color-orange-400)]",
  amber: "[--callout-border:var(--color-amber-400)] dark:[--callout-border:color-mix(in_oklab,var(--color-amber-400),transparent_50%)] [--callout-background:var(--color-amber-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-amber-400),transparent_90%)] [--callout-heading:var(--color-amber-600)] dark:[--callout-heading:var(--color-amber-200)] [--callout-text:var(--color-amber-600)] dark:[--callout-text:var(--color-amber-300)] [--callout-icon:var(--color-amber-500)] dark:[--callout-icon:var(--color-amber-400)]",
  yellow: "[--callout-border:var(--color-yellow-400)] dark:[--callout-border:color-mix(in_oklab,var(--color-yellow-400),transparent_50%)] [--callout-background:var(--color-yellow-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-yellow-400),transparent_90%)] [--callout-heading:var(--color-yellow-600)] dark:[--callout-heading:var(--color-yellow-200)] [--callout-text:var(--color-yellow-700)] dark:[--callout-text:var(--color-yellow-300)] [--callout-icon:var(--color-yellow-500)] dark:[--callout-icon:var(--color-yellow-400)]",
  lime: "[--callout-border:var(--color-lime-400)] dark:[--callout-border:color-mix(in_oklab,var(--color-lime-400),transparent_50%)] [--callout-background:var(--color-lime-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-lime-400),transparent_90%)] [--callout-heading:var(--color-lime-700)] dark:[--callout-heading:var(--color-lime-200)] [--callout-text:var(--color-lime-600)] dark:[--callout-text:var(--color-lime-300)] [--callout-icon:var(--color-lime-500)] dark:[--callout-icon:var(--color-lime-400)]",
  green: "[--callout-border:var(--color-green-300)] dark:[--callout-border:color-mix(in_oklab,var(--color-green-400),transparent_50%)] [--callout-background:var(--color-green-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-green-400),transparent_90%)] [--callout-heading:var(--color-green-600)] dark:[--callout-heading:var(--color-green-200)] [--callout-text:var(--color-green-600)] dark:[--callout-text:var(--color-green-300)] [--callout-icon:var(--color-green-500)] dark:[--callout-icon:var(--color-green-400)]",
  emerald: "[--callout-border:var(--color-emerald-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-emerald-400),transparent_50%)] [--callout-background:var(--color-emerald-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-emerald-400),transparent_90%)] [--callout-heading:var(--color-emerald-600)] dark:[--callout-heading:var(--color-emerald-200)] [--callout-text:var(--color-emerald-600)] dark:[--callout-text:var(--color-emerald-300)] [--callout-icon:var(--color-emerald-500)] dark:[--callout-icon:var(--color-emerald-400)]",
  teal: "[--callout-border:var(--color-teal-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-teal-400),transparent_50%)] [--callout-background:var(--color-teal-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-teal-400),transparent_90%)] [--callout-heading:var(--color-teal-600)] dark:[--callout-heading:var(--color-teal-200)] [--callout-text:var(--color-teal-600)] dark:[--callout-text:var(--color-teal-300)] [--callout-icon:var(--color-teal-500)] dark:[--callout-icon:var(--color-teal-400)]",
  cyan: "[--callout-border:var(--color-cyan-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-cyan-400),transparent_50%)] [--callout-background:var(--color-cyan-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-cyan-400),transparent_90%)] [--callout-heading:var(--color-cyan-600)] dark:[--callout-heading:var(--color-cyan-200)] [--callout-text:var(--color-cyan-600)] dark:[--callout-text:var(--color-cyan-300)] [--callout-icon:var(--color-cyan-500)] dark:[--callout-icon:var(--color-cyan-400)]",
  indigo: "[--callout-border:var(--color-indigo-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-indigo-400),transparent_50%)] [--callout-background:var(--color-indigo-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-indigo-400),transparent_90%)] [--callout-heading:var(--color-indigo-600)] dark:[--callout-heading:var(--color-indigo-200)] [--callout-text:var(--color-indigo-600)] dark:[--callout-text:var(--color-indigo-300)] [--callout-icon:var(--color-indigo-500)] dark:[--callout-icon:var(--color-indigo-400)]",
  violet: "[--callout-border:var(--color-violet-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-violet-400),transparent_50%)] [--callout-background:var(--color-violet-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-violet-400),transparent_90%)] [--callout-heading:var(--color-violet-600)] dark:[--callout-heading:var(--color-violet-200)] [--callout-text:var(--color-violet-600)] dark:[--callout-text:var(--color-violet-300)] [--callout-icon:var(--color-violet-500)] dark:[--callout-icon:var(--color-violet-400)]",
  purple: "[--callout-border:var(--color-purple-300)] dark:[--callout-border:color-mix(in_oklab,var(--color-purple-400),transparent_50%)] [--callout-background:var(--color-purple-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-purple-400),transparent_90%)] [--callout-heading:var(--color-purple-800)] dark:[--callout-heading:var(--color-purple-200)] [--callout-text:var(--color-purple-700)] dark:[--callout-text:var(--color-purple-300)] [--callout-icon:var(--color-purple-500)] dark:[--callout-icon:var(--color-purple-400)]",
  fuchsia: "[--callout-border:var(--color-fuchsia-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-fuchsia-400),transparent_50%)] [--callout-background:var(--color-fuchsia-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-fuchsia-400),transparent_90%)] [--callout-heading:var(--color-fuchsia-600)] dark:[--callout-heading:var(--color-fuchsia-200)] [--callout-text:var(--color-fuchsia-600)] dark:[--callout-text:var(--color-fuchsia-300)] [--callout-icon:var(--color-fuchsia-500)] dark:[--callout-icon:var(--color-fuchsia-400)]",
  pink: "[--callout-border:var(--color-pink-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-pink-400),transparent_50%)] [--callout-background:var(--color-pink-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-pink-400),transparent_90%)] [--callout-heading:var(--color-pink-600)] dark:[--callout-heading:var(--color-pink-200)] [--callout-text:var(--color-pink-600)] dark:[--callout-text:var(--color-pink-300)] [--callout-icon:var(--color-pink-500)] dark:[--callout-icon:var(--color-pink-400)]",
  rose: "[--callout-border:var(--color-rose-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-rose-400),transparent_50%)] [--callout-background:var(--color-rose-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-rose-400),transparent_90%)] [--callout-heading:var(--color-rose-600)] dark:[--callout-heading:var(--color-rose-200)] [--callout-text:var(--color-rose-600)] dark:[--callout-text:var(--color-rose-300)] [--callout-icon:var(--color-rose-500)] dark:[--callout-icon:var(--color-rose-400)]",
  zinc: "[--callout-border:var(--color-zinc-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-white),transparent_95%)] [--callout-background:var(--color-zinc-50)] dark:[--callout-background:color-mix(in_oklab,var(--color-zinc-400),transparent_90%)] [--callout-heading:var(--color-zinc-800)] dark:[--callout-heading:var(--color-zinc-200)] [--callout-text:var(--color-zinc-500)] dark:[--callout-text:var(--color-zinc-300)] [--callout-icon:var(--color-zinc-400)] dark:[--callout-icon:var(--color-zinc-400)]",
  default: "[--callout-border:var(--color-zinc-200)] dark:[--callout-border:color-mix(in_oklab,var(--color-white),transparent_95%)] [--callout-background:var(--color-white)] dark:[--callout-background:color-mix(in_oklab,var(--color-zinc-400),transparent_90%)] [--callout-heading:var(--color-zinc-800)] dark:[--callout-heading:var(--color-zinc-200)] [--callout-text:var(--color-zinc-500)] dark:[--callout-text:var(--color-zinc-300)] [--callout-icon:var(--color-zinc-400)] dark:[--callout-icon:var(--color-zinc-400)]",
}

type CalloutColor = Exclude<keyof typeof colors, "default">

const variantColors = { success: "green", danger: "red", warning: "yellow", secondary: "zinc" } as const

type CalloutProps = Omit<React.ComponentProps<"div">, "color"> & {
  variant?: keyof typeof variantColors | null
  color?: CalloutColor | null
  /** A Flux icon name (or element), shown at the start. */
  icon?: string | React.ReactElement
  iconVariant?: IconVariant
  heading?: React.ReactNode
  text?: React.ReactNode
  /** Buttons beside or under the text. */
  actions?: React.ReactNode
  /** Lay the actions out beside the text when there's room. */
  inline?: boolean
  /** Controls in the far corner, such as a close button. */
  controls?: React.ReactNode
}

function Callout({ className, variant, color, icon, iconVariant = "mini", heading, text, actions, inline = false, controls, children, ...props }: CalloutProps) {
  const resolved = variant ? variantColors[variant] : (color ?? "default")
  const iconWrapperClasses = "ps-2 py-2 pe-0 flex items-baseline"

  return (
    <div
      data-slot="callout"
      className={cn(
        "@container p-2 flex border rounded-xl",
        "border-(--callout-border) bg-(--callout-background) [&_[data-slot=heading]]:text-(--callout-heading) [&_[data-slot=text]]:text-(--callout-text)",
        colors[resolved],
        className
      )}
      {...props}
    >
      {typeof icon === "string" && icon !== "" ? (
        <div className={iconWrapperClasses}>
          <Icon name={icon} variant={iconVariant} className="inline-block size-5 text-[var(--callout-icon)] dark:text-[var(--callout-icon)]" />
        </div>
      ) : icon ? (
        <div className={iconWrapperClasses}>{icon}</div>
      ) : null}
      <div className={cn("ps-2 flex-1", inline && "@md:flex @md:[&>[data-slot=content]:has([data-slot=heading]):has([data-slot=text])+[data-slot=actions]]:p-2")}>
        <div className="flex-1 py-2 pe-3 @md:pe-4 flex flex-col justify-center gap-2" data-slot="content">
          {heading && <CalloutHeading>{heading}</CalloutHeading>}
          {text && <CalloutText>{text}</CalloutText>}
          {children}
        </div>
        {actions && (
          <div className={cn(inline ? "@max-md:py-2 @md:m-[-2px] @md:ps-4 @md:justify-end @md:flex-row-reverse" : "py-2", "self-start flex items-center gap-2")} data-slot="actions">
            {actions}
          </div>
        )}
      </div>
      {controls && <div className={inline ? "ps-2 m-[-2px]" : "ps-2"}>{controls}</div>}
    </div>
  )
}

/** flux:callout.heading */
function CalloutHeading({ className, icon, iconVariant = "mini", children, ...props }: React.ComponentProps<"div"> & { icon?: string; iconVariant?: IconVariant }) {
  return (
    <div className={cn("flex items-center gap-2 text-sm font-medium", className)} data-slot="heading" {...props}>
      {icon && <Icon name={icon} variant={iconVariant} className="inline-block size-5 text-[var(--callout-icon)] dark:text-[var(--callout-icon)]" />}
      {children}
    </div>
  )
}

/** flux:callout.text */
function CalloutText({ className, ...props }: React.ComponentProps<"div">) {
  return <div className={cn("text-sm", className)} data-slot="text" {...props} />
}

export { Callout, CalloutHeading, CalloutText }
export type { CalloutProps }
