# Creative Passenger Redirect Manager for Kinsta

Automatically turns WordPress slug changes into server-level 301 redirects through the Kinsta API, and lets you manage all Kinsta redirect rules from wp-admin.

Redirects are created as Nginx rules at the origin on Kinsta, so they are resolved before WordPress (and PHP) loads.

## Download

Get the latest `creative-passenger-redirect-manager-for-kinsta.zip` from [Releases](../../releases/latest) and install it via Plugins → Add New → Upload Plugin.

Do not use GitHub's green "Download ZIP" button: its folder name does not match the plugin slug, which breaks updates.

## Requirements

- A WordPress site hosted on Kinsta
- A Kinsta API key (MyKinsta → Company Settings → API Keys)
- WordPress 7.0+ and PHP 8.1+

## Development

```bash
composer install
composer lint   # phpcs with the WordPress standard
composer fix    # phpcbf
```

## Releasing

1. Bump the version in the plugin header, the `CPRMK_VERSION` constant and `Stable tag` in `readme.txt`.
2. Commit, then tag: `git tag v1.0.1 && git push origin main --tags`.
3. The Release workflow checks that tag and versions match, builds a correctly named zip (respecting `.distignore`) and attaches it to a GitHub release.

`readme.txt` is the WordPress.org readme; this `README.md` is only for GitHub and is excluded from the plugin zip.

## License

GPL-2.0-or-later. Kinsta® is a registered trademark of Kinsta Inc. This plugin is an independent product of Creative Passenger and is not affiliated with, endorsed by or sponsored by Kinsta Inc.
