# AI guideline for this Business Portal site

This folder is the OEM site. Change the look, pages, files, and emails here.

## You may edit

- `templates/` — Twig layouts, public pages, and UI partials
- `pages/{lang}/` — public file pages such as `pages/en/about.twig`
- `components/` — reusable Twig pieces
- `assets/js/` and `assets/css/` — React components and styles
- `public/files/` — pictures and public files
- `applications/` — uploaded application installers
- `email-templates/` — marketing and transactional email layouts
- `.env` — site configuration only

## You may add

- A new public page: create `pages/en/your-page.twig` and `pages/de/your-page.twig`. It becomes `/{lang}/your-page`.
- A React component: add it under `assets/js/` and import it from `assets/js/app.jsx`, then rebuild assets if Node is available.

## Do not edit

Do not edit vendor/. Package PHP sources, migrations, license, SSO, shop, and checkout logic stay inside the Composer package.

If a template is missing here, the platform package supplies the default. Copy a default into this site only when you need to change it.

Do not invent new backend routes or API fields. Keep existing public URLs stable.
