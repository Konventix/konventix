import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Button } from "./Button.vue"

export const buttonVariants = cva(
  "inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-controls text-sm font-medium transition-all cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 shrink-0 [&_svg]:shrink-0 outline-none focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px] aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
  {
    variants: {
      variant: {
        default:
          "edge-controls-flat bg-primary text-primary-foreground shadow-controls-flat hover:bg-primary/80 disabled:hover:bg-primary",
        destructive:
          "edge-controls-flat bg-destructive text-danger-contrast shadow-controls-flat hover:bg-destructive/80 focus-visible:ring-destructive/20 dark:focus-visible:ring-destructive/40 dark:bg-destructive/60 disabled:hover:bg-destructive dark:disabled:hover:bg-destructive/60",
        outline:
          "edge-controls border-input bg-background shadow-controls hover:bg-text/10 hover:text-text dark:bg-input/30 dark:hover:bg-text/15 disabled:hover:bg-background disabled:hover:text-inherit dark:disabled:hover:bg-input/30",
        secondary:
          "edge-controls-flat bg-secondary text-secondary-foreground shadow-controls-flat hover:bg-text/15 disabled:hover:bg-secondary",
        ghost:
          "hover:bg-text/10 hover:text-text dark:hover:bg-text/15 disabled:hover:bg-transparent disabled:hover:text-inherit dark:disabled:hover:bg-transparent",
        link: "text-primary underline decoration-border underline-offset-4 hover:decoration-current disabled:hover:decoration-border",
      },
      size: {
        "default": "h-9 px-4 py-2 has-[>svg]:px-3",
        "sm": "h-8 rounded-controls gap-1.5 px-3 has-[>svg]:px-2.5",
        "lg": "h-10 rounded-controls px-6 has-[>svg]:px-4",
        "icon": "size-9",
        "icon-sm": "size-8",
        "icon-lg": "size-10",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  },
)
export type ButtonVariants = VariantProps<typeof buttonVariants>
