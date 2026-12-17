import * as React from "react"
import { Icon } from "@/components/icon"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:field, flux:label, flux:description, flux:error,
 * flux:fieldset and flux:legend, ported class for class.
 *
 * Flux marks its parts with data-flux-* attributes and spaces them with
 * selectors on those; these use data-slot="field" / "label" /
 * "description" / "error" / "control" the same way. The app's own
 * overrides in resources/css/app.css ([data-flux-field] is a grid with
 * gap-2, and [data-flux-label] has no bottom margin and tight leading) are
 * unlayered, so they beat Flux's utilities; they're baked into the classes
 * below instead of being mirrored as CSS.
 *
 * A Field gives its control, label, description and error matching ids, so
 * <Label> points at the control and the control is described by the rest.
 * Input, Select, Textarea, Checkbox, Switch, RadioGroup and Otp take
 * label / description / error props and build the Field for you, as Flux's
 * components do.
 */

type FieldContextValue = {
  controlId: string
  descriptionId: string
  errorId: string
  invalid: boolean
  hasDescription: boolean
  setHasDescription: (has: boolean) => void
}

const FieldContext = React.createContext<FieldContextValue | null>(null)

/** The ids and state of the Field around a control, if there is one. */
function useField(): FieldContextValue | null {
  return React.useContext(FieldContext)
}

/**
 * Props a control spreads onto its element so it's labelled and described by
 * the Field it sits in. Explicit props (id, aria-invalid) win.
 */
function useFieldControlProps(props: { id?: string; "aria-invalid"?: React.AriaAttributes["aria-invalid"]; "aria-describedby"?: string; invalid?: boolean } = {}) {
  const field = useField()
  const invalid = props.invalid ?? (props["aria-invalid"] === true || props["aria-invalid"] === "true" || (field?.invalid ?? false))
  const describedBy = [props["aria-describedby"], field?.hasDescription ? field.descriptionId : undefined, field?.invalid ? field.errorId : undefined].filter(Boolean).join(" ")

  return {
    id: props.id ?? field?.controlId,
    "aria-invalid": invalid || undefined,
    "aria-describedby": describedBy || undefined,
    "data-invalid": invalid ? "" : undefined,
  }
}

const fieldVariants = {
  block: [
    // [data-flux-field] { @apply grid gap-2 } in app.css...
    "grid gap-2",
    "[&>[data-slot=label]+[data-slot=description]]:mt-0",
    "[&>[data-slot=label]+[data-slot=description]]:mb-3",
    "[&>[data-slot=description]:first-child:has(+*)]:mb-3",
    "[&>*:not([data-slot=label])+[data-slot=description]]:mt-3",
  ].join(" "),
  inline: [
    // Flux's gap-x-3 gap-y-1.5 loses to app.css's gap-2...
    "grid gap-2",
    "has-[[data-slot=label]~[data-slot=control]]:grid-cols-[1fr_auto]",
    "has-[[data-slot=control]~[data-slot=label]]:grid-cols-[auto_1fr]",
    "[&>[data-slot=control]~[data-slot=description]]:row-start-2 [&>[data-slot=control]~[data-slot=description]]:col-start-2",
    "[&>[data-slot=control]~[data-slot=error]]:col-span-2 [&>[data-slot=control]~[data-slot=error]]:mt-1",
    "[&>[data-slot=label]~[data-slot=control]]:row-start-1 [&>[data-slot=label]~[data-slot=control]]:col-start-2",
  ].join(" "),
  bare: "[:where(&)]:block",
}

type FieldProps = React.ComponentProps<"div"> & {
  /** block (label above the control), inline (beside it, as checkboxes and switches) or bare. */
  variant?: "block" | "inline" | "bare"
  /** Marks the control invalid and points it at the error. */
  invalid?: boolean
}

