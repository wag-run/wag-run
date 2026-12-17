import { Collapsible as CollapsiblePrimitive } from "@base-ui/react/collapsible"

/*
 * wag.run: shadcn's collapsible on Base UI. Unstyled: the page draws the
 * trigger and the panel. The trigger is a button, so Enter and Space
 * open and close it, and it says whether it's open.
 */

function Collapsible({ ...props }: CollapsiblePrimitive.Root.Props) {
  return <CollapsiblePrimitive.Root data-slot="collapsible" {...props} />
}

function CollapsibleTrigger({ ...props }: CollapsiblePrimitive.Trigger.Props) {
  return <CollapsiblePrimitive.Trigger data-slot="collapsible-trigger" {...props} />
}

function CollapsibleContent({ ...props }: CollapsiblePrimitive.Panel.Props) {
  return <CollapsiblePrimitive.Panel data-slot="collapsible-content" {...props} />
}

export { Collapsible, CollapsibleTrigger, CollapsibleContent }
