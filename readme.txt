=== Remote Content Shortcode ===
Contributors: doublesharp
Tags: shortcode, content, import, scraper, remote
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Embed live docs, changelogs, tables, and more with a WordPress block or shortcode. Select the HTML you need and cache imports.

== Description ==

Show live documentation, a changelog or a table on your site. Start with the **Remote content** block, or test a source in **Tools > Remote content > Builder** and copy the shortcode into a Shortcode block.

`[remote_content url="https://example.com/article" selector="main" remove=".advertisement" fallback="News is temporarily unavailable."]`

See **Tools > Remote content > Help** for the attribute reference. Free works without a vendor account, telemetry or a license. [Remote Content Shortcode Pro](https://www.doublesharp.com/remote-content-shortcode-pro/) is a separate add-on for reusable sources and scheduled updates.

= External requests =

WordPress contacts the URL you configure when rendering or previewing an import. Depending on your settings, the request may include selected query parameters, a POST body or credentials from a saved connection. Only enable POST for repeat-safe operations. Keep private data out of post content, including shortcode attributes and bodies.

Readers can see imported content even when the source requires authentication. Visitors’ browsers may contact media origins you allow. Confirm permission to republish the content and check the destination’s terms and privacy policy.

== Installation ==

1. Check [hosting requirements](https://github.com/0xdoublesharp/remote-content-shortcode/blob/main/docs/security.md), including PHP with DOM and cURL.
2. Install and activate Remote Content Shortcode in WordPress.
3. Add the block, enter a full public URL and choose **Show content**.

== Frequently Asked Questions ==

= Why is my import blank? =

Test the source in **Tools > Remote content > Builder**. Check the HTTP status, selector match count and sanitized preview. See `docs/troubleshooting.md` for hosting and cache issues. Private intranet addresses and content that requires running remote scripts are unsupported.

= What should I check before upgrading from 1.x? =

Follow `docs/upgrading.md` on a staging site. Review existing selectors, POST requests and connection aliases before updating your public site.

= Where are the integration examples? =

The [extension examples](https://github.com/0xdoublesharp/remote-content-shortcode/blob/main/docs/integrations.md) link to executable tests. The installed package includes the same index at `docs/integrations.md`. Composer is unnecessary on the WordPress host. See `third-party.txt` for the bundled CSS selector dependency.

= How do I report a security issue? =

Use the [private reporting form](https://github.com/0xdoublesharp/remote-content-shortcode/security/advisories/new). See `SECURITY.md` for what to include.

== Screenshots ==

1. Test an import and copy its shortcode from one workspace, with source settings beside the sanitized preview.
2. Configure an import on a phone with compact section navigation, source and selector fields, and Test and Generate actions.

== Upgrade Notice ==

= 2.0.0 =
Security update. Requires WordPress 6.6 and PHP 8.2 with DOM and cURL. Check imports that use private URLs, remote scripts, jQuery-only selectors, or inline credentials. See docs/upgrading.md.

== Changelog ==

= 2.0.0 =
* Fix CVE-2023-45652, CVE-2024-2089 and CVE-2024-2090.
* Add the Remote content block, shortcode builder, connection manager and usage lookup.
* Replace phpQuery with Symfony CssSelector. Review older selectors and authentication settings before upgrading.
* Add persistent visitor caching, stale content during outages, relative URL rewriting and fallback HTML.

= 1.5 =
* PHP7 compatibility.
  * use `explode()` instead of `split()` for `phpquery`.
* Follow redirects with `CURLOPT_FOLLOWLOCATION`

= 1.4.2 =
* Add filters for third party modification of values.
  * `remote_content_shortcode_url`, arguments: `$url`
    * Modify the URL before it is fetched
  * `remote_content_shortcode_postfields`, arguments: `$tag_content`, `$url`
    * Modify the tag content before it is POSTed
  * `remote_content_shortcode_ssl_verifyhost`, arguments: `false`, `$url`
    * Verify host SSL certificates
  * `remote_content_shortcode_ssl_verifypeer`, arguments: `false`, `$url`
    * Verify peer SSL certificates
  * `remote_content_shortcode_phpQuery`, arguments: `$response`, `$url`, `$selector`, `$remove`
    * Modify response content before it is sent to `phpQuery`
  * `remote_content_shortcode_return`, arguments: `$response`, `$url`
    * Modify response before it is returned

= 1.4 =
* Convert `&amp;` to `&` in URLs to account for Visual/Text editor encoding.

= 1.3.3 =
* Fix for multiple `params` attributes.

= 1.3.2 =
* Fix for `params` attribute.

= 1.3.1 =
* Add support for passing through querystring parameters.

= 1.3 =
* Use double quotes in find/replace by using `%QUOT%` in its place, for example `find="~ (src|href)=(%QUOT%|')?(/)?~" replace=" \\1=\\2http://www.example.com/"`
* Bug fix for regex/non-empty replace.

= 1.2 =
* Support case insensitive `true/false` and `GET/POST` values.
* Bug fix for remote content caching.

= 1.1 =
* CSS selectors for filtering and removal.
* Regular expression replacement support.
* Support for `strip_tags`.
* Added attribute to allow caching to be disabled.

= 1.0 =
Initial version.
