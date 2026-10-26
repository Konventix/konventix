# Theming

How Konventix looks is decided by design tokens, and a brand changes its look by changing
tokens, never markup.

## Tokens

`resources/css/app.css` defines the tokens in two layers:

1. Raw custom properties on `:root` and `.dark`: `--surface`, `--surface-raised`, `--text`,
   `--text-muted`, `--accent`, `--on-accent`, `--border`, `--ring`, `--danger`, `--success`,
   `--warning`, plus sidebar and chart tokens. This is the only layer a theme overrides.
2. `@theme inline` maps them to Tailwind utilities (`bg-surface`, `text-text-muted`,
   `border-border`, …). Because the mapping is `inline`, overriding a property re-colours the
   whole application.

Never write palette utilities (`bg-zinc-800`, `text-gray-500`) or arbitrary colours
(`bg-[#1b1b18]`): the `konventix/no-palette-colors` ESLint rule fails on them.
`--color-background`, `--color-primary`, `--color-destructive` and friends are shadcn-vue
compatibility aliases, so `shadcn-vue add` keeps producing working components; prefer the
Konventix names in your own code. shadcn's `accent` (a subtle hover fill) is mapped to
`subtle` here, because `accent` is the brand accent.

## Themes

A theme is a validated document (`konventix.brand-theme/v3`: colours for both schemes, shape
tokens for controls, surfaces and overlays, a heading and a body font) compiled into a static,
content-addressed CSS file; the browser loads exactly one such file per page
([ADR-0074](../decisions/0074-themes-are-browser-rendered-from-generated-css-files.md)). The
operator keeps a catalogue of themes every brand may offer, each brand has its own brand
theme, and signed-in members may pick one of the looks their brand offers.

A save is refused when a colour pair falls below 4.5:1 contrast (ADR-0008, ADR-0055). The root
template (`resources/views/app.blade.php`) links the picked stylesheet so it applies before
the first paint. The admin console keeps its fixed look.

In the console the catalogue lives under **Theming › Themes** and **Fonts**, and a brand's own
theme under **Platform › Brands › Theme editor**; the guide's
[brand setup](../guide/en/03-setting-up-a-brand.md) shows the organiser's side.
