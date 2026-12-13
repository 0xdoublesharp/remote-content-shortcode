# Remote Content Shortcode

- Shortcode or block output → [`render_shortcode` and `render_fetched`](remote-content-shortcode.php), [renderer cases](tests/regression.php).
- Saved imports or WP-Cron → [`fetch_source` contract](tests/extension-api.php), [request budgets](inc/class-remote-content-budget.php).
- ZIP or SVN → [`verify-package.py`](tools/verify-package.py), [publication checks](tests/release-assets.py).
- Tracked paths and documentation links → `python3 -B tests/context-policy.py`.
