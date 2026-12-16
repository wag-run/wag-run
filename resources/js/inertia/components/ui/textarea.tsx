import * as React from "react"
import { WithField, useFieldControlProps, type WithFieldProps } from "@/components/ui/field"
import { cn } from "@/lib/utils"

type TextareaProps = Omit<React.ComponentProps<"textarea">, "rows"> &
  WithFieldProps & {
    /** Rows of text; "auto" grows with the content. Flux's default is 4. */
    rows?: number | "auto"
    resize?: "none" | "both" | "horizontal" | "vertical"
    invalid?: boolean
  }

/**
 * wag.run: flux:textarea, ported class for class. Give it label /
 * description / error and it wraps itself in a Field.
 */
function Textarea({ label, description, descriptionTrailing, error, badge, fieldClassName, rows = 4, resize = "vertical", invalid, className, ...props }: TextareaProps) {
  return (
    <WithField label={label} description={description} descriptionTrailing={descriptionTrailing} error={error} badge={badge} fieldClassName={fieldClassName}>
      <TextareaControl rows={rows} resize={resize} invalid={invalid ?? (error ? true : undefined)} className={className} {...props} />
    </WithField>
  )
}

function TextareaControl({ rows, resize, invalid, className, ...props }: Omit<TextareaProps, keyof WithFieldProps>) {
  const controlProps = useFieldControlProps({ id: props.id, "aria-invalid": props["aria-invalid"], "aria-describedby": props["aria-describedby"], invalid })

  return (
    <textarea
      data-slot="control"
      rows={rows === "auto" ? undefined : rows}
      className={cn(
        "block w-full p-3",
        "rounded-lg border shadow-xs disabled:shadow-none",
        "bg-white dark:bg-white/10 dark:disabled:bg-white/[7%]",
        { none: "resize-none", both: "resize", horizontal: "resize-x", vertical: "resize-y" }[resize ?? "vertical"],
        rows === "auto" && "field-sizing-content",
        "text-base text-zinc-700 placeholder-zinc-400 disabled:text-zinc-500 disabled:placeholder-zinc-400/70 sm:text-sm dark:text-zinc-300 dark:placeholder-zinc-400 dark:disabled:text-zinc-400 dark:disabled:placeholder-zinc-500",
        "border-zinc-200 border-b-zinc-300/80 dark:border-white/10",
        "data-invalid:border-red-500 data-invalid:shadow-none dark:data-invalid:border-red-500",
        // textarea:focus[data-flux-control] in app.css...
        "focus:ring-2 focus:ring-accent focus:ring-offset-2 focus:ring-offset-accent-foreground focus:outline-hidden",
        className
      )}
      {...props}
      {...controlProps}
    />
  )
}

export { Textarea }
export type { TextareaProps }