/** flux:field */
function Field({ variant = "block", invalid, className, children, ...props }: FieldProps) {
  const id = React.useId()
  const [hasDescription, setHasDescription] = React.useState(false)
  const dataInvalid = (props as Record<string, unknown>)["data-invalid"]
  const isInvalid = invalid ?? (dataInvalid === true || dataInvalid === "true" || dataInvalid === "")

  const context = React.useMemo<FieldContextValue>(
    () => ({
      controlId: `${id}-control`,
      descriptionId: `${id}-description`,
      errorId: `${id}-error`,
      invalid: isInvalid,
      hasDescription,
      setHasDescription,
    }),
    [id, isInvalid, hasDescription]
  )

  return (
    <FieldContext.Provider value={context}>
      <div
        data-slot="field"
        className={cn(
          "min-w-0",
          "[&:not(:has([data-slot=field])):has([data-slot=control]:disabled,[data-slot=control][data-disabled])>[data-slot=label]]:opacity-50",
          "[&:has(>[data-slot=control][data-group][data-disabled])>[data-slot=label]]:opacity-50",
          fieldVariants[variant],
          className
        )}
        {...props}
      >
        {children}
      </div>
    </FieldContext.Provider>
  )
}

type LabelProps = React.ComponentProps<"label"> & {
  /** A small grey tag after the label, such as "Optional". */
  badge?: React.ReactNode
  aside?: React.ReactNode
  /** Content pushed to the far end of the label's row. */
  trailing?: React.ReactNode
  srOnly?: boolean
}

/** flux:label */
function Label({ badge, aside, trailing, srOnly = false, className, children, htmlFor, ...props }: LabelProps) {
  const field = useField()

  return (
    <label
      data-slot="label"
      htmlFor={htmlFor ?? field?.controlId}
      className={cn(
        "inline-flex cursor-default items-center text-sm font-medium",
        // [data-flux-label] { @apply !mb-0 !leading-tight } in app.css...
        "mb-0! leading-tight!",
        srOnly && "sr-only",
        "[:where(&)]:text-zinc-800 [:where(&)]:dark:text-white",
        "[&:has([data-slot=label-trailing])]:flex",
        className
      )}
      {...props}
    >
      {children}
      {typeof badge === "string" ? (
        <span className="-my-1 ms-1.5 rounded-[4px] bg-zinc-800/5 px-1.5 py-1 text-xs text-zinc-800/70 dark:bg-white/10 dark:text-zinc-300" aria-hidden="true">
          {badge}
        </span>
      ) : badge ? (
        <span className="ms-1.5" aria-hidden="true">
          {badge}
        </span>
      ) : null}
      {aside && (
        <span className="-my-1 ms-1.5 rounded-[4px] bg-zinc-800/5 px-1.5 py-1 text-xs text-zinc-800/70 dark:bg-white/10 dark:text-zinc-300" aria-hidden="true">
          {aside}
        </span>
      )}
      {trailing && (
        <div className="ml-auto" data-slot="label-trailing">
          {trailing}
        </div>
      )}
    </label>
  )
}

/** flux:description */
function Description({ srOnly = false, className, id, ...props }: React.ComponentProps<"div"> & { srOnly?: boolean }) {
  const field = useField()
  const setHasDescription = field?.setHasDescription

  React.useEffect(() => {
    if (! setHasDescription) {
      return
    }

    setHasDescription(true)

    return () => setHasDescription(false)
  }, [setHasDescription])

  return <div data-slot="description" id={id ?? field?.descriptionId} className={cn("block text-sm text-zinc-500 dark:text-white/60", srOnly && "sr-only", className)} {...props} />
}

type FieldErrorProps = React.ComponentProps<"div"> & {
  /** The message; children work too. Nothing shows without one. */
  message?: React.ReactNode
  /** The Flux icon before the message; null for none. */
  icon?: string | null
}

/** flux:error: a validation message under a control, hidden while there's none. */
function FieldError({ message, icon = "exclamation-triangle", className, children, id, ...props }: FieldErrorProps) {
  const field = useField()
  const content = message ?? children
  const hasContent = content !== undefined && content !== null && content !== false && content !== ""

  return (
    <div
      role="alert"
      aria-live="polite"
      aria-atomic="true"
      data-slot="error"
      id={id ?? field?.errorId}
      className={cn("mt-3 text-sm font-medium text-red-500 dark:text-red-400", ! hasContent && "hidden", className)}
      {...props}
    >
      {hasContent && (
        <>
          {icon && <Icon name={icon} variant="mini" className="inline" />} {content}
        </>
      )}
    </div>
  )
}

