# Remote Content Shortcode

[WordPress directory](https://wordpress.org/plugins/remote-content-shortcode/) · [Installable ZIPs](https://github.com/0xdoublesharp/remote-content-shortcode/releases) · [Setup and shortcode example](readme.txt)

[Moving from 1.x](docs/upgrading.md) · [Troubleshooting](docs/troubleshooting.md) · [Extension examples](docs/integrations.md) · [Hosting requirements](docs/security.md) · [Private reports](SECURITY.md)

## Local WordPress

[`python3 -B tools/wordpress/site.py smoke`](tools/wordpress/site.py) reinstalls Free and seeds the persistent lab on localhost:8088. Checks use live sources. Keep `.local-wordpress/` with its database and salts to preserve the installation identity.

Keep [test releases](tools/wordpress/build-test-release.py) and test licenses in the [Entitle sandbox](https://entitle.doublesharp.com/app/t/sandbox-f8ae9cec-32c4-4bb4-bc50-e67f4b6dccd6). Production needs a confirmed Doublesharp tenant endpoint, with separate products for Pro and Validated Field. A workspace name alone cannot identify it. ACF and Validated Field setup remains separate from this lab.

## Publication

The `wordpress-release` environment needs a required reviewer (`doublesharp`), approval bypass disabled and `WORDPRESS_RELEASE_PASSWORD` scoped to the environment. Restrict numeric tags to release administrators. The [workflow](.github/workflows/publish-svn.yml) cannot configure those GitHub controls or reopen the directory listing.

[GPL](LICENSE.txt) · [Bundled dependency](third-party.txt)
