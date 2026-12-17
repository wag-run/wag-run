import { Toggle as TogglePrimitive } from "@base-ui/react/toggle"

/*
 * wag.run: shadcn's toggle on Base UI: a button that stays pressed or not,
 * and says so (aria-pressed, data-pressed). Unstyled: the page draws it.
 */
function Toggle({ ...props }: TogglePrimitive.Props) {
  return <TogglePrimitive data-slot="toggle" {...props} />
}

export { Toggle }
