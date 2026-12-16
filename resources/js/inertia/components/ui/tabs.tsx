import * as React from "react"
import { Tabs as TabsPrimitive } from "@base-ui/react/tabs"
import { Icon } from "@/components/icon"
import { cn } from "@/lib/utils"

/*
 * wag.run: the app's x-tabs (resources/views/components/tabs.blade.php) on
 * Base UI's Tabs: a grey track with a white marker that slides to the
 * selected tab. Give the tabs as name → label and a TabsPanel per name.
 * Names in `invalid` get a red mark, and the first of them opens. With a
 * single tab there's nothing to switch to, so only its panel shows.
 *
 *     <Tabs tabs={{ overview: __('…'), members: __('…') }} value={tab} onValueChange={setTab}>
 *         <TabsPanel name="overview">…</TabsPanel>
 *         <TabsPanel name="members">…</TabsPanel>
 *     </Tabs>
 *
 * For sections that are pages of their own, use a Navbar instead.
 */

type TabsProps = Omit<TabsPrimitive.Root.Props, "value" | "defaultValue" | "onValueChange"> & {
  tabs: Record<string, React.ReactNode>
  value?: string
  defaultValue?: string
  onValueChange?: (value: string) => void
  invalid?: string[]
  /** An accessible name for the tab list. */
  label?: string
}

function Tabs({ tabs, value, defaultValue, onValueChange, invalid = [], label, className, children, ...props }: TabsProps) {
  const names = Object.keys(tabs)
  const invalidTabs = invalid.filter((name) => names.includes(name))
  const firstInvalid = invalidTabs[0]
  const [uncontrolled, setUncontrolled] = React.useState(() => firstInvalid ?? (defaultValue && names.includes(defaultValue) ? defaultValue : names[0]))
  const selected = value !== undefined && names.includes(value) ? value : uncontrolled

  const select = React.useCallback(
    (name: string) => {
      setUncontrolled(name)
      onValueChange?.(name)
    },
    [onValueChange]
  )

  // A new or changed problem opens its tab.
  React.useEffect(() => {
    if (firstInvalid) {
      select(firstInvalid)
    }
  }, [firstInvalid, select])

  return (
    <TabsPrimitive.Root data-slot="tabs" value={selected} onValueChange={(name) => select(String(name))} className={cn("w-full", className)} {...props}>
      {names.length > 1 && (
        <div className="mb-6 max-w-full overflow-x-auto [scrollbar-width:none]">
          <TabsPrimitive.List
            aria-label={label}
            className="relative inline-flex h-10 items-center rounded-lg bg-zinc-100 p-1 text-zinc-500 select-none dark:bg-zinc-800 dark:text-zinc-400"
          >
            {names.map((name) => (
              <TabsPrimitive.Tab
                key={name}
                value={name}
                data-tab={name}
                className="relative z-20 inline-flex h-8 items-center justify-center rounded-md px-3 text-sm font-medium whitespace-nowrap transition-colors hover:text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-800 data-active:text-zinc-900 dark:hover:text-white dark:focus-visible:outline-white dark:data-active:text-white"
              >
                {tabs[name]}
                {invalidTabs.includes(name) && <Icon name="exclamation-circle" variant="micro" className="ms-1 text-red-500 dark:text-red-400" />}
              </TabsPrimitive.Tab>
            ))}
            <TabsPrimitive.Indicator
              renderBeforeHydration
              className="absolute top-1 left-(--active-tab-left) z-10 h-8 w-(--active-tab-width) transition-[left,width] duration-300 ease-out motion-reduce:transition-none"
            >
              <div className="size-full rounded-md bg-white shadow-sm dark:bg-zinc-600" />
            </TabsPrimitive.Indicator>
          </TabsPrimitive.List>
        </div>
      )}
      {children}
    </TabsPrimitive.Root>
  )
}

/** x-tabs.panel: shown while its tab is selected. */
function TabsPanel({ name, className, ...props }: Omit<TabsPrimitive.Panel.Props, "value"> & { name: string }) {
  return <TabsPrimitive.Panel data-slot="tabs-panel" data-tab-panel={name} value={name} className={cn("focus:outline-none", className)} {...props} />
}

export { Tabs, TabsPanel }
export type { TabsProps }
