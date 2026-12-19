# Sourced after multi-app-http.sh. Exercises owner-only appearance customization, palettes, and public site reflection.
appearance_path=/en/account/owner/appearance

# Anonymous redirected to login; non-owner customer forbidden.
page 303 "$appearance_path" "$scanner"
page 403 "$appearance_path" "$other"

# Owner loads appearance customizer with 10 color and 10 font palettes.
page 200 "$appearance_path" "$jar"
grep -q 'Customize appearance' "$tmp/body"
grep -q 'Midnight Pro' "$tmp/body"
grep -q 'Tech Mono' "$tmp/body"
appearance_csrf="$(csrf)"

# Missing CSRF rejected; invalid palette/template rejected with 422.
page 403 "$appearance_path" "$jar" --data-urlencode 'template_slug=default' --data-urlencode 'color_palette=midnight' --data-urlencode 'font_palette=tech-mono' --data-urlencode 'brand_name=Acme' --data-urlencode 'tagline='
post 422 "$appearance_path" "$jar" "$appearance_csrf" --data-urlencode 'template_slug=../evil' --data-urlencode 'color_palette=midnight' --data-urlencode 'font_palette=tech-mono' --data-urlencode 'brand_name=Acme' --data-urlencode 'tagline='
post 422 "$appearance_path" "$jar" "$appearance_csrf" --data-urlencode 'template_slug=default' --data-urlencode 'color_palette=invalid' --data-urlencode 'font_palette=tech-mono' --data-urlencode 'brand_name=Acme' --data-urlencode 'tagline='

# Valid owner update persists and renders across public pages and customer routes.
post 200 "$appearance_path" "$jar" "$appearance_csrf" \
  --data-urlencode 'template_slug=default' \
  --data-urlencode 'color_palette=midnight' \
  --data-urlencode 'font_palette=tech-mono' \
  --data-urlencode 'brand_name=Acme Studio' \
  --data-urlencode 'tagline=Tools for builders'
grep -q 'Appearance settings saved' "$tmp/body"
grep -q 'data-palette="midnight"' "$tmp/body"
grep -q 'data-font="tech-mono"' "$tmp/body"

request 200 /en/
grep -q 'data-palette="midnight"' "$tmp/body"
grep -q 'data-font="tech-mono"' "$tmp/body"
grep -q 'Acme Studio' "$tmp/body"
grep -q 'Tools for builders' "$tmp/body"

# German appearance page also works.
page 200 /de/account/owner/appearance "$jar"
grep -q 'Design &amp; Theme anpassen' "$tmp/body"

# Restore default appearance cleanly.
post 200 "$appearance_path" "$jar" "$(csrf)" \
  --data-urlencode 'template_slug=default' \
  --data-urlencode 'color_palette=ocean' \
  --data-urlencode 'font_palette=modern-sans' \
  --data-urlencode 'brand_name=Fonitas App Platform' \
  --data-urlencode 'tagline='
echo "Frontend theme separation, palettes, and owner appearance smoke tests passed."
