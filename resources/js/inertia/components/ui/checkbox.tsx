import * as React from "react"
import { Checkbox as CheckboxPrimitive } from "@base-ui/react/checkbox"
import { CheckboxGroup as CheckboxGroupPrimitive } from "@base-ui/react/checkbox-group"
import { Icon } from "@/components/icon"
import { WithField, WithInlineField, useFieldControlProps, type WithFieldProps } from "@/components/ui/field"
import { cn } from "@/lib/utils"

type CheckboxProps = CheckboxPrimitive.Root.Props & {
  label?: React.ReactNode
  description?: React.ReactNode
  error?: React.ReactNode
  fieldClassName?: string
}

/**
 * wag.run: flux:checkbox (default variant), ported class for class onto
 * Base UI's Checkbox. With a label or description it sits in an inline
 * Field: the box, then the label, with the description under the label.
 */
function Checkbox({ label, description, error, fieldClassName, ...props }: CheckboxProps) {
  return (
    <WithInlineField label={label} description={description} error={error} fieldClassName={fieldClassName}>
      <CheckboxControl {...props} />
    </WithInlineField>
  )
}

function CheckboxControl({ className, id, ...props }: CheckboxPrimitive.Root.Props) {
  const controlProps = useFieldControlProps({ id })

  return (
    <CheckboxPrimitive.Root
      data-slot="control"
      id={controlProps.id}
      aria-describedby={controlProps["aria-describedby"]}
      className={cn("group/checkbox mt-px flex size-[1.125rem] rounded-[.3rem] outline-offset-2", className)}
      {...props}
    >
      <div
        data-slot="checkbox-indicator"
        className={cn(
          "flex size-[1.125rem] shrink-0 items-center justify-center rounded-[.3rem]",
          "text-sm text-zinc-700 dark:text-zinc-800",
          "shadow-xs group-data-disabled/checkbox:opacity-75 group-data-checked/checkbox:group-data-disabled/checkbox:opacity-50 group-data-disabled/checkbox:shadow-none group-data-checked/checkbox:shadow-none group-data-indeterminate/checkbox:shadow-none",
          "border border-zinc-300 dark:border-white/10",
          "group-data-disabled/checkbox:border-zinc-200 dark:group-data-disabled/checkbox:border-white/5",
          "group-data-checked/checkbox:border-transparent group-data-indeterminate/checkbox:border-transparent",
          "[print-color-adjust:exact]",
          // wag.run: the switch's specks of dirt, under the check
          "wag-speckle relative",
          "bg-white dark:bg-white/10",
          "group-data-checked/checkbox:bg-[var(--color-accent)] group-data-indeterminate/checkbox:bg-[var(--color-accent)]"
        )}
      >
        <Icon name="check" variant="micro" className="relative hidden text-[var(--color-accent-foreground)] [[data-checked]:not([data-indeterminate])>*>&]:block" />
        <Icon name="minus" variant="micro" className="relative hidden text-[var(--color-accent-foreground)] group-data-indeterminate/checkbox:block" />
      </div>
    </CheckboxPrimitive.Root>
  )
}

type CheckboxGroupProps = CheckboxGroupPrimitive.Props & Omit<WithFieldProps, "badge">

/** flux:checkbox.group: checkboxes sharing one value (an array of their values). */
function CheckboxGroup({ label, description, descriptionTrailing, error, fieldClassName, className, ...props }: CheckboxGroupProps) {
  return (
    <WithField label={label} description={description} descriptionTrailing={descriptionTrailing} error={error} fieldClassName={fieldClassName}>
      <CheckboxGroupPrimitive
        data-slot="control"
        data-group=""
        className={cn("block *:data-[slot=field]:mb-3 [&>[data-slot=field]:has(>[data-slot=description])]:mb-4 [&>[data-slot=field]:last-child]:mb-0!", className)}
        {...props}
      />
    </WithField>
  )
}

export { Checkbox, CheckboxGroup }
export type { CheckboxProps, CheckboxGroupProps }
