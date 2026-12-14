import { useUiText } from '@/platform/ui-localization';
import { Loader2Icon } from "lucide-react"

import { cn } from "@/lib/utils"

function Spinner({ className, ...props }: React.ComponentProps<"svg">) {
    const translateUi = useUiText();
  return (
    <Loader2Icon
      role="status"
      aria-label={translateUi("Loading")}
      className={cn("size-4 animate-spin", className)}
      {...props}
    />
  )
}

export { Spinner }
