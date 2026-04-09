# WP-CLI Blueprint

WP-CLI command package to install WordPress from a blueprint JSON file.

## Commands

### Install WordPress from blueprint JSON

```bash
wp blueprint install <blueprint.json|url> [--destination=<path>] [--skip-content[=<bool>]] [--db-name=<name> --db-user=<user> --db-pass=<pass> --db-host=<host>] [--url=<site-url>]
```

Defaults:
- `--destination=<current directory>`
- `--skip-content=false`

Notes:
- The blueprint source must be a `.json` local file path or URL.
- The command downloads WordPress based on `preferredVersions.wp` (or `latest` by default).
- `--skip-content` mirrors `wp core download --skip-content`: downloads core without default themes and plugins.
- If all DB options are provided (`--db-name`, `--db-user`, `--db-pass`, `--db-host`), the command also runs WordPress installation (`wp core config` + `wp core install`).
- `--url` sets the site URL used by `wp core install` (requires DB options). If omitted, URL is derived from destination folder.
- DB options are all-or-nothing: provide all four or none.
- Supported steps: `installPlugin`, `installTheme`.
- For `installPlugin`, supported plugin sources are:
    - `pluginZipFile` (backward-compatible direct ZIP URL/path)
    - `pluginData.resource=wordpress.org/plugins` with `pluginData.slug`
    - `pluginData.resource=url` with `pluginData.url`
    - `pluginData.resource=bundled` or `pluginData.resource=bundeled` with `pluginData.path`
- Unsupported steps are reported as warnings.
- Destination directory must be empty when it already exists.

### Generate blueprint JSON

```bash
wp blueprint generate [--source=<path>] [--output=<path>] [--force] [--pretty] [--dry-run]
```

Defaults:
- `--source=blueprint.php`
- `--output=playground-blueprint.json`
- `--pretty=true`

## Typical flow

```bash
wp blueprint install https://example.com/playground-blueprint.json --destination=/var/www/html/my-site
```

## Example blueprint JSON

`playground-blueprint.json`

```json
{
    "landingPage": "/wp-admin/",
    "preferredVersions": {
        "php": "8.2",
        "wp": "latest"
    },
    "steps": [
        {
            "step": "installPlugin",
            "pluginData": {
                "resource": "wordpress.org/plugins",
                "slug": "query-monitor"
            }
        }
    ]
}
```
