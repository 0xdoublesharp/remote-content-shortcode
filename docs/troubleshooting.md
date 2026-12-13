# Import problems

- **Preview is current, page is stale.** Check the page cache and CDN separately. Test the published URL signed out.
- **A connection failed after a migration.** Changing WordPress salts invalidates saved secrets. Re-enter them in **Tools → Remote content → Connections**.
- **The browser shows content that the import misses.** Compare the original HTTP response with the page after JavaScript runs. Look for a server-rendered source.

For host requirements see [hosting](security.md). Share a diagnostic code and a public example in [support](https://wordpress.org/support/plugin/remote-content-shortcode/).
