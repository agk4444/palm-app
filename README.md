# Hasta Rekha — palm reading app

Photo upload → free vision model on OpenRouter → palm reading in Telugu or English.
Photo is never stored. 20 readings/IP/hour. Entertainment only.

## Files
- `index.html` — the page (mobile camera capture, hand + language toggle)
- `palm.php` — backend (validation, rate limit, OpenRouter vision call)
- `data/` — created automatically for the rate-limit file (must be writable)

## Deploy (palm.socialnews.xyz)
1. Create subdomain `palm.socialnews.xyz` in Plesk.
2. Upload `index.html` + `palm.php` to its docroot.
   Plesk docroot is never empty — clone/copy over the default index.html.
3. If the page misbehaves, add `ModPagespeed off` to .htaccess (same as songs).
4. OpenRouter key: nothing to do if the WordPress option `wprag_openrouter_key`
   is set (palm.php reads it via wp-config.php, same as agama). Otherwise put
   `config.php` next to palm.php: `<?php define('OPENROUTER_API_KEY', 'sk-or-...');`
5. Test with a real palm photo. Model is `openrouter/free` (image-capable),
   fallback `nvidia/nemotron-3.5-super-vl:free`. Free tier can 429 under load;
   palm.php retries once after 15s, then tries the fallback, then says "busy".

## Notes
- No database, no stored photos, no cache.
- Prompt tells the model to only read visible lines and to say so when a line
  is not clear, and to refuse non-palm photos.
