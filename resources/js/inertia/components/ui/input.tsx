import * as React from "react"
import { Icon, LoadingIcon, type IconVariant } from "@/components/icon"
import { Button } from "@/components/ui/button"
import { WithField, useFieldControlProps, type WithFieldProps } from "@/components/ui/field"
import { useTrans } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/*
 * wag.run: flux:input, ported class for class: sizes default (h-10), sm (h-8)
 * and xs (h-6), outline and filled variants, a leading and a trailing icon,
 * a keyboard hint, and Flux's clearable, copyable and viewable buttons.
 * Give it label / description / error and it wraps itself in a Field, as
 * Flux does. className goes on the wrapper (as Flux's class does);
 * inputClassName goes on the <input>.
 *
 * type="file" renders Flux's file picker: a "Choose file" button and the
 * chosen file's name.
 */

type InputSize = "default" | "sm" | "xs"

type InputProps = Omit<React.ComponentProps<"input">, "size"> &
  WithFieldProps & {
    size?: InputSize
    variant?: "outline" | "filled"
    /** A Flux icon name (or element) inside the start of the input. */
    icon?: string | React.ReactElement
    /** A Flux icon name (or element) inside the end of the input. */
    iconTrailing?: string | React.ReactElement
    iconVariant?: IconVariant
    /** A button that empties the input; hidden while it's empty. */
    clearable?: boolean
    /** A button that copies the value to the clipboard. */
    copyable?: boolean
    /** For passwords: a button that shows and hides the value. */
    viewable?: boolean
    /** A keyboard hint inside the end of the input. */
    kbd?: React.ReactNode
    /** A spinner inside the end of the input. */
    loading?: boolean
    invalid?: boolean
    inputClassName?: string
  }

const trailingPadding = ["pe-3", "pe-10", "pe-16", "pe-23", "pe-30", "pe-37", "pe-44"]

/** The classes of the <input> itself, as flux:input builds them. */
function inputClasses({ size = "default", variant = "outline", hasLeadingIcon = false, trailingCount = 0 }: { size?: InputSize; variant?: "outline" | "filled"; hasLeadingIcon?: boolean; trailingCount?: number }): string {
  return cn(
    "w-full border block disabled:shadow-none dark:shadow-none",
    "appearance-none",
    {
      default: "text-base sm:text-sm rounded-lg py-2 h-10 leading-[1.375rem]",
      sm: "text-sm rounded-md py-1.5 h-8 leading-[1.125rem]",
      xs: "text-xs rounded-md py-1.5 h-6 leading-[1.125rem]",
    }[size],
    hasLeadingIcon ? "ps-10" : "ps-3",
    trailingPadding[trailingCount],
    variant === "outline"
      ? "bg-white dark:bg-white/10 dark:disabled:bg-white/[7%] text-zinc-700 disabled:text-zinc-500 placeholder-zinc-400 disabled:placeholder-zinc-400/70 dark:text-zinc-300 dark:disabled:text-zinc-400 dark:placeholder-zinc-400 dark:disabled:placeholder-zinc-500 shadow-xs border-zinc-200 border-b-zinc-300/80 disabled:border-b-zinc-200 dark:border-white/10 dark:disabled:border-white/5 data-invalid:shadow-none data-invalid:border-red-500 dark:data-invalid:border-red-500 disabled:data-invalid:border-red-500 dark:disabled:data-invalid:border-red-500"
      : "bg-zinc-800/5 dark:bg-white/10 dark:disabled:bg-white/[7%] text-zinc-700 placeholder-zinc-500 disabled:placeholder-zinc-400 dark:text-zinc-200 dark:placeholder-white/60 dark:disabled:placeholder-white/40 border-0 data-invalid:border-red-500",
    // input:focus[data-flux-control] in app.css...
    "focus:outline-hidden focus:ring-2 focus:ring-accent focus:ring-offset-2 focus:ring-offset-accent-foreground"
  )
}

/** Sets an input's value the way typing does, so React's onChange sees it. */
function setNativeValue(input: HTMLInputElement, value: string) {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")?.set?.call(input, value)
  input.dispatchEvent(new Event("input", { bubbles: true }))
}

function Input({
  label,
  description,
  descriptionTrailing,
  error,
  badge,
  fieldClassName,
  className,
  inputClassName,
  type = "text",
  size = "default",
  variant = "outline",
  icon,
  iconTrailing,
  iconVariant = "mini",
  clearable = false,
  copyable = false,
  viewable = false,
  kbd,
  loading = false,
  invalid,
  ref,
  ...props
}: InputProps) {
  if (type === "file") {
    return (
      <WithField label={label} description={description} descriptionTrailing={descriptionTrailing} error={error} badge={badge} fieldClassName={fieldClassName}>
        <FileInput className={className} size={size} invalid={invalid ?? !! error} {...props} />
      </WithField>
    )
  }

  return (
    <WithField label={label} description={description} descriptionTrailing={descriptionTrailing} error={error} badge={badge} fieldClassName={fieldClassName}>
      <InputControl
        {...{ className, inputClassName, type, size, variant, icon, iconTrailing, iconVariant, clearable, copyable, viewable, kbd, loading, ref }}
        invalid={invalid ?? (error ? true : undefined)}
        {...props}
      />
    </WithField>
  )
}

