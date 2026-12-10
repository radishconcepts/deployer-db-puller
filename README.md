# deployer-db-puller

> [radish-pull](https://github.com/radishconcepts/radish-pull) replaces this package. It is
> installed once per machine instead of per project, reads the host from the existing deploy.php,
> and also handles Laravel. Its sanitize rules are a port of `src/Sanitizer.php`. New projects
> should use radish-pull; this package is archived once all projects have switched.

A [Deployer](https://deployer.org) task that pulls a remote WordPress database into your
**local** environment and strips personal data, so non-production copies stay GDPR-safe.

Flow of `dep pull:db <source>`:

1. Export + gzip the database on the source host (`wp db export`).
2. Download the dump and import it locally (`wp db import`).
3. Search-replace the site URL (single-site and multisite).
4. Sanitize personal data per chosen category, in `delete` or `anonymize` mode.

The destination is **always** the local environment, so production can never be overwritten.

## Requirements

- PHP 8.1+
- Deployer 7
- WP-CLI 2 or 3 available as `wp` on both the source host and locally (the two sides may differ)

## Installation

This is a private package, distributed over VCS. In the consuming project's `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "git@github.com:radishconcepts/deployer-db-puller.git" }
    ]
}
```

Then:

```bash
composer require --dev radishconcepts/deployer-db-puller
```

Deployer has no recipe auto-discovery, so load the task once in your `deploy.php`:

```php
require __DIR__ . '/vendor/radishconcepts/deployer-db-puller/recipe.php';
```

## Usage

```bash
dep pull:db prod                  # pull production into local
dep pull:db staging               # pull staging into local
dep pull:db prod --dry-run        # show the plan, change nothing
dep pull:db prod --mode=anonymize # skip the mode prompt
```

At the start you are asked:

- **Which data to sanitize** (checklist, all pre-selected; deselect to keep data).
- **delete vs anonymize** (only when a mode-sensitive category is selected).
- **Which site to pull** (multisite source only): a blog ID pulls just that subsite's
  `{prefix}{id}_*` tables (e.g. `wp_3_*`); blank pulls the full database. Set a default with
  `set( 'db/site_id', 3 )`. This targets subsites (ID >= 2); the main site (ID 1) has no numeric
  table prefix, so pull it in full.

### Categories

| Category | delete | anonymize |
|----------|--------|-----------|
| `gf` (Gravity Forms entries) | truncate `gf_entry*` | always truncate |
| `users` | n/a (would break authorship) | anonymize all except the keep list |
| `comments` | truncate comments + commentmeta | anonymize author identity fields |
| `woocommerce` | truncate HPOS tables + delete legacy order posts | anonymize order/customer PII |
| `pronamic` | truncate `pronamic_pay_*` + delete payment posts | anonymize Mollie/payment PII |

Each category is a no-op when its tables/plugin are absent, and all patterns cover multisite.

## Configuration

Override the defaults in your `deploy.php`, after the `require`:

```php
// Users that must NOT be anonymized (e-mail, @domain or numeric ID). Default: ['@radishconcepts.com'].
set( 'sanitize/keep_users', [ '@radishconcepts.com', 1 ] );

// Categories offered in the checklist. Default: gf, users, comments, woocommerce, pronamic.
set( 'sanitize/categories', [ 'gf', 'users' ] );

// Multisite: default subsite to pull ({prefix}{id}_* tables only). Default: '' (full database).
// Offered as the default in the site prompt; still overridable per run. Subsites (ID >= 2) only.
set( 'db/site_id', 3 );

// WP-CLI binaries. Defaults: 'wp' on the remote and 'wp' locally.
set( 'bin/wp', 'wp' );
set( 'local/wp', 'wp' );
```

> Note: use the global `wp`, not `vendor/bin/wp`. When a project itself requires `wp-cli/wp-cli`,
> the vendored binary's fallback autoloader collides and core commands fail to register.

### WP-CLI 2 and 3

The task runs `wp --version` on each side. WP-CLI 2 gets the plain commands. WP-CLI 3 gets two
additions:

- An `--exec` snippet that makes WP-CLI load its own classes first. Without it, a project that loads
  `vendor/autoload.php` in `wp-config.php` and has `wp-cli/wp-cli` 2.x in `vendor` fails with
  `Cannot redeclare interface Mustache_Loader`.
- Locally, a temporary directory with links to the MySQL client when its path contains a space (as
  with Laravel Herd), because WP-CLI 3 does not quote that path.

This only covers the commands `pull:db` runs. Other WP-CLI 3 calls on the same project, such as cron
jobs, still need `wp-cli/wp-cli` 2.x out of the production `vendor`.

Kept users keep their original (production) password hash; set a local one with
`wp user update <id> --user_pass=...` if you do not know it.
