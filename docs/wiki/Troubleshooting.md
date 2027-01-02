One entry per symptom, as you meet it: the message or behavior, its cause, and the fix. Errors are logged to `storage/logs/laravel.log`; [Command reference](Command-reference.md#starting-from-a-clean-log) shows how to start a run with an empty log.

- [The command refuses the export file](#the-command-refuses-the-export-file)
- [Every migration API request answers 401](#every-migration-api-request-answers-401)
- [SSL certificate problem: self-signed certificate](#ssl-certificate-problem-self-signed-certificate)
- [A large import runs out of memory or time](#a-large-import-runs-out-of-memory-or-time)
- [An import does not show in the Control Panel](#an-import-does-not-show-in-the-control-panel)
- [Imported content looks wrong after a warning](#imported-content-looks-wrong-after-a-warning)
- [A warning names an export part that could not be parsed](#a-warning-names-an-export-part-that-could-not-be-parsed)
- [An unattended run imports one type and exits non-zero](#an-unattended-run-imports-one-type-and-exits-non-zero)
- [The summary reports sections kept without an image](#the-summary-reports-sections-kept-without-an-image)
- [The summary reports a side-by-side button without an address](#the-summary-reports-a-side-by-side-button-without-an-address)
- [A run lists locations that could not be written and exits non-zero](#a-run-lists-locations-that-could-not-be-written-and-exits-non-zero)
- [A site's news page is not designated](#a-sites-news-page-is-not-designated)
- [A reusable block is referenced but is not in the export](#a-reusable-block-is-referenced-but-is-not-in-the-export)
- [Fixed](#fixed)

## The command refuses the export file

The run stops before scanning.

**Cause:** the path does not exist, PHP cannot read it, or the file is not a WordPress WXR export.

**Fix:** check the path and its permissions, and export again from **Tools, Export** in WordPress.

## Every migration API request answers 401

An import with `--source=api`, or the check requests, answers `401` whatever you change.

**Cause:** the API returns the identical `401` for an unset constant, a wrong key and a correctly refused anonymous request, so the code alone does not say which. A key piped from PowerShell 5.1 arrives with an invisible three-byte byte-order mark and is always wrong.

**Fix:** run the three check requests in [Importing from the migration API](Importing-from-the-migration-API.md#4-check-it-worked-with-three-requests). Pipe the key with `printf '%s'` from bash, or a file redirect, not from PowerShell 5.1.

## SSL certificate problem: self-signed certificate

`curl` or the import stops on `SSL certificate problem: self-signed certificate`.

**Cause:** the WordPress site is a local `.test` host with a self-signed certificate.

**Fix:** for a local host you control, `curl -k` skips the check. Never skip it for a real host; see the warning in [Importing from the migration API](Importing-from-the-migration-API.md#4-check-it-worked-with-three-requests).

## A large import runs out of memory or time

The run stops with a PHP memory or execution-time error.

**Cause:** the export is large, and one process imports all of it.

**Fix:** raise PHP's memory and time limits for the run, for example `php -d memory_limit=2G artisan statamic:import:wordpress ...`.

## An import does not show in the Control Panel

The run completed, but the entries are missing or out of date in the Control Panel.

**Cause:** the Stache or a cache still holds the state from before the import, for example when the run stopped before finalization cleared them.

**Fix:** clear the caches and refresh the Stache (`php artisan cache:clear`, `php artisan statamic:stache:refresh`).

## Imported content looks wrong after a warning

Entries imported after a Classic, Row, Details or Freeform warning look different from the WordPress page.

**Cause:** those patterns have no exact equivalent, which is why the command warns about them.

**Fix:** review the entries named in the warnings and adjust them by hand, or rerun with `--unsupported-content=skip` to leave them out.

## A warning names an export part that could not be parsed

The end-of-run warnings list `content - unparseable_export_part` with the name of an export part and a reason, and links that point at content in that part are left as they were in WordPress.

**Cause:** the part is not well-formed XML, so the link lookup could not read it. A part with one very large text node, such as a post body over 10 MB, is not the cause: the importer reads those.

**Fix:** open the part named in the warning and correct the XML (the reason is libxml's message and usually names the line), or export that part again, then rerun the import.

## An unattended run imports one type and exits non-zero

A run with no terminal imports the first supported content type, reports the rest as untouched, and exits non-zero.

**Cause:** without `--content-type` the run cannot ask which type to import.

**Fix:** pass `--content-type` with the type you want, once per type.

A link to a type imported by a later run stays in the entry as its WordPress address, and the entry records it under `wordpress_unresolved_links`. The end of each later run resolves the ones its entries now answer, clears them from the record, and lists those still open, so the order of the runs does not lose a link.

A link whose page the run did not read is found by its address instead, among the entries imported so far. The end of every import looks again for each link that still holds a WordPress address, so a page imported by a later run is linked then. What stays unconverted is reported or listed:

- An address no imported entry came from is reported under `scope_unresolved_links`. The import that adds the entry links it.
- A button with a fragment or a query, such as `/clinic/#hours`, is reported under `link_field_address_kept`. It keeps its WordPress address when the site's Link field cannot hold either one beside an entry. Statamic's own cannot, and the one of `uams-web/aether-fieldtypes` can from v0.10.1: with it, the button points to the entry and nothing is reported. Links in text keep theirs with any version.
- A link to a condition or a service holds an address such as `/health/condition/stroke/` and is not reported. See [Links to conditions and services](Command-reference.md#links-to-conditions-and-services).
- A link to a page that is imported but not published is reported under `link_to_unpublished_entry`. It points to the imported page, and visitors cannot open it until the page is published.

**Content imported with v0.60.2 or earlier links to documents at the address of the computer that ran the import**, such as `https://my-computer.test/files/clinic/2024-01-form.pdf`. Those links do not open. To find them, search the content for `/files/` after the host of the importing computer. To correct them, import the affected entries or forms again with a later version and overwrite the existing ones. An entry edited since the import loses its edits that way, so correct its links by hand: in text a link to a document is `statamic://asset::files::clinic/2024-01-form.pdf`, and in a button it is `asset::files::clinic/2024-01-form.pdf`.

To correct content imported before v0.59.0, or to list the addresses still left, see [Linking imported entries](Command-reference.md#linking-imported-entries).

A Find-a-Doc block is handled the same way. A provider, location, area of expertise, region or location type it names before that content is imported is recorded under `wordpress_unresolved_references`. The end of each later run adds the ones it can now find to the block, in their WordPress order, and the summary lists those still open with the page and the WordPress id.

**Some Find-a-Doc settings name a provider, location or area of expertise by the id of one of its revisions** rather than the post itself. On a run that reads the migration API, the importer asks the site which post such an id belongs to and links the entry that post became, whether it is published or not; the summary lists each one under `find_a_doc_revision_resolved` with the page, the revision and the parent. Every page that names the revision has its own line, whether it was linked when it was imported or by a later run. This needs a migration API plugin that serves `/ids/<id>`. On an older plugin the summary says so once under `revision_lookup_failed`, and those references are reported under `find_a_doc_unresolved_post` as before. A file-sourced run cannot ask, so it reports them the same way.

**The run says what those questions cost.** An import that asked the site about any WordPress id ends with a line such as `Looked up 1567 WordPress id(s) that no entry carries: 236 request(s) to the migration API, 71.4 s.` Ids that this run or an earlier one left open are checked up to 100 at a time, because most are only posts not imported yet. If the site cannot answer such a check, the summary says so under `post_ids_check_failed` and the import asks about those ids one at a time: it takes longer, and no reference is lost.

**A setting that names a post deleted from WordPress is skipped without a report.** On a run that reads the migration API, an id the site says has no post or revision is a post deleted since the setting was saved, so the reference is dropped and not carried to a later run. The summary counts these in one line, `find_a_doc_deleted_post_skipped`, with the number of references, so they stay visible; remove them from the settings in WordPress. A post that is not imported yet, a revision, and an id the site could not answer for are still reported under `find_a_doc_unresolved_post`. A file-sourced run cannot ask, so it reports a deleted post there too.

A relationship field of a provider, location, area of expertise, condition, treatment or clinical resource (the providers, locations, areas of expertise, conditions, treatments and resources it links) is handled the same way, with no block. A link to content imported by a later run is recorded on the entry, and the end of that run adds it to the field in its WordPress order. A link that names a revision of content already imported, or imported in the same run, is added at the end of the run that writes the entry. A field that names both a post and one of its revisions holds the link once, where the post is.

## The summary reports blocks kept incomplete

Warnings of type `block_kept_incomplete` each name a page, a block, its heading and the fields that are empty.

**Cause:** the Find-a-Doc, logo list, call-to-action or stacked block has no usable value for those fields in WordPress. The block is imported with them empty.

**Fix:** open the page in the Control Panel and fill in the fields. A block without a heading shows nothing on the front end until then, and a logo list without a category is switched off: choose a category, then turn on **Included in output** for the block. A Find-a-Doc block's description is optional, so an empty one is imported empty and not reported.

A call to action without a body, and a stacked item without one (`items.body`), show on the site without the text, as they do in WordPress. Nothing needs to be fixed for visitors, but the Control Panel asks for the text the next time somebody saves the page. **This needs `uams-web/aether-page-builder` v0.12.2 or later**: an earlier version leaves out the whole block. Earlier versions of the importer wrote "Placeholder Body" or "Placeholder Item Body" there. Importing the page again and overwriting it removes that text.

## The summary reports articles without content

Warnings of type `article_without_content` each name a published knowledge base article, with its title and its WordPress address.

**Cause:** the article has no content in WordPress. It is imported without any, and its page shows no text, as in WordPress.

**Fix:** write the content in the Control Panel, or unpublish the article. A later import that overwrites the article keeps that text for as long as WordPress has none. Earlier versions of the importer wrote "Placeholder Article Content" there, and importing the article again and overwriting it removes that text.

## The run stops because the site served no attachments

The run ends with "The migration API served none of the … attachments the site holds" and imports nothing.

**Cause:** the items of the run use images or files, the site's database holds attachments, and the API sent none. Importing anyway would empty every image on the items.

**Fix:** check that the plugin on the WordPress site is active and current, then run the import again.

## The summary reports an attachment the site does not serve

Warnings of type `unserved_attachment_reference` each name an attachment id, the field or block that uses it, and the WordPress post id of the item.

**Cause:** WordPress no longer has that image or file. The run read every attachment of the site to be sure. The item is imported without it, as WordPress shows it.

**Fix:** nothing, or choose another image in the Control Panel.

## The summary reports sections kept without an image

Warnings of type `section_kept_without_image` each name a page with its WordPress post id, a block, the section's heading, and the image as an attachment id and an address.

**Cause:** a Side-by-Side Image and Text block, or one item of a Stacked Image and Text block, names no image in WordPress, or its image could not be imported. The text and button are imported without it, whether the run imports images or not. The address is empty when the export does not carry the attachment.

**Fix:** open the page in the Control Panel and add an image. A Side-by-Side block shows nothing on the front end until then. A stacked item is switched off, so that the other items of its block still show: turn on **Included in output** for the item after adding the image. A section with no image and no text is left out and not reported.

A gallery left without images is kept the same way, with its text, and is reported under `unrenderable_gallery_blocks`. So is a gallery with one image or more than 6, since the block shows only with 2 to 6. A gallery without a description shows without it and is not reported.

## The summary reports a side-by-side button without an address

Warnings of type `side_by_side_button_without_address` each name a page, a block's heading and the text of its button.

**Cause:** the button has text and no address in WordPress. The block is imported as **Paragraph only**, without the button.

**Fix:** where the page needs the button, open it in the Control Panel, change the block's **Text Configuration** to **Paragraph and button**, and fill in the paragraph, the button's text and its address. Or add the address in WordPress and import the page again.

## A run lists locations that could not be written and exits non-zero

The run prints `N of M location items attempted could not be written:` followed by one line per location with its slug, WordPress post id and the reason.

**Cause:** Statamic refused or could not verify the save of those locations. The other locations are imported, and a location that fails leaves the file it had before the run.

**Fix:** correct the cause named for each location, then rerun the location import. A rerun with `Overwrite matching files` writes the locations that failed and rewrites the rest.

## A provider has the same address as another person

The end-of-run warnings list `content - provider_slug_shared` with the provider's WordPress post ID and title, the slug, and the ID of the other entry.

**Cause:** someone made the other entry in the Control Panel, so the import does not recognize it as the provider and writes a second entry with the same slug. When both are published, the warning says so: their address opens only one of them, and that may be the older entry.

**Fix:** open both entries in the Control Panel and check whether they are the same person. If they are, and the provider is not imported yet, give the older entry the provider's NPI, and the import fills that entry in instead of writing a second one. If both entries already exist, decide which one to keep, copy over what only the other one holds, point anything that names the other one to it, and then delete or unpublish the other one. If they are two people, give one of them another slug. The import changes neither entry, and it lists the pair on every run until one of them is gone or has another slug.

**If you delete the imported entry, the next import writes it again.** Unpublish it only if the provider is not published in WordPress, because an overwrite sets the status from WordPress.

## A provider was not matched to a person who is already on the site

The end-of-run warnings list `content - provider_person_not_matched` with the provider's WordPress post ID and title, and what stood in the way.

**Cause:** the import looks for the provider among the entries made in the Control Panel, by NPI and then by the address in `clinical_profile_url`. It found one and did not take it, because two entries hold the same value, the entry holds another NPI, or the entry already belongs to another WordPress post. The import writes a separate entry for the provider.

**Fix:** correct the value in the entry that should not hold it, or the NPI that is wrong. If the import has already written a second entry for the person, delete that one, then import the providers again.

## A site's news page is not designated

The run's output says `department_hub_page` was not set, or was left as it is.

**Cause:** the news page comes from the WordPress posts page, which only the migration API's options endpoint reports. A run that reads a WXR file, a run that imported no pages, a site with no posts page, and a posts page that did not import all leave it unset.

**Fix:** set a posts page in WordPress (**Settings, Reading**), then import pages with `--source=api` ([Importing from the migration API](Importing-from-the-migration-API.md)). The message names the site and the reason, and a posts page that did not import, like any failure, is also in the warning summary.

## A reusable block is referenced but is not in the export

The run prints `Reusable block <id> is referenced but is not in the export, so it was not imported.`, and the warning summary lists the block under `missing_reusable_blocks` with its site.

**Cause:** a page or another reusable block uses a WordPress reusable block (`wp_block`) whose post is not in the export, for example one that was deleted, or one from another site of the network. Each such block is reported once per run.

**Fix:** where the block still exists, export it with the content that uses it and run the import again; otherwise edit the content that names it in WordPress.

## A picture is missing from a biography or a location, or its table became text

The warning summary lists the item under `provider_values_not_imported`, `location_values_not_imported` or `clinical_resource_values_not_imported`, for example `about: the image '<file>', which the field cannot hold (page: <address>)`. A table is listed under the matching `_values_to_check` warning, as `kept as text, one paragraph per cell`.

**Cause:** a rich-text field in Statamic holds a picture or a table only when the field allows that set, and a page whose field holds a set it does not allow ends in a server error. The biographies and the location texts allow none. The import therefore leaves the picture out, and writes the text of each table cell as paragraphs and lists, in reading order. A clinical resource article keeps each set the installed `aether-clinical` allows in it.

**Fix:** place the picture in a field made for it, such as the item's featured image, or rewrite the text in WordPress and import the item again. Read a table that became text once, as a cell no longer stands beside its heading.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted.
