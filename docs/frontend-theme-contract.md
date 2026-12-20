# Frontend theme architecture & developer contract

This document defines the strict boundary between the **immutable Backend Core** (`src/`, `bin/`, `config/`, `database/`, `vendor/`, `public/index.php`) and the **customizable Frontend Layer** (`templates/themes/`, `pages/`, `components/`, `assets/`).

## Design goal

Application owners should have full freedom to design, brand, and customize their website without ever touching backend PHP code, authentication, licensing, payment integration, or database migrations. Backend updates remain safe and never overwrite a developer's chosen appearance or custom theme.

## Three orthogonal layers (30 × 10 × 10)

Every installation combines three independent visual axes controlled via the owner-only panel at `/{lang}/account/owner/appearance` (stored in `site_appearance`, migration `021_site_appearance`):

1. **Layout Template (`template_slug`):** Discovered automatically from `templates/themes/<slug>/layout.twig` (with optional `theme.json` metadata: `name`, `category`, `description`). Designed to scale cleanly to 30+ ready-to-install templates plus custom developer themes.
2. **Color Palette (`color_palette` — 10 built-in presets):** Applied via `<html data-palette="...">` using CSS custom properties in `assets/css/palettes.css` (zero inline `<style>` tags, 100% CSP `default-src 'self'` compliant):
   - Light: `ocean`, `emerald`, `slate`, `sunset`, `royal`, `rose`, `amber`, `forest`
   - Dark: `midnight`, `obsidian`
3. **Font Palette (`font_palette` — 10 built-in GDPR-safe presets):** Applied via `<html data-font="...">` in `assets/css/fonts.css` using local/system font stacks with zero third-party network requests (100% GDPR/DSGVO compliant):
   - `modern-sans`, `geometric`, `editorial-serif`, `tech-mono`, `humanist`, `swiss`, `classic-book`, `studio-contrast`, `minimal-clean`, `code-craft`

## Twig ViewModel contract

All public pages (`pages/{en,de}/`) and all system pages (`identity/form.twig`, `commerce/view.twig`, `commerce/licenses.twig`, `owner/appearance.twig`) receive a safe `theme` object from `Fonitas\Platform\Frontend\ThemeContext::load()` and extend `theme.layout` dynamically:

```twig
{% extends theme.layout|default('themes/default/layout.twig') %}
```

Available `theme` fields:
- `theme.template`: validated template slug (e.g. `default`)
- `theme.layout`: validated Twig layout path (`themes/<slug>/layout.twig`)
- `theme.color_palette`: validated color palette slug
- `theme.font_palette`: validated font palette slug
- `theme.brand_name`: owner-configured brand name
- `theme.tagline`: optional owner-configured tagline

Public pages degrade gracefully to `AppearanceSettings::defaults()` if the database is temporarily unavailable.

## CSS design token contract

Every template consumes these CSS custom properties so it automatically works with all 10 color palettes and all 10 font palettes:

- Colors: `--fn-bg`, `--fn-surface`, `--fn-surface-alt`, `--fn-text`, `--fn-muted`, `--fn-primary`, `--fn-primary-fg`, `--fn-accent`, `--fn-border`, `--fn-input-border`, `--fn-focus`
- Typography: `--fn-font-heading`, `--fn-font-body`, `--fn-font-mono`, `--fn-heading-tracking`

## Security boundaries

- `ThemeRegistry` strictly allowlists template slugs (`[a-z0-9-]+`), rejects symlinks, and requires an existing `layout.twig`.
- `AppearanceController` is strictly restricted to verified `Role::Owner` sessions with STCMS CSRF validation.
- No secrets, tokens, database credentials, or raw upstream responses are ever passed into the `theme` ViewModel.
