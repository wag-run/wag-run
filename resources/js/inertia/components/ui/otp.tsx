import * as React from "react"
import { OTPField } from "@base-ui/react/otp-field"
import { WithField, useFieldControlProps, type WithFieldProps } from "@/components/ui/field"
import { inputClasses } from "@/components/ui/input"
import { useTrans } from "@/lib/i18n"
import { cn } from "@/lib/utils"

type OtpProps = Omit<OTPField.Root.Props, "length"> &
  Omit<WithFieldProps, "badge"> & {
    /** How many characters; Flux's length. */
    length?: number
    /** Hide the characters as they're typed. */
    private?: boolean
    /** Hide the label visually (Flux's label:sr-only); screen readers still read it. */
    labelSrOnly?: boolean
  }

/**
 * wag.run: flux:otp, a row of one-character Flux inputs on Base UI's OTP
 * field, which moves focus between them and handles paste.
 */
function Otp({ label, description, descriptionTrailing, error, fieldClassName, labelSrOnly = false, length = 6, private: isPrivate = false, className, id, ...props }: OtpProps) {
  return (
    <WithField
      label={label}
      description={description}
      descriptionTrailing={descriptionTrailing}
      error={error}
      fieldClassName={cn(labelSrOnly && "[&>[data-slot=label]]:sr-only", fieldClassName)}
    >
      <OtpControl length={length} isPrivate={isPrivate} className={className} id={id} invalid={!! error} {...props} />
    </WithField>
  )
}

function OtpControl({ length, isPrivate, className, id, invalid, ...props }: OTPField.Root.Props & { isPrivate: boolean; invalid: boolean }) {
  const __ = useTrans()
  const controlProps = useFieldControlProps({ id, invalid })

  return (
    <OTPField.Root
      data-slot="control"
      length={length}
      mask={isPrivate}
      id={controlProps.id}
      className={cn("isolate flex w-fit items-center gap-2", className)}
      {...props}
    >
      {Array.from({ length }, (_, index) => (
        <OTPField.Input
          key={index}
          aria-label={__("common.character_of", { current: index + 1, total: length })}
          aria-describedby={controlProps["aria-describedby"]}
          data-invalid={controlProps["data-invalid"]}
          className={cn(inputClasses({}), "w-8! grow-0 px-0! py-3 text-center focus:z-10 disabled:opacity-75 disabled:shadow-xs! dark:disabled:shadow-none!")}
        />
      ))}
    </OTPField.Root>
  )
}

export { Otp }
export type { OtpProps }
