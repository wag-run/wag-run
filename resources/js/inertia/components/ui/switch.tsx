import * as React from "react"
import { Switch as SwitchPrimitive } from "@base-ui/react/switch"
import { WithInlineField, useFieldControlProps } from "@/components/ui/field"
import { cn } from "@/lib/utils"

type SwitchProps = SwitchPrimitive.Root.Props & {
  label?: React.ReactNode
  description?: React.ReactNode
  error?: React.ReactNode
  /** Where the switch sits beside its label: right (Flux's default) or left. */
  align?: "right" | "left"
  fieldClassName?: string
}

/**
 * wag.run: flux:switch, ported class for class onto Base UI's Switch. With
 * a label it sits in an inline Field, the label first and the switch at the
 * end of the row (align="left" puts it first).
 */
function Switch({ label, description, error, align = "right", fieldClassName, className, id, ...props }: SwitchProps) {
  return (
    <WithInlineField label={label} description={description} error={error} reversed={align === "right"} fieldClassName={fieldClassName}>
      <SwitchControl className={className} id={id} {...props} />
    </WithInlineField>
  )
}

function SwitchControl({ className, id, ...props }: SwitchPrimitive.Root.Props) {
  const controlProps = useFieldControlProps({ id })

  return (
    <SwitchPrimitive.Root
      data-slot="control"
      id={controlProps.id}
      aria-describedby={controlProps["aria-describedby"]}
      className={cn(
        "group/switch relative inline-flex h-5 w-8 min-w-8 items-center outline-offset-2",
        "rounded-full",
        "transition",
        "bg-zinc-800/15 data-disabled:opacity-50 dark:border dark:border-white/20 dark:bg-transparent dark:data-disabled:border-white/10",
        "[print-color-adjust:exact]",
        // wag.run: specks of dirt on the track, for a little character
        "wag-speckle",
        "data-checked:border-0 data-checked:bg-(--color-accent)",
        className
      )}
      {...props}
    >
      <SwitchPrimitive.Thumb
        className={cn(
          "size-3.5 rounded-full bg-white transition",
          "translate-x-[0.1875rem] rtl:-translate-x-[0.1875rem] dark:translate-x-[0.125rem] dark:rtl:-translate-x-[0.125rem]",
          "group-data-checked/switch:translate-x-[0.9375rem] rtl:group-data-checked/switch:-translate-x-[0.9375rem]",
          "dark:group-data-checked/switch:translate-x-[0.9375rem] dark:rtl:group-data-checked/switch:-translate-x-[0.9375rem]",
          "group-data-checked/switch:bg-(--color-accent-foreground)"
        )}
      />
    </SwitchPrimitive.Root>
  )
}

export { Switch }
export type { SwitchProps }