function InputControl({
  className,
  inputClassName,
  type,
  size = "default",
  variant,
  icon,
  iconTrailing,
  iconVariant = "mini",
  clearable,
  copyable,
  viewable,
  kbd,
  loading,
  invalid,
  ref,
  ...props
}: Omit<InputProps, keyof WithFieldProps>) {
  const __ = useTrans()
  const inputRef = React.useRef<HTMLInputElement | null>(null)
  const [revealed, setRevealed] = React.useState(false)
  const [copied, setCopied] = React.useState(false)
  const controlProps = useFieldControlProps({ id: props.id, "aria-invalid": props["aria-invalid"], "aria-describedby": props["aria-describedby"], invalid })

  const trailingCount = [iconTrailing, kbd, clearable, copyable, viewable].filter(Boolean).length
  const iconClasses = iconVariant === "outline" ? "size-5" : undefined
  const buttonSize = size === "sm" || size === "xs" ? "xs" : "sm"

  const setRefs = (element: HTMLInputElement | null) => {
    inputRef.current = element

    if (typeof ref === "function") {
      ref(element)
    } else if (ref) {
      ref.current = element
    }
  }

  const copy = () => {
    navigator.clipboard?.writeText(inputRef.current?.value ?? "")
    setCopied(true)
    window.setTimeout(() => setCopied(false), 2000)
  }

  return (
    <div className={cn("group/input relative block w-full", className)} data-slot="input">
      {typeof icon === "string" && icon !== "" ? (
        <div className="pointer-events-none absolute start-0 top-0 bottom-0 flex items-center justify-center border-s border-transparent ps-3 text-xs text-zinc-400/75 dark:text-white/60">
          <Icon name={icon} variant={iconVariant} className={iconClasses} />
        </div>
      ) : icon ? (
        <div className="absolute start-0 top-0 bottom-0 flex items-center justify-center border-s border-transparent ps-3 text-xs text-zinc-400/75 dark:text-white/60">{icon}</div>
      ) : null}

      <input
        ref={setRefs}
        type={viewable && revealed ? "text" : type}
        data-slot="control"
        data-group-target=""
        className={cn(inputClasses({ size, variant, hasLeadingIcon: !! icon, trailingCount: loading ? trailingCount + 1 : trailingCount }), inputClassName)}
        {...props}
        {...controlProps}
      />

      {(loading || trailingCount > 0) && (
        <div className="absolute end-0 top-0 bottom-0 flex items-center gap-x-1.5 border-e border-transparent pe-2 text-xs text-zinc-400">
          {loading && <LoadingIcon variant={iconVariant} className={iconClasses} />}
          {clearable && (
            <Button
              variant="subtle"
              square
              size={buttonSize}
              inset="left right"
              tabIndex={-1}
              aria-label={__("common.clear_input")}
              onClick={() => inputRef.current && setNativeValue(inputRef.current, "")}
              className="[[data-slot=input]:has(input:placeholder-shown)_&]:hidden [[data-slot=input]:has(input[disabled])_&]:hidden"
            >
              <Icon name="x-mark" variant={iconVariant} />
            </Button>
          )}
          {kbd && <span className="pointer-events-none last:pe-2">{kbd}</span>}
          {copyable && (
            <Button variant="subtle" square size={buttonSize} inset="left right" aria-label={__("common.copy_to_clipboard")} onClick={copy}>
              <Icon name={copied ? "clipboard-document-check" : "clipboard-document"} variant={iconVariant} />
            </Button>
          )}
          {viewable && (
            <Button
              variant="subtle"
              square
              size={buttonSize}
              inset="left right"
              aria-label={__("common.toggle_password_visibility")}
              aria-pressed={revealed}
              onClick={() => setRevealed((value) => ! value)}
            >
              <Icon name={revealed ? "eye-slash" : "eye"} variant={iconVariant} />
            </Button>
          )}
          {typeof iconTrailing === "string" && iconTrailing !== "" ? (
            <Icon name={iconTrailing} variant={iconVariant} className={cn(iconClasses, "pointer-events-none text-zinc-400/75 dark:text-white/60")} />
          ) : (
            iconTrailing
          )}
        </div>
      )}
    </div>
  )
}

/** flux:input.file: a "Choose file" button and the chosen file's name. */
function FileInput({ className, size = "default", multiple, onChange, invalid, ...props }: Omit<React.ComponentProps<"input">, "size" | "type"> & { size?: InputSize; invalid?: boolean }) {
  const __ = useTrans()
  const inputRef = React.useRef<HTMLInputElement>(null)
  const [chosen, setChosen] = React.useState<string | null>(null)
  const controlProps = useFieldControlProps({ id: props.id, invalid })

  const open = (event: React.SyntheticEvent) => {
    event.preventDefault()
    inputRef.current?.click()
  }

  return (
    <div
      className={cn("relative flex w-full items-center gap-4", className)}
      data-slot="input-file"
      tabIndex={0}
      onClick={open}
      onKeyDown={(event) => (event.key === "Enter" || event.key === " ") && open(event)}
    >
      <input
        ref={inputRef}
        type="file"
        className="sr-only"
        tabIndex={-1}
        multiple={multiple}
        onClick={(event) => event.stopPropagation()}
        onChange={(event) => {
          const files = event.target.files
          setChosen(! files || files.length === 0 ? null : files.length === 1 ? files[0].name : `${files.length} ${__("common.files")}`)
          onChange?.(event)
        }}
        {...props}
        {...controlProps}
      />
      <Button render={<div />} nativeButton={false} variant="outline" size={size} className="cursor-pointer" aria-hidden="true">
        {multiple ? __("common.choose_files") : __("common.choose_file")}
      </Button>
      <div className="cursor-default truncate text-sm font-medium whitespace-nowrap text-zinc-500 select-none dark:text-zinc-400" aria-hidden="true">
        {chosen ?? __("common.no_file_chosen")}
      </div>
    </div>
  )
}

export { Input, FileInput, inputClasses }
export type { InputProps }