type FieldsetProps = React.ComponentProps<"fieldset"> & {
  legend?: React.ReactNode
  description?: React.ReactNode
}

/** flux:fieldset */
function Fieldset({ legend, description, className, children, ...props }: FieldsetProps) {
  return (
    <fieldset
      data-slot="fieldset"
      className={cn(
        "min-w-0",
        "[&[disabled]_[data-slot=label]]:opacity-50 [&[disabled]_[data-slot=legend]]:opacity-50",
        "*:data-[slot=field]:mb-3",
        "[&>[data-slot=field]:has(>[data-slot=description])]:mb-4",
        "[&>[data-slot=field]:last-child]:mb-0!",
        "[&>[data-slot=legend]]:mb-4",
        "[&>[data-slot=legend]:has(+[data-slot=description])]:mb-2",
        "[&>[data-slot=legend]+[data-slot=description]]:mb-4",
        className
      )}
      {...props}
    >
      {legend && <Legend>{legend}</Legend>}
      {description && <Description>{description}</Description>}
      {children}
    </fieldset>
  )
}

/** flux:legend */
function Legend({ className, ...props }: React.ComponentProps<"legend">) {
  return <legend data-slot="legend" className={cn("block text-base font-medium text-zinc-800 dark:text-white", className)} {...props} />
}

type WithFieldProps = {
  label?: React.ReactNode
  description?: React.ReactNode
  /** Shown under the description instead of above the control. */
  descriptionTrailing?: React.ReactNode
  /** A validation message; marks the control invalid. */
  error?: React.ReactNode
  /** Label badge, e.g. "Optional". */
  badge?: React.ReactNode
  /** Classes for the Field wrapper. */
  fieldClassName?: string
}

/**
 * flux:with-field: wraps a control in a Field with its label, description
 * and error when any of them is given; otherwise renders the control alone.
 */
function WithField({ label, description, descriptionTrailing, error, badge, fieldClassName, children }: WithFieldProps & { children: React.ReactNode }) {
  if (label === undefined && description === undefined && descriptionTrailing === undefined) {
    return error ? (
      <Field invalid className={fieldClassName}>
        {children}
        <FieldError message={error} />
      </Field>
    ) : (
      children
    )
  }

  return (
    <Field invalid={!! error} className={fieldClassName}>
      {label !== undefined && <Label badge={badge}>{label}</Label>}
      {description !== undefined && <Description>{description}</Description>}
      {children}
      <FieldError message={error} />
      {descriptionTrailing !== undefined && <Description>{descriptionTrailing}</Description>}
    </Field>
  )
}

/**
 * flux:with-inline-field (checkbox, radio) and its reversed form (switch):
 * the control beside its label, the description under the label.
 */
function WithInlineField({ label, description, error, reversed = false, fieldClassName, children }: Omit<WithFieldProps, "descriptionTrailing" | "badge"> & { reversed?: boolean; children: React.ReactNode }) {
  if (! label && ! description) {
    return children
  }

  return (
    <Field variant="inline" invalid={!! error} className={fieldClassName}>
      {! reversed && children}
      {label && <Label>{label}</Label>}
      {description && <Description>{description}</Description>}
      {reversed && children}
      <FieldError message={error} />
    </Field>
  )
}

/** Kept from shadcn's field for existing pages: FieldLabel is Label, FieldDescription is Description. */
const FieldLabel = Label
const FieldDescription = Description

export {
  Field,
  Label,
  FieldLabel,
  Description,
  FieldDescription,
  FieldError,
  Fieldset,
  Legend,
  WithField,
  WithInlineField,
  useField,
  useFieldControlProps,
}
export type { FieldProps, LabelProps, WithFieldProps }
