# Moving from 1.x

Back up the database, salts and plugin files together. Test on staging. Replace jQuery-only selectors and move private feeds to a public, publishable endpoint. Replace inline credentials with scoped connections before publishing.

Check **Tools → Remote content → Usage**, then compare the affected pages signed out. If an import fails, [troubleshoot it](troubleshooting.md) with the import disabled. Versions through 1.5 have known vulnerabilities.

[Upgrade checks from 1.5](https://github.com/0xdoublesharp/remote-content-shortcode/blob/main/tests/upgrade-from-1.5.php)
