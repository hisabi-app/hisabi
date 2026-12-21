import { useState, useEffect, useLayoutEffect, useId, useRef, forwardRef } from 'react'
import { CheckIcon, ChevronsUpDownIcon } from 'lucide-react'

import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import {
  Command,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
} from '@/components/ui/command'
import {
  Popover,
  PopoverContent,
  PopoverTrigger,
} from '@/components/ui/popover'
import { Label } from '@/components/ui/label'

interface ComboboxProps {
  label?: string
  className?: string
  items: any[]
  initialSelectedItem?: any
  onChange: (item: any) => void
  displayInputValue?: (item: any) => string
  displayOptionValue?: (item: any) => string
}

// Every word typed must appear in the option; options that start with it come
// first, then those with a word that starts with it. cmdk's own fuzzy filter
// buried exact matches under loose ones and, reordering the list in place,
// left it scrolled past them.
export function matchItems<T>(items: T[], search: string, text: (item: T) => string): T[] {
  const words = search.toLowerCase().split(/\s+/).filter(Boolean)
  if (words.length === 0) return items

  const query = words.join(' ')
  const rank = (value: string) => {
    if (value.startsWith(query)) return 0
    return value.split(/[^\p{L}\p{N}]+/u).some((word) => word.startsWith(words[0])) ? 1 : 2
  }

  return items
    .map((item) => ({ item, value: text(item).toLowerCase() }))
    .filter(({ value }) => words.every((word) => value.includes(word)))
    .map(({ item, value }) => ({ item, rank: rank(value) }))
    .sort((a, b) => a.rank - b.rank)
    .map(({ item }) => item)
}

const ComboboxComponent = forwardRef<HTMLDivElement, ComboboxProps>(
  function ComboboxComponent(
    { label, className, items, initialSelectedItem, onChange, displayInputValue, displayOptionValue },
    ref
  ) {
    const id = useId()
    const [open, setOpen] = useState(false)
    const [selectedItem, setSelectedItem] = useState(initialSelectedItem)
    const [search, setSearch] = useState('')
    const contentRef = useRef<HTMLDivElement>(null)

    // Sync selectedItem when initialSelectedItem changes
    useEffect(() => {
      setSelectedItem(initialSelectedItem)
    }, [initialSelectedItem])

    // The best match is first, so show the top of the list as the search changes
    useLayoutEffect(() => {
      const list = contentRef.current?.querySelector('[cmdk-list]')
      if (list) list.scrollTop = 0
    }, [search])

    const handleOpenChange = (next: boolean) => {
      setOpen(next)
      if (!next) setSearch('')
    }

    const handleSelect = (item: any) => {
      setSelectedItem(item)
      onChange(item)
      handleOpenChange(false)
    }

    const getDisplayValue = (item: any) => {
      if (!item) return ''
      if (displayInputValue) return displayInputValue(item)
      return item.name
    }

    const getOptionValue = (item: any) => {
      if (!item) return ''
      if (displayOptionValue) return displayOptionValue(item)
      return item.name
    }

    return (
      <div ref={ref} className={className}>
        {label && (
          <Label htmlFor={id} className="text-sm text-foreground">
            {label}
          </Label>
        )}
        <Popover open={open} onOpenChange={handleOpenChange} modal>
          <PopoverTrigger asChild>
            <Button
              id={id}
              type="button"
              variant="outline"
              role="combobox"
              aria-expanded={open}
              className="h-10 w-full justify-between rounded-xl font-normal shadow-none ring-input active:scale-100"
            >
              <span className={cn(
                "truncate",
                !selectedItem && "text-muted-foreground"
              )}>
                {selectedItem
                  ? getDisplayValue(selectedItem)
                  : 'Select...'}
              </span>
              <ChevronsUpDownIcon className="ml-2 h-4 w-4 shrink-0 opacity-50" />
            </Button>
          </PopoverTrigger>
          <PopoverContent className="p-0" align="start" style={{ width: 'var(--radix-popover-trigger-width)' }}>
            <div ref={contentRef}>
              <Command shouldFilter={false}>
                <CommandInput placeholder="Search..." value={search} onValueChange={setSearch} />
                <CommandList>
                  <CommandEmpty>No results found.</CommandEmpty>
                  <CommandGroup>
                    {matchItems(items, search, getOptionValue).map((item) => (
                      <CommandItem
                        key={item.id}
                        value={String(item.id)}
                        onSelect={() => handleSelect(item)}
                      >
                        <CheckIcon
                          className={cn(
                            "mr-2 h-4 w-4",
                            selectedItem?.id === item.id ? "opacity-100" : "opacity-0"
                          )}
                        />
                        {getOptionValue(item)}
                      </CommandItem>
                    ))}
                  </CommandGroup>
                </CommandList>
              </Command>
            </div>
          </PopoverContent>
        </Popover>
      </div>
    )
  }
)

export default ComboboxComponent
