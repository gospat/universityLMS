# BELLSTECH LMS — Design System

Spec §4. The design system is the single source of truth for colour, typography, spacing, and shared components. It is implemented as SCSS partials imported at the top of `theme/ulms_university/scss/preset/default.scss`.

```
theme/ulms_university/scss/
  _tokens.scss       # compile-time design tokens (no CSS output)
  _mixins.scss       # fluid-type / fluid-space helpers (no CSS output)
  _typography.scss   # self-hosted Inter @font-face + body font binding
  _components.scss   # shared component library (canonical rules)
  preset/default.scss# compile entry point; imports the partials at the top
```

Import order in `default.scss` (lines 6–9):

```scss
@import 'tokens';
@import 'mixins';
@import 'typography';
@import 'components';
```

> **Cascade note.** Because the partials load first, a bare `.x` rule inside a partial loses to a later `.theme-ulms-university .x` rule in `default.scss`. Partial rules that must win are prefixed with `body.theme-ulms-university` (or use `!important` only where a later shell rule already does).

---

## 1. Colour tokens (spec §4)

| Token | Value | Role |
|---|---|---|
| `$ulms-color-navy` | `#123b60` | Primary navy — headings, structural accents |
| `$ulms-color-action` | `#17558a` | Action blue — links, primary actions |
| `$ulms-brand-blue` | `#0f4c81` | Institutional blue (preserved identity) |
| `$ulms-color-bg` | `#f4f6f9` | Application background |
| `$ulms-color-surface` | `#ffffff` | Card / panel surface |
| `$ulms-color-info-bg` | `#eaf1fa` | Informational tinted surface |
| `$ulms-color-text` | `#172b40` | Primary text |
| `$ulms-color-text-muted` | `#475569` | Secondary text (AA on tinted surfaces: ≥4.5:1) |
| `$ulms-color-border` | `#dce3eb` | Neutral border |
| `$ulms-color-success` | `#15803d` | Success |
| `$ulms-color-warning` | `#b45309` | Warning |
| `$ulms-color-error` | `#b91c1c` | Error |

Legacy `$ulms-*` aliases (e.g. `$ulms-panel`, `$ulms-border`, `$ulms-text`) map onto the semantic tokens so existing rules keep compiling unchanged.

Runtime CSS custom properties carry the values that components consume, including `--ulms-radius-card: 12px`.

## 2. Typography (spec §4)

Self-hosted **Inter variable** (`theme/ulms_university/fonts/inter-variable.woff2`), served through Moodle's theme font handler:

```scss
@font-face {
  font-family: 'Inter';
  font-weight: 100 900;
  font-display: swap;
  src: url('[[font:theme|inter-variable.woff2]]') format('woff2');
}
body.theme-ulms-university { font-family: $ulms-font-family; }
```

Type scale tokens:

| Token | Value | Range (spec) | Use |
|---|---|---|---|
| `$ulms-type-page` | 28px | 26–30 | Page headings |
| `$ulms-type-section` | 20px | 18–22 | Section headings |
| `$ulms-type-card` | 16px | 15–17 | Card titles |
| `$ulms-type-body` | 15px | 14–16 | Body copy |
| `$ulms-type-support` | 13px | 12–14 | Supporting text |
| `$ulms-type-nav` | 14px | 14–15 | Navigation |
| `$ulms-type-metric` | 32px | 28–36 | Metric / KPI values |

Weights: 400 / 500 / 600 / 700 / 800.

Fluid sizing uses `ulms-clamp($min,$max)` and the `ulms-fluid-font` / `ulms-fluid-space` mixins, avoiding per-breakpoint duplication.

## 3. Spacing scale (spec §4)

`$ulms-space-1..12` = 4 / 8 / 12 / 16 / 24 / 32 / 40 / 48 px.

## 4. Radii, borders, shadows (spec §5)

- Card radius: **12px** (`--ulms-radius-card`). Pills reserved for short status only.
- Borders: subtle neutral border (`--ulms-border-subtle`). No decorative borders around text.
- Shadows: sparing; `$ulms-shadow` / `$ulms-shadow-hover` default to `none`; a single soft card shadow token is used for surfaces.

## 5. Shared components

The component library defines canonical rules once. Components whose competing layers were retracted live in `_components.scss`; components still governed by the shell live in `default.scss`.

Representative components:

- **`.ulms-panel`** — bordered surface (header / body / footer). Kept *only* where the body is flowing content.
- **`.ulms-section`** — borderless wrapper for a heading + grid/list of surface items (spec §5 single-surface rule).
- **`.ulms-qa-card`** — quick-access card; the card is the flex row (icon + text column). States: default / hover / focus-visible / active / `aria-disabled` / `.is-empty`.
- **`.ulms-list__item`** — the painted surface for list rows.
- Dashboard columns `.ulms-dashboard-primary__main` / `__aside` — rendered as `.ulms-section`.

## 6. States (spec §4)

Interactive components define **default / hover / focus / active / disabled / error** states. Focus uses a visible focus ring (`:focus-visible`) and meets WCAG 2.2 AA contrast. Status is never conveyed by colour alone.

## 7. Single-surface rule (spec §5)

> A panel whose body is a grid or list of surface items must not itself be a surface.

Implemented centrally in `local/ulms_dashboard_render_panel()`: such panels render as a borderless `.ulms-section`; each item (`.ulms-action-card`, `.ulms-list__item`, `.ulms-course-group`, `.ulms-programme-tile`) is the only painted surface. An explicit `'surface' => true|false` overrides the default.

Verification: a computed-style audit reports `nested = 0` on every audited page across the student, lecturer, admin, and super-admin portals.

## 8. Boolean / status conventions

- Pills/badges are for short status labels only, never long descriptions.
- Long descriptive text must not be styled to look like a button.
