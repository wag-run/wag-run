import * as React from "react"
import { WithField, useFieldControlProps, type WithFieldProps } from "@/components/ui/field"
import { cn } from "@/lib/utils"

type SelectProps = Omit<React.ComponentProps<"select">, "size"> &
  WithFieldProps & {
    size?: "default" | "sm" | "xs"
    /** A first, disabled option shown in grey until something is picked. */
    placeholder?: string
    invalid?: boolean
  }

/**
 * wag.run: flux:select (its default variant, the only one the app uses): a
 * native <select> styled as a Flux input, with Flux's up-down chevrons (see
 * select[data-slot=select] in shadcn.css). Options are plain <option>s, or
 * SelectOption. Give it label / description / error and it wraps itself in
 * a Field.
 */
function Select({ label, description, descriptionTrailing, error, badge, fieldClassName, ...props }: SelectProps) {
  return (
    <WithField label={label} description={description} descriptionTrailing={descriptionTrailing} error={error} badge={badge} fieldClassName={fieldClassName}>
      <SelectControl invalid={props.invalid ?? (error ? true : undefined)} {...props} />
    </WithField>
  )
}

function SelectControl({ size = "default", placeholder, invalid, className, children, defaultValue, value, ...props }: Omit<SelectProps, keyof WithFieldProps>) {
  const controlProps = useFieldControlProps({ id: props.id, "aria-invalid": props["aria-invalid"], "aria-describedby": props["aria-describedby"], invalid })
  const isInvalid = !! controlProps["aria-invalid"]

  return (
    <select
      data-slot="control"
      data-select-native=""
      data-group-target=""
      value={value}
      defaultValue={placeholder && value === undefined && defaultValue === undefined ? "" : defaultValue}
      className={cn(
        "appearance-none",
        "[:where(&)]:w-full ps-3 pe-10 block",
        {
          default: "h-10 py-2 text-base sm:text-sm leading-[1.375rem] rounded-lg",
          sm: "h-8 py-1.5 text-sm leading-[1.125rem] rounded-md",
          xs: "h-6 text-xs leading-[1.125rem] rounded-md",
        }[size],
        "shadow-xs border",
        "bg-white dark:bg-white/10 dark:disabled:bg-white/[7%]",
        "text-zinc-700 dark:text-zinc-300 disabled:text-zinc-500 dark:disabled:text-zinc-400",
        "has-[option.placeholder:checked]:text-zinc-400 dark:has-[option.placeholder:checked]:text-zinc-400",
        "dark:[&_option]:bg-zinc-700 dark:[&_option]:text-white",
        "disabled:shadow-none",
        isInvalid ? "border border-red-500" : "border border-zinc-200 border-b-zinc-300/80 dark:border-white/10",
        // select:focus[data-flux-control] in app.css...
        "focus:outline-hidden focus:ring-2 focus:ring-accent focus:ring-offset-2 focus:ring-offset-accent-foreground",
        className
      )}
      {...props}
      {...controlProps}
    >
      {placeholder && (
        <option value="" disabled className="placeholder">
          {placeholder}
        </option>
      )}
      {children}
    </select>
  )
}

/** flux:select.option */
function SelectOption(props: React.ComponentProps<"option">) {
  return <option {...props} />
}

export { Select, SelectOption }
export type { SelectProps }
