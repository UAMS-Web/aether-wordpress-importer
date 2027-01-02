The package registers three console commands through `UAMSWeb\Aether\WordPressImporter\ServiceProvider`. `statamic:import:wordpress` runs an import, and this page describes it first; its class is `UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress`. `statamic:import:backfill-wordpress-source` updates entries an earlier version imported; see [Backfilling the WordPress source](#backfilling-the-wordpress-source). `statamic:import:link-imported-entries` corrects links in entries already imported; see [Linking imported entries](#linking-imported-entries).

## Signature

```bash
statamic:import:wordpress [<file>] [--source=wxr|api] [--site=<id>] [--statamic-site=<handle>]
                          [--modified-after=<when>]
                          [--network=<url>] [--key-from-stdin]
                          [--unsupported-content=abort|skip|import] [--content-type=<type>]
                          [--minerva-generation=v1|v2] [--verify]
```

`<file>` is **optional**: with `--source=wxr` it is the export to read, and with `--source=api` it is the directory the run writes the WXR it reads into.

## Options

| Option | Default | What it does |
| --- | --- | --- |
| `--source` | `wxr` | Where content comes from: `wxr` (a local export file) or `api` (the migration API). Form definitions are read only with `api`. |
| `--site` | none | The network site id to read, with `--source=api`. A positive whole number; anything else refuses the run. |
| `--statamic-site` | none | The Statamic site to import into, by handle, supplying without a prompt what the run would otherwise ask for. A handle that is not a configured site refuses the run before anything is written. Without it, an interactive run asks and a non-interactive one takes the default site. |
| `--modified-after` | none | Import only posts modified after this timestamp, with `--source=api`. What those posts use is read whether it changed or not: images and files, reusable blocks, tables and menu items. `YYYY-MM-DD`, `"YYYY-MM-DD HH:MM"` (GMT, seconds optional), or ISO 8601; anything else is refused by the API. |
| `--network` | none | The network's WordPress address, with `--source=api`. An absolute `https://` URL, supplying without a prompt what the run would otherwise ask for. Required by `--key-from-stdin`. |
| `--key-from-stdin` | off | Read the network's migration API key from the first line of standard input instead of asking for it, so an API-sourced run needs no terminal. Requires `--network`. |
| `--unsupported-content` | `abort` | Non-interactive policy for content carrying unsupported blocks (Classic, Freeform, Details), or KB entries without topics: `abort`, `skip` or `import`. |
| `--content-type` | none | The single content type to import, for an unattended run. Without it a non-interactive run imports the first supported type, reports the rest as untouched, and exits non-zero. |
| `--minerva-generation` | none | The MinervaKB generation the site runs, `v1` or `v2`, with `--source=api`. See [Importing MinervaKB articles](Importing-MinervaKB-articles.md#the-minervakb-generation) for when it is needed and when it is refused. |
| `--verify` | off | Run the whole import against a temporary copy of the content and assets, print the same counts, and leave the application's own directories unchanged. See [Previewing an import with verify](Previewing-an-import-with-verify.md). |

**`--site` does not name a network**, only a site within one: a blog id is unique only inside its own network, so the same id means a different site on each. The network comes from `--network`, or from the address you paste at the prompt when that option is absent.

**People and facilities always go to the default site.** Providers, people showcase posts and team showcase posts are written to the `people` collection, and building and parking facilities to `points_of_interest`, on the default Statamic site, whatever site `--statamic-site` or the prompt names; a clinical item imported into another site links to its providers there, and a provider links to the locations, areas of expertise, conditions, treatments and clinical resources on the site the run targets. Every other content type goes to the site the run targets, and the run enables its collection for that site when it is not yet ([Content types and destinations](Content-types-and-destinations.md#collections-globals-and-taxonomies-enabled-for-the-site)).

**Form definitions come only from the migration API.** On a `--source=api` run the Gravity Forms, Formidable Forms and Ninja Forms definitions are read from the site itself; there is no form export file to supply. A `--source=wxr` run still imports the pages that embed forms, imports no form definitions, and says so on screen and in the run's warning summary.

**No option carries the migration API key as a value.** It is asked for, hidden, or read with `--key-from-stdin`; see [Importing from the migration API](Importing-from-the-migration-API.md#3-put-nothing-in-this-application).

## Examples

Import from an export file, answering the prompts:

```bash
php artisan statamic:import:wordpress storage/app/imports/example-site.xml
```

Import pages unattended, skipping content with unsupported blocks:

```bash
php artisan statamic:import:wordpress storage/app/imports/example-site.xml --content-type=page --unsupported-content=skip
```

Read posts changed since a date from a site in a network:

```bash
php artisan statamic:import:wordpress storage/app/imports/example-site --source=api --network=https://wordpress.example.test --site=3 --modified-after=2026-01-01
```

## Prompts

Prompts use **Laravel Prompts** where it is supported (macOS, Linux, WSL), with a fallback to Symfony Console questions elsewhere.

## The pass that finishes links

After the content types are imported, the command resolves the links and clinical resource relationships that waited for a target imported later. On a large run this can take many minutes. It prints a line every 100 entries and at the last one, for example `Deferred links: 100 of 4344 entries done.`, so a long pass is not mistaken for a hang.

## Configuration

The host application can set `migration_api.per_page` (environment variable `UAMSWP_MIGRATION_API_PER_PAGE`, default 100, clamped by the API to 200). The other environment flags, such as `WORDPRESS_IMPORT_MEASURE_FILESIZE`, are listed under Configuration in the [technical reference](https://github.com/UAMS-Web/aether-wordpress-importer/blob/main/docs/technical-reference.md). The package has no configuration file to publish.

`shared_author_emails`, in the host's `config/wordpress-import.php`, lists the email addresses of WordPress accounts that several people share. It takes a list, or one string with commas between the addresses. A post by one of these accounts hides its creator information and credits no one ([Content types and destinations](Content-types-and-destinations.md)). Without it, no account counts as shared. An import of posts prints how many addresses it was given (`Shared author accounts configured: 0.`), so check that line first. Keep the addresses out of a public repository, for example by reading them from an environment variable.

## Starting from a clean log

To clear Laravel's cache and truncate the log before a run:

- **macOS and Linux:**

  ```bash
  php artisan cache:clear && > storage/logs/laravel.log && php artisan statamic:import:wordpress storage/app/imports/example-site.xml
  ```

- **Windows (cmd):**

  ```bat
  php artisan cache:clear && echo. > storage\logs\laravel.log && php artisan statamic:import:wordpress storage\app\imports\example-site.xml
  ```

## Backfilling the WordPress source

Every imported entry records the WordPress object it came from as `wordpress_source`: the site, the id, and whether it is a post or a term. Entries imported before that key existed hold only `wordpress_post_id`, and links to them are not found until they have the key. A redirect domain entry gets `wordpress_redirect_rule` instead: the id of the rule it came from, which marks it as imported. This command adds the key from the stored id and, for `wordpress_source`, the entry's original WordPress address:

```bash
php artisan statamic:import:backfill-wordpress-source \
    --site-url=https://example.com \
    --site-url=https://example.com/north \
    --dry-run
```

| Option | What it does |
| --- | --- |
| `--site-url` | The address of a WordPress site the entries came from. Required, and repeated for each site. **Name every subdirectory site**: an entry of one that is left out is recorded as the parent site's. |
| `--drop-post-id` | Also removes `wordpress_post_id` from an entry, after the new key is read back from the entry's file. |
| `--dry-run` | Reports the same counts and writes nothing. |

- **Back up or commit the content first**, then run it once with `--dry-run`.
- A second run changes nothing, and an entry that already has the key is left as it is.
- Each imported entry that cannot be updated is listed with its collection, site and id, and the reason. An entry with no `wordpress_post_id` gets the key when it is imported again. The command exits non-zero only when an entry could not be written or an option is unusable.
- It covers entries only. Terms, and the building and parking facility entries, hold no `wordpress_post_id`; they get the key when they are imported again.

**Do not use `--drop-post-id` while the site still reads `wordpress_post_id`.** A site that builds redirects for `?p=<id>` addresses from it loses those redirects. Imports no longer write the id.

## Linking imported entries

This command corrects links in entries and menus that are already imported. It reads only the saved content: nothing is imported and no file is downloaded.

```bash
php artisan statamic:import:link-imported-entries --dry-run
php artisan statamic:import:link-imported-entries
```

| Option | What it does |
| --- | --- |
| `--dry-run` | Reports the same counts and writes nothing. |

It changes five kinds of link:

- **A link to a WordPress address that an imported entry came from** now points to that entry. It covers links in text, in table cells, and in buttons and link items.
- **A link typed from the root**, such as `/provider/`, in text, in a table cell, or in a button or link item. [Links typed from the root](#links-typed-from-the-root) says what it becomes.
- **A link to a condition or a service, or to the list of either**, gets its old address, as [Links to conditions and services](#links-to-conditions-and-services) says. That includes a link an earlier version saved as a link to the entry.
- **A button saved with an entry link the site cannot resolve**, as versions before v0.59.0 wrote it, is saved in the form it can.
- **A custom link in `primary_navigation`** gets the value an import gives it now, as [Custom links](Importing-navigation-menus.md#custom-links) says. Only the menu of a site with imported pages is read, and hand edits to it are kept.

The match uses the entry's `original_wordpress_url` and ignores `http` or `https`, a trailing slash, the query and the fragment. A link in text keeps its query and fragment. An address that two entries came from is left as it is, and so is a link to the root of a site.

**A button with a fragment or a query needs a Link field that can hold it.** With `uams-web/aether-fieldtypes` v0.10.1 or later, the button points to the entry and keeps its ending, and characters the field refuses, such as a space, are percent-encoded. With Statamic's own Link field the button keeps its WordPress address and is listed. After the add-on is installed or updated, run the command again to correct those buttons.

- **Back up or commit the content first**, then run it once with `--dry-run`.
- It lists each address left, with how often it occurs, when the address is on a site that entries were imported from. Files are not listed.
- It leaves a link typed from the root when the site at the root of the domain has a page at that address, because an editor may have meant that page. It lists each one, so a wrong one can be corrected by hand.
- A second run changes nothing.
- The entries and menus are saved without events, because only their links change: no listener runs and no cached page is cleared. Clear the site's static cache afterwards where it uses one.

### Links typed from the root

A link such as `/provider/` is relative to the WordPress site it was typed on. After an import to a Statamic site at `/health/`:

- It points to the imported entry when one came from that address.
- Otherwise it gets the path of the Statamic site in front, once, and keeps its query and fragment: `/health/provider/`.
- On a Statamic site at the root of its domain, a link with no imported entry stays as typed.
- A link to a file, or to the WordPress dashboard or sign-in page, stays as typed.
- A redirect target stays as typed, because `uams-web/aether-redirects` puts the path in front when it serves the redirect.

The path is that of the Statamic site the pages of the WordPress site were imported to, also for a person or a location saved on another site.

### Links to conditions and services

Conditions and services have no page in Statamic, so a link to one keeps the address it had on `uamshealth.com`. The site redirects that address to an area of expertise (`uams-web/aether-clinical` does this), so the redirect alone decides where a visitor goes.

| Link in WordPress | Saved as, with the entries on a site at `/health/` |
| --- | --- |
| `https://uamshealth.com/condition/stroke/` | `/health/condition/stroke/` |
| `https://uamshealth.com/treatment/mri/#prepare` | `/health/treatment/mri/#prepare` |
| `https://uamshealth.com/condition/` or `https://uamshealth.com/treatment/` | `/health/condition/` or `/health/treatment/` |

- The path in front is that of the first site of the `clinical_conditions` or `clinical_services` collection, whichever site the link is on, because the redirect answers only there.
- It applies to links in text and table cells, to buttons and link items, and to custom links in a menu. Fields that name conditions and services, such as those of a location, still name the entries.
- A redirect rule's target on that same site is saved without the path, `/condition/stroke/`, because `uams-web/aether-redirects` puts it in front.
- An address such as `https://cancer.uams.edu/treatment/surgery/` is an ordinary page and is treated like any other link.
- On a site without those collections nothing changes.

### When to run it

Every import does the same for entries at its end, but not for menus. It also changes a link it has just read from WordPress when the root site has a page at that address. For entries, the command is only needed for content imported by a version before v0.60.0, or before the site's Link field could hold a fragment or a query.
