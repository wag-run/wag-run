import * as React from "react"
import { Radio as RadioPrimitive } from "@base-ui/react/radio"
import { RadioGroup as RadioGroupPrimitive } from "@base-ui/react/radio-group"
import { Icon, type IconVariant } from "@/components/icon"
import { WithField, WithInlineField, useFieldControlProps, type WithFieldProps } from "@/components/ui/field"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:radio.group and flux:radio, ported class for class onto
 * Base UI's RadioGroup. The default variant is a list of round radios, each
 * beside its label and description; "segmented" is Flux's segmented
 * control (a grey track with the chosen option on white), with optional
 * icons, as on Preferences › Appearance.
 */

type RadioGroupVariant = "default" | "segmented"

const RadioGroupContext = React.createContext<{ variant: RadioGroupVariant; size?: "sm" }>({ variant: "default" })

type RadioGroupProps = RadioGroupPrimitive.Props &
  Omit<WithFieldProps, "badge"> & {
    variant?: RadioGroupVariant
    /** Segmented only: the h-8 size. */
    size?: "sm"
  }

function RadioGroup({ label, description, descriptionTrailing, error, fieldClassName, variant = "default", size, className, ...props }: RadioGroupProps) {
  return (
    <WithField label={label} description={description} descriptionTrailing={descriptionTrailing} error={error} fieldClassName={fieldClassName}>
      <RadioGroupContext.Provider value={{ variant, size }}>
        <RadioGroupPrimitive
          data-slot="control"
          data-group=""
          className={cn(
            variant === "segmented"
              ? ["block flex p-1", "rounded-lg bg-zinc-800/5 dark:bg-white/10", "wag-speckle wag-speckle-surface relative", size === "sm" ? "-my-px h-[calc(2rem+2px)] px-[3px] py-[3px]" : "h-10 p-1"]
              : "block *:data-[slot=field]:mb-3 [&>[data-slot=field]:has(>[data-slot=description])]:mb-4 [&>[data-slot=field]:last-child]:mb-0!",
            className
          )}
          {...props}
        />
      </RadioGroupContext.Provider>
    </WithField>
  )
}

type RadioProps = RadioPrimitive.Root.Props & {
  label?: React.ReactNode
  description?: React.ReactNode
  /** Segmented only: a Flux icon name (or element) before the label. */
  icon?: string | React.ReactElement
  iconVariant?: IconVariant
  fieldClassName?: string
}

function Radio({ label, description, icon, iconVariant = "mini", fieldClassName, className, children, id, ...props }: RadioProps) {
  const { variant, size } = React.useContext(RadioGroupContext)

  if (variant === "segmented") {
    return (
      <RadioPrimitive.Root
        data-slot="radio-segmented"
        className={cn(
          "group/radio flex flex-1 items-center justify-center gap-2 whitespace-nowrap",
          // wag.run: the specks of dirt, on the chosen segment as on the track
          "wag-speckle-segment relative",
          "rounded-md data-checked:shadow-xs",
          "text-sm font-medium text-zinc-600 hover:text-zinc-800 data-checked:text-zinc-800 dark:text-white/70 dark:hover:text-white dark:data-checked:text-white",
          "data-checked:bg-white dark:data-checked:bg-white/20",
          "data-disabled:pointer-events-none data-disabled:cursor-default data-disabled:opacity-50 dark:data-disabled:opacity-75",
          size === "sm" ? "px-3 text-sm" : "px-4",
          className
        )}
        {...props}
      >
        {typeof icon === "string" && icon !== "" ? (
          <Icon
            name={icon}
            variant={iconVariant}
            className={cn("text-zinc-500 group-data-checked/radio:text-zinc-800 dark:text-zinc-400 dark:group-data-checked/radio:text-white", iconVariant === "outline" && "size-5")}
          />
        ) : (
          icon
        )}
        {children ?? label}
      </RadioPrimitive.Root>
    )
  }

  return (
    <WithInlineField label={label} description={description} fieldClassName={fieldClassName}>
      <RadioControl className={className} id={id} {...props} />
    </WithInlineField>
  )
}

function RadioControl({ className, id, ...props }: RadioPrimitive.Root.Props) {
  const controlProps = useFieldControlProps({ id })

  return (
    <RadioPrimitive.Root
      data-slot="control"
      id={controlProps.id}
      aria-describedby={controlProps["aria-describedby"]}
      className={cn("group/radio mt-px flex size-[1.125rem] rounded-full outline-offset-2", className)}
      {...props}
    >
      <div
        data-slot="radio-indicator"
        className={cn(
          "size-[1.125rem] shrink-0 rounded-full",
          "text-sm text-zinc-700 dark:text-zinc-800",
          "shadow-xs group-data-disabled/radio:opacity-75 group-data-checked/radio:group-data-disabled/radio:opacity-50 group-data-disabled/radio:shadow-none group-data-checked/radio:shadow-none",
          "flex items-center justify-center",
          "border border-zinc-300 dark:border-white/10",
          "group-data-disabled/radio:border-zinc-200 dark:group-data-disabled/radio:border-white/5",
          "group-data-checked/radio:border-transparent",
          "[print-color-adjust:exact]",
          // wag.run: the switch's specks of dirt, under the dot
          "wag-speckle relative",
          "bg-white dark:bg-white/10",
          "group-data-checked/radio:bg-[var(--color-accent)]"
        )}
      >
        <div className="relative hidden size-2 rounded-full bg-[var(--color-accent-foreground)] group-data-checked/radio:block" />
      </div>
    </RadioPrimitive.Root>
  )
}

export { RadioGroup, Radio }
export type { RadioGroupProps, RadioProps }
