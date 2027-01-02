What the importer reads from WordPress, where each kind of content lands in Statamic, and what a run does in order.

## Content types

| WordPress type | What it is | Default destination |
| --- | --- | --- |
| `page` | Pages | `pages` collection |
| `post` | Posts | `post` collection |
| `uamspeople` | People | `people` collection |
| `redirect_rule` | Redirect rules | `redirects` global set |
| `tablepress_table` | TablePress tables | `tables` collection |
| `kb` | MinervaKB articles | `knowledge_bases` collection |
| `nav_menu_item` | Navigation menu items | `primary_navigation` |

Other post types in the export are reported but not imported.

**A post with no slug gets one from its title.** WordPress leaves the slug empty on many drafts. For posts, locations, providers, people, areas of expertise, conditions, treatments, clinical resources, knowledge base articles, logo list items and classified listings, a title slug that another item in the export or the collection already holds gets the WordPress post ID appended, so a draft never takes a published item's address. A draft is imported unpublished.

## Default destinations

The destinations in the table above are used when they exist. When a default destination is not available, the command asks for one.

**Import pages and posts before the redirect rules that point at them.** A rule whose target is the full URL of an imported page or post is stored as a link to its entry, whether the run reads a file or the migration API. If the entry does not exist yet, the rule keeps the WordPress URL. Rerun the redirect rules after importing the content to replace it.

## Overwrite choices

The command asks how an item that already exists is handled, for each kind of data a content type carries. It asks about terms once per run, before it writes the first term or facility:

| Data | Choices |
| --- | --- |
| Entries | Overwrite, skip, or create additional entries for matching ids |
| Terms | Overwrite, skip, or create an additional term. The answer also covers the entries built from terms (post categories and tags, people groups, logo categories) and the [parking and building facilities](#what-a-run-does-in-order) |
| Assets | Overwrite, skip, or create additional files (when uploads are enabled) |
| Tables | The same choices, when TablePress content applies |
| Redirects | Choices for matching source URLs in the redirect globals |

**Overwriting an entry or a table updates the item that is already there.** It keeps its ID, so links to it still work, and it is never deleted first. Each field the import writes is replaced, so a change made by hand to one of them does not survive, and a value WordPress no longer has is cleared. **A field the import does not write is kept**, such as one only editors fill in. The settings that hide an entry have rules of their own, described next. A field that an earlier release imported and this one no longer writes keeps its last imported value, because nothing clears it; the release notes name such a field. If the site refuses the save, or the save fails, the item stays as it was, and a refused save is listed in the run's summary as `overwrite_refused`. A new entry or table the site refuses to save is not created: the run prints `Did not create entry`, leaves it out of the tree, and lists it in the summary as `save_refused`, with its collection, slug and ID.

**An entry keeps the settings that hide it.** Overwriting an entry of any content type keeps a stored `editors_only` switch, a page password (all three of its fields, unchanged) and an `unpublish_at` date, unless the import writes the same setting itself. It does not keep a `publish_at` date, because the import writes one for a scheduled post, and keeping it could publish an entry WordPress has since withdrawn. An editor's unpublish is still replaced by the status in WordPress. When an overwrite drops a stored `publish_at`, or keeps `editors_only` or `password_protected` on although WordPress now has it off, the run's summary lists the entry under `editor_protections_to_check`, with the collection, site, slug and post ID, so an editor can decide. A provider or People Showcase person also keeps a `visibility_level` an editor set, and a provider also appears under `provider_values_to_check` when one active again after an import as inactive stays `listed`.

**A person's short biography is imported whole, as plain text.** A People Showcase or Team Showcase short biography goes into `bio_short` with its line breaks kept and its other markup removed, so a link keeps its text and loses its address. The field accepts 160 characters when an editor saves the entry; the run's summary lists each longer one under `person_values_to_check`, with the site and post ID, so an editor can shorten it.

**A provider's initials are stored without periods.** A first, middle or last name that holds only initials loses them: `L.` becomes `L`, and `J.R.` becomes `J R`. The Control Panel refuses an initial with a period and no name after it, so a person stored with one could not be saved. A name that only opens with initials, such as `J.R. Smith`, is stored as WordPress has it.

**A nickname in a provider's middle name goes into the nickname field.** WordPress has no such field, so some middle names end with a nickname in straight or curly quotation marks. `B. "Sam"` becomes the middle name `B` and the nickname `Sam`, and a middle name that is only a nickname leaves the middle name empty. The import also sets the display format that shows the nickname before the last name, as WordPress does. A nickname of two initials keeps its periods, as `B.J.` or `B. J.`. When those initials are the person's own first and middle initials, no nickname is stored, and the name is displayed by its initials: James David McCoy with the nickname `"J.D."` shows as J.D. McCoy. The same initials without periods are stored as the nickname, which is shown in place of the first and middle names: JD McCoy. A nickname or a display format the entry already has is kept, so a nickname changed in WordPress later is changed by hand. A middle name with one unpaired quotation mark, or with anything else in quotation marks, is stored as it is and listed in the summary under `provider_values_to_check`.

**Overwriting a location follows the same rule.** Its links to providers, areas of expertise, conditions, treatments and clinical resources are replaced as the next paragraph says. So are its repeater rows, description sections, weekly hours and modified-hours sets, including holiday hours added in the Control Panel. It keeps its slug and its place in the tree when the post has none, and its title and WordPress URL when the post carries none. Press Ganey IDs set in the Control Panel are replaced too (see [A location's Press Ganey IDs](#a-locations-press-ganey-ids)).

**A provider fills in an entry made by hand for the same person.** Before writing a new entry, the import looks for the provider among the `people` entries made in the Control Panel: first one with the same NPI, then one whose `clinical_profile_url` is the provider's WordPress address. The same name or slug is not enough. No entry is taken when two entries hold the value, when the entry found by address holds another NPI, or when it already belongs to another WordPress post; the summary then lists the provider under `provider_person_not_matched`, and it gets an entry of its own.

An entry found this way keeps its ID, address, title, published state and every value it holds, on this import and each later one. The import fills in only the empty fields, so a value it once filled in is not updated from WordPress again until the field is emptied. Three kinds of field gain values beside the entry's own:

- Job titles: each imported title the entry does not have is added after its own.
- Name: the middle name is added when the entry has none.
- Links to locations, areas of expertise, conditions, treatments and clinical resources: each imported link the entry does not have is added.

This does not happen with **Create an additional file**, which always writes a new entry.

**A link between two Find-a-Doc entries stays while either WordPress post names it.** WordPress can name a link between a provider, location, condition, treatment, area of expertise or clinical resource on one of the two posts only. Importing one content type again keeps a link that only the other entry's post names, and removes one that neither post names any more. When the link was removed from the other post, import that content type again first. A link added by hand in the Control Panel is removed. An entry imported before v0.60.0 does not record what its post names, so its links are kept only when the post imported again names nothing in that field; import every Find-a-Doc type once to record them all.

**An image is imported as the original WordPress holds.** A content delivery network in front of the source site may keep a recompressed copy of an image, without its embedded creator, usage terms and dates. The importer adds a unique query string to each JPEG, PNG, GIF and WebP request, so the network fetches the original from the site. If the host refuses that address, it asks for the plain one. The asset records the plain address either way. An image the network still served optimized is listed in the run's summary under `optimized_images`, with its address and the page it is for. One run downloads an address once for each asset.

**A later run does not download a file that has not changed.** The asset records how the source server identifies the file: its `ETag`, or its `Last-Modified` date. The next run asks the server to send the file only if it changed, and otherwise keeps the stored file and prints `The source file has not changed. Keeping the stored file.` Its alt text and caption are still written again from the import, and a missing focal point is added. The file is downloaded again when it changed, when the stored file is missing or was replaced by a file of another size, when the asset has no record (one imported by an earlier release, or a server that sends neither value), and when the network served an optimized copy.

**An image whose address has no image extension gets the one that fits its content.** Statamic tells an image by its extension alone, so an image at `/mri-scan.300x300` is stored as `mri-scan.300x300.jpg`. An address that already ends in an image extension keeps its name. An image whose content is not a JPEG, PNG, GIF, WebP, AVIF or SVG file also keeps its name, and the summary lists it under `images_without_extension` with its address, its stored path and the page it is for: open the file, and upload it again in a format the site can show. An image an earlier release stored without an extension keeps its name too, so that the entries using it still find it, and is listed the same way each time it is imported again. To give it an extension, rename the file in the Control Panel; an import after that stores the image a second time unless the new name is the old one with the extension added and the asset still records its address.

**A YouTube or Vimeo video in a raw `iframe` becomes a video set.** The importer treats it as it treats a WordPress embed block, in page text and in a Custom HTML block alike. The video keeps its place among the text. One inside a list, a heading or a quote comes right after it. The `iframe`'s title becomes the video's caption, unless it only names the player, and a private Vimeo video keeps its access code. An `iframe` of any other site, such as a map or a playlist, is not imported, and neither is a video in a field that takes none, such as a person's biography or a form message. The run's summary lists each one under `iframes_not_imported`, with its address, the page it is on and the reason, so that an editor can add it by hand.

**A quote typed in the Classic editor becomes a quote.** A `<blockquote>` outside a Quote block is imported as that block is, and a `<cite>` at its end becomes the author. It stays ordinary text where the field takes no quote, and when it holds a heading, a list, a picture, a table or more than one `<cite>`. A Quote block that holds a heading, a list, a picture or a table is imported as ordinary text too, so that none of it is lost.

**Blocks inside a Group, Columns, Details, Media & Text or Cover block import as they do outside one.** A picture, table, video or quote in one of them keeps its place among the text. The container itself is not imported, so its columns, colors and background are not either. The title of a Details block becomes a heading, and the picture of a Media & Text or Cover block comes ahead of its text.

**A picture that is a link stays one.** The address goes into the **Picture Link** field of the picture's set, and **opens in a new window** is kept. A link to a page that is imported as well points to its entry. A link that only opens the picture itself, at another size or on its own page, is not kept. This needs a version of `uams-web/aether-page-builder` whose picture set has the field. Without it the picture is imported without its link, and `picture_links_not_kept` names the page and the address.

The alternative text of the picture names the link. A picture without one takes the name from the link's label, or else from the picture's or the link's title. When there is none of these, `picture_links_without_name` names the page and the address, and the site shows the picture without its link until someone adds alternative text or a description in the Control Panel.

**A Gallery block becomes one gallery with its pictures in order**, on a page, in a section and in a post, in both forms WordPress has saved it in. The links from its pictures to their full-size files are not kept. A picture that cannot be imported is left out of the gallery and listed under `images_not_imported`. When only one picture is left, it is stored as a picture, since a gallery needs two.

**A picture left out of an entry is listed in the run's summary.** `images_not_imported` names the page, the picture's address and the reason, one line for each picture. `videos_not_imported` names the page and the address of a video file played by a `<video>` element, which is not imported.

**An image's WordPress hotspot becomes its focal point.** The My Eyes Are Up Here plugin marks the point of an image that has to stay in view when the image is cropped, in the attachment's `faces` and `hotspots` values. The importer saves the middle of the marked points as the asset's focal point (`focus`), for portraits, featured images and images in page content alike. An image without a mark, or without a recorded width and height, gets no focal point, so Statamic crops it around its center. A file that is not a JPEG, PNG, GIF, WebP or AVIF image gets none either. A focal point the asset already has is kept on every later run, whether an editor or an earlier import set it, so a hotspot moved in WordPress afterward does not move it. The exception is a focal point at the exact center without zoom (`50-50-1`), which counts as none: set that in Statamic to take the point from WordPress on the next run.

**A stored file is found again by its address.** The name of an imported file starts with the year and month of its upload, such as `2023-12-scan.jpg`. An address outside the WordPress upload folders has no month, so its name starts with the month of its first import. Statamic also replaces some characters in a name, such as spaces and accented letters. In both cases, a later import looks for a file with a matching name that records the same address (`original_wordpress_url`), whatever the month, and follows the overwrite setting for that file. Another file with the same name is left alone. If several files record the address, the import uses the oldest one without a number at the end of its name, and it does not remove the others.

**An image or file keeps the title WordPress has for it.** The title and the address of its WordPress page are written each time the asset is imported, whether an entry uses it as its image, its text contains it, or a link names it by its address. When the export has no title for it, the one the site gives the file stays, such as its file name. With v0.61.0 or earlier, importing a second content type that used the same file could replace its title; an import with a later version that overwrites existing assets corrects it.

**Overwriting an asset replaces its file in place.** The asset keeps its path and ID, so every entry that uses it still does, and it is never deleted first. Its details are written again from the import: a title, alt text or a caption added by hand does not survive. Its focal point is kept. Details the site itself reads from the new file as it is stored are kept, unless the import supplies its own. Details the same run already wrote, for an image imported both as a featured image and in a post body, are kept. If the download fails, the file cannot be written, or a download meant for an image is not one, the asset stays as it was and the URL is listed with the run's failed assets.

**Overwriting a term or an entry built from a term** keeps the item, so its ID and every link to it still work, and replaces what it holds with what the import writes. Anything added or edited by hand in Statamic is lost: a description, an image, a value WordPress leaves blank, or an unpublished state. The item keeps its slug, and an entry keeps its blueprint. A collection tree of entries built from terms is rebuilt from WordPress.

**Overwriting a building or parking facility keeps what WordPress has no value for.** Each field WordPress holds a value for is replaced whole, an address included, and the entry is published. Every other field stays as it is: entrances, pedestrian exits, a brand organization, or an address, photo or subtype that WordPress leaves blank. So a value removed in WordPress on purpose has to be removed on the site too. A division of a building whose term names parking has its own parking link cleared, because it inherits its building's.

**Overwriting a location keeps its facility when WordPress names no building.** The location's `facility`, its answer to whether it is in one (`facility_query`) and its floor (`facility_level`) then stay as they are, so a facility linked by hand survives every later import. WordPress names no building when the location has no `building` term or has the one that means none (`_none`). When it does name one, that building replaces the link, and its answer and floor come from WordPress. If the building has no entry, the run lists it under `location_values_not_imported` and the link stays. A child location that takes its building from its parent keeps a link of its own only while WordPress names no building for it. So a building removed from a location in WordPress has to be removed on the site too.

**Skipping** leaves an existing one as it is. New ones are still created. A skipped page, area of expertise or location keeps its place in the tree too, including one moved by hand in Statamic, on a run that carries every page as well as on one that carries a few. It moves only when its WordPress parent changed since the last import, and its content is still left alone.

**A run that carries only some pages leaves the rest of the page tree alone.** A page the export does not hold keeps its address and its place among its siblings. This covers a WXR file with a few pages in it and a `--modified-after` run, and it is the same for areas of expertise and locations.

- A new page goes under its WordPress parent, including a parent an earlier run imported, after the pages already there. A page whose parent is not on the site goes to the top level.
- A page the run carries again moves when its WordPress parent changed since the last import, and otherwise keeps its place, including one moved by hand in Statamic. When its WordPress parent is not on the site, or is now below it in the tree, it keeps the parent it has and the run's summary lists it as `saved_parent_kept`.
- The home page stays the home page unless the run carries the WordPress site's front page, which then takes its place.
- An entry imported before the importer recorded WordPress parents keeps its place on its next import. When WordPress has it under a different parent, the run's summary lists it as `saved_parent_kept`, because nothing shows whether it was moved in Statamic or in WordPress. Move it by hand if WordPress is right; later imports compare against the parent recorded on this one.
- A run that overwrites every page in the tree rebuilds it in WordPress order, and a page moved by hand goes back under its WordPress parent.

**Creating an additional term** makes a second term beside an existing one. It does not apply to entries built from terms or to facilities, because the content that uses them finds them by slug and would never use the copy, so that answer leaves an existing one as it is.

## Collections, globals and taxonomies enabled for the site

The importer enables a collection, global set or taxonomy for the selected site when the content needs it. For example:

| Enabled | When |
| --- | --- |
| `people_group` | `uamspeople` imports, or pages using `show-people` shortcodes |
| `region` and `location_type` | Pages with Find-a-Doc blocks |
| `logos_item_categories` | Pages with logo list blocks |

**Some collections stay on the default site.** `people`, `points_of_interest` and the lookups the importer only reads (`organizations`, `recognition_lists`, `patient_types`, `geographic_locations`, `lookup_options`) hold network-wide data, so they belong to the default site whatever site the run targets. The importer writes providers, people showcase and team showcase posts and the building and parking facilities there, looks entries up there, and never adds the run's site to these collections.

## Safeguards

Before import, the command warns about content patterns that usually need review by hand, and you choose whether to continue:

- Classic editor content (no Gutenberg block wrappers)
- WordPress Row blocks
- WordPress Details blocks
- WordPress Freeform blocks
- MinervaKB entries without required topic assignments

An unattended run answers with `--unsupported-content` ([Command reference](Command-reference.md#options)).

**Find-a-Doc posts import only from the network's root site.** The `location`, `provider`, `condition`, `treatment`, `expertise` and `clinical-resource` post types belong to the uamshealth.com root site. An export from any other site, whether a WXR file or the migration API, imports none of them: the run says so, and names each post it skipped, with its site, post type, post id and title, on screen and in the warning summary (`find_a_doc_posts_on_subsite`). The root is the site whose `base_blog_url` matches the export's `base_site_url`.

**Lines in rich text stay on their own lines.** Text that WordPress holds in separate `<div>`s, such as directions or a transcript, is imported with a line break between the lines.

**Centered text, lead text, resized headings and the red alert box keep their look.** A heading or paragraph that WordPress centers, by a class or by a style, is imported with the `centered` attribute of the site's text field, and a paragraph with the larger `lead` text, on itself or on a `<span>` around all of its text, with the `lead` attribute. A heading with a class that prints it in the size of another level, such as `h5` on an `<h4>`, keeps its level and gets that class in the `size` attribute. A line of text in WordPress's red alert box (the classes `alert` and `alert-danger`) is a paragraph with the `alert` attribute; an alert box in another color, or one around several paragraphs, is imported as plain text. Lead text on only a part of a paragraph is not kept, and neither is the alignment of a table's cells, since the table's field holds no alignment. The attributes have to be in the site's `config/statamic/bard_texstyle.php`: one that is not there is not written.

**A picture keeps the width WordPress prints it at.** The importer reads the width in pixels from the picture's style, else from its `width` attribute, else from the file name of a smaller copy (`-300x200`), and writes it to the `width` field of the image set. A width in percent is not kept. Without that field in the site's image set, which comes from `aether-page-builder`, no width is written and a picture takes the space it gets.

**A condition or treatment keeps what its WordPress page prints beside the text.** The fields come from `aether-clinical`:

- The YouTube address goes into `video_url`, and the podcast topic into `podcast_topic_name_uams_health_talk`.
- The clinical trials switch turns on `clinical_trials`. Where it is off in WordPress, the field stays empty.
- The MedlinePlus code goes into `medline_code_type` and `medline_code_id`, only where WordPress has both a type and a code.
- Each call to action bar becomes a bar of `cta`. The field holds two; more than that are imported and named in the run's summary.

A field the site's blueprint does not have is not written. The run's summary names each value that had no field to go to. Embed codes are not imported.

**A table that WordPress centers stays centered.** When every cell with text below the header row is centered, by a class, a style or an `align` attribute on the cell, its row, its section or the table, the importer switches on the table set's `center_cells` field, which comes from `aether-tables`. That field centers all cells, so a table that centers only some of them is imported without it and named in the run's summary with the address of its WordPress page (`table_partly_centered`).

**An imported picture shows no credit, as on WordPress.** Where the site's image set and gallery block have the `display_media_credit` switch, which comes from `aether-page-builder`, the importer writes it as off on every picture and gallery. The switch is on for a new picture, so without a written value the credit would appear once an editor saves the page. To show a credit, turn the switch on for that picture.

**The page content of an area of expertise goes into the entry's Content field.** It is plain rich text: its headings keep the level they have in WordPress, and its images, tables, videos and quotes come along. Rich text cannot hold a page builder block, such as a call-to-action bar, an RSS feed or a LiveWhale widget, so each one is left out and named in the run's summary with the address of its WordPress page (`expertise_values_not_imported`). Text written inside such a block is kept.

The page builder of an area of expertise is left to editors. Earlier versions put the page content there. Importing such an area again with **Overwrite matching files** writes its text to the Content field and takes out the rows the earlier import wrote: the text under the area's hidden title, and each block with the same type and heading as one in WordPress. Every other row stays, in order, and the run says how many it kept (`expertise_values_to_check`). The Content field needs a version of `aether-clinical` that has it on the area of expertise blueprint; without it, the run reports each area whose text does not show.

**The page content of a condition or a treatment goes into the entry's page builder.** Block and classic content both convert, into one row. An ACF block in the content, such as a call-to-action bar or a side-by-side image and text, becomes a row of its own, as it does on a page, and the content before and after it keeps its place in rows of its own. The heading of a row of content is the entry's title, hidden on the page and read by screen readers, and headings inside the content move down a level. An empty body adds no row. The run names an ACF block that could not be imported, and reports content that converts to nothing. Both need `aether-clinical` v0.15.0 or later, which added their page builder field.

**A post's author becomes its writer when one person has the same email address.** The importer takes the author's email address from the export and looks for it in the UAMS email address (`uams_email`) of the `people` entries, whatever its case. So create the people who write a site's posts before importing its posts.

- One match goes in the post's **Writer** field. No other creator field is filled. A post that hides its author in WordPress (`post_hide_author`) still hides its creator information.
- With no match, or with more than one, the post credits no one. The run's summary names each such author once under `post_authors_not_credited`, with the WordPress user ID, the reason and the number of posts. It never shows an email address. Add or correct the person, then import the posts again with **Overwrite matching files**.
- A post by a shared account, such as an office mailbox, credits no one and has **Hide Creator Information** on, whatever WordPress says. The site lists those accounts in its own configuration: see [Configuration](Command-reference.md#configuration).
- A post that already credits someone, in any creator field, keeps its creators on a later import. This includes a writer an earlier import filled in: to have the importer match the author again, empty the post's creator fields first.

**A side-by-side block with a paragraph and a button becomes Paragraph and button.** WordPress uses one layout, body only, for a paragraph with or without a button; Statamic has two, and **Paragraph only** shows no button. The import chooses **Paragraph and button** when the button has text and an address, and **Paragraph only** otherwise. A paragraph beside a button has a 359-character limit in Statamic, against 449 without one: longer text is imported whole and reported (`side_by_side_over_character_limit`).

## What a run does, in order

1. Validates the export path.
2. Scans the export and shows the content types found, with counts.
3. Asks for the target site and content type, and applies the site's Departmental News Hub designation (`department_organization` in `uams_multisite_settings`) where this package records one.
4. Uses the default destination, or asks for one.
5. Asks for the overwrite choices that apply (entries, assets, tables, redirects).
6. Imports the content and its assets.
7. Validates and enables the taxonomies and site configuration the content needs.
8. Builds collection trees where needed.
9. Offers to import another content type from the same export.
10. After the run, when it imported `location` entries, the region backfill is yours to run, not the command's: see [After a location import: derive the regions](#after-a-location-import-derive-the-regions).
11. After the run, a full link scan is yours to run too: see [The bulk write mark, and scanning links afterwards](#the-bulk-write-mark-and-scanning-links-afterwards).

When you answer **no** to importing more content types, the command finalizes: it clears the Stache, runs deferred work (including navigation import where it applies), designates the site's news page, optionally measures the change in codebase file size (`WORDPRESS_IMPORT_MEASURE_FILESIZE`), clears the relevant caches, shows the warnings it collected, and completes.

**The news page** (`department_hub_page` in `uams_multisite_settings`) is the page WordPress uses as its posts page, read from the migration API's options endpoint. The run designates it only when it imported pages, and moves that page onto the `department_hub` blueprint where the `pages` collection has one. When the posts page changes, the page the site named before leaves that blueprint: nothing records the blueprint it had, so it goes back to the one the page importer would choose, `landing_page` for a page built from blocks and `basic_page` otherwise, and the run says so. Check that page in the Control Panel if an editor had given it another blueprint. A run that reads a WXR file cannot see the posts page, so it leaves the designation as it is and says so.

**The parking facilities** are the Find-a-Doc `parking` terms, read from the migration API and written to `parking_facility` entries in the `points_of_interest` collection. The collection is `points_of_interest` from `uams-web/aether-campus` v0.7.0; it was `facilities` before, and a host on an earlier release needs that release first. Every run that reads the migration API and finishes its import asks for them, whatever content types it imported, and writes them to the default site, whatever site the run targets; a site that does not serve the `parking` taxonomy is skipped without a message. A term updates the entry with the same slug, or failing that the one parking entry with the same title that no other term holds, and otherwise becomes a new entry. What happens to an existing entry is your answer about existing terms (see [Overwrite choices](#overwrite-choices)): overwriting replaces each value WordPress holds and keeps the rest, and the other answers leave it as it is. An entry no term names is left alone either way. The run prints how many entries it created, updated and left unchanged, and names, on screen and in the warning summary, each term it could not write, each region that matches no `regions` term, and each term carrying a photo, which is not imported. The "None / Building-Adjacent Parking" term names no facility and is skipped.

**The building facilities** are the Find-a-Doc `building` terms, read from the migration API right after the parking facilities and written to the `points_of_interest` collection on the same terms: matched by slug, then by title among the building entries, and created otherwise, as a `building_complex` entry when WordPress calls the building a complex and a `building` entry when not. A matched entry keeps its blueprint, so a Building Division stays one and keeps inheriting its building's parking. A building naming a parking term links to that term's entry and turns `parking_query` on; one naming "None / Building-Adjacent Parking" turns `parking_query` on and links to none. The "None" building term names no building and is skipped. The imported buildings take their place in the collection's tree under their WordPress parent, and each imported parking entry goes under the lowest building that every building naming it sits in or under. When WordPress names no place above a building, no building names a parking entry, or the buildings naming it share none, the entry keeps the place it has, and a new one goes to the top level; every other entry keeps its place, and so does an existing one you chose not to overwrite. When the parking terms cannot be read, or the one a building names was not written, the building keeps the parking link it has. A subtype the entry's blueprint does not offer is not written, and the entry keeps the subtype it has. On a run with media, a building's photo is imported into the entry's `photo` field the way a location's images are, and the run names the buildings whose photo it imported. A photo is not imported on a run without media, on a run given `--content-type` (which reads only the attachments its content refers to), when the export does not carry the attachment, or when the entry's blueprint has no `photo` field, such as a Building Division: the run names it, and the entry keeps the photo it already has. A building with no photo in WordPress keeps the one its entry has. Besides what the parking import names, the run names each subtype the entry's blueprint does not offer, each parking term with no entry to link to, and each brand organization, which is not imported.

**A facility's address** goes into the entry's `address` field, which needs the `uams-web/aether-campus` release that replaced the separate street address, city, state and ZIP fields. On a site with an earlier release the address is not written. Only the parts WordPress holds are written, with the state under `state_province_region`, as the Control Panel saves it. A parking entry on the Parking Division blueprint takes only the street line, because it inherits the city, state and ZIP from its facility. The import also answers whether the area has its own street address: yes when WordPress holds a street, and no when neither WordPress nor the entry holds one, so that the area shows its facility's street. A street kept on the entry stays on, unless an editor turned it off. Overwriting an entry that still holds the four old fields removes them.

**Dates are read as Central time.** WordPress records a post's publish and modified times in the site's local time, which on the UAMS sites is Central. The import reads them that way and stores the same moment in UTC, so an entry's date, its `updated_at` and a scheduled item's date match what WordPress showed. A scheduled post's `publish_at` comes from WordPress's own UTC time where it has one. Entries imported by a release before this change are 5 or 6 hours early; overwriting them corrects the dates, and skipping them does not.

The per-step scans, the streaming parser and the completion order are described in the [technical reference](https://github.com/UAMS-Web/aether-wordpress-importer/blob/main/docs/technical-reference.md).

## The bulk write mark, and scanning links afterwards

While `statamic:import:wordpress` runs, it marks its own process as a bulk write: `Context::getHidden('bulk_write')` is `true` in Laravel's context, and the mark is removed when the command ends, whether it succeeds or fails. Entries are still saved with their events. A host application may read the mark to skip work meant for an editor saving one entry, such as scanning that entry's links. Laravel also carries the mark into a job queued during the import. A save in the Control Panel is not marked.

A host application that skips its link scan this way has not checked the imported links. Once the import has finished, run its full link scan to report on them; in `uams-statamic` that is `php artisan link-health:scan`.

## After a location import: derive the regions

The importer sets a location's `regions` only from its WordPress `region` term, matched to an existing `regions` term. A location with no such term is left without a region, and the host application derives one from the location's `map` coordinate. It does not do that while the entry is saved: an `EntrySaved` listener queues a `BackfillLocationRegion` job, and the region is written when that job runs. Right after an import, then, a location can still have no region. Nothing in the import reads a location's region, so the run itself is unaffected; a check or export made after it is not.

Once the import has finished, run these in the host application you imported into:

1. `php artisan content:backfill-location-regions` queues a job for each location that has a map coordinate and no region. It does the same check the listener does, so it also catches a job the queue lost.
2. `php -d memory_limit=4G artisan queue:work --stop-when-empty --memory=2048` runs the queued jobs and exits. Skip it when `QUEUE_CONNECTION` is `sync`: each job then runs as soon as it is queued. The worker stops as soon as it uses more than its `--memory` value, which is 128 MB unless you set it, and loading a full site's content passes that during the first job. Read the last message it prints:
   - `Worker STOPPED Queue empty`: every queued job has run.
   - `Worker STOPPED Memory limit exceeded`: jobs are still waiting. Run the command again, with a higher `--memory` value if it stops the same way.
3. `php artisan content:backfill-location-regions --dry-run` lists the locations still without a region and queues nothing. Each one left has one of three reasons: the worker in step 2 stopped before the queue was empty, the coordinate falls in no region, or the job failed, which the application log records as `BackfillLocationRegion: failed to backfill region`.

## A page on the marketing template

A page on one of three WordPress templates, `templates/modules.php`, `templates/page_landing.php` and `templates/marketing.php`, becomes a `landing_page` entry. The marketing template removes the primary menu and the list of child pages in WordPress, so its pages import with **Hide Primary Navigation** (`hide_primary_nav` in `header_marketing_landing_page`) and **Hide Related Page Menu (Children)** (`hide_child_menu`) switched on, whatever the page's own child menu option says. Overwriting a page that has left the template clears both.

## Values that name their organization

Matching a location's or provider's organizations reads the entry's role, slug and title. Some WordPress values cannot be matched that way, so each names one `organizations` entry by its ID:

| WordPress value | Entry ID |
| --- | --- |
| `service_line` `college-of-medicine` | `f26c8fc0-1674-5eb9-ba0c-818c78c6297b` |
| `brand_organization` `dhs` | `ae6d806b-00b3-4d00-99e9-94659b6a3221` |
| `brand_organization` `baptist-health` | `da29bc86-b61a-4d0b-8f29-7d74aca834df` |
| `service_line` `kids-first`, `family-treatment-program`, `dietitians` and five `department-of-...` terms (#1058, #1059, #1061) | one `program`, `department_academic` or `department_institutional` entry each, listed in `PinnedOrganizations` and in the decision log |
| `service_line` `section-of-...`, the 23 sections of the Department of Pediatrics | one `division_academic` section entry each, listed in `PinnedOrganizations` and in the decision log |

The `service_line` values apply to a location's service lines, a provider's service line and a clinical leadership title; the two brands apply to a location's third-party brand. Where the site has no entry with that ID, the value is matched as any other, and reported when nothing matches.

**College of Medicine has the `college` role**, so the import links it but the Control Panel's service-line picker does not offer it. An editor who removes it cannot select it again there.

## A location's state

A WordPress location's state (`location_state`) imports into the state of the location's `address`. Find-a-Doc's field has the default value `AR`, so WordPress prints `AR` for a location that never had a state saved. Such a location gets `AR` too, when some other part of its address is filled. A state that was saved blank stays blank.

## A location's Press Ganey IDs

A WordPress location's **Press Ganey Location ID(s)** (`location_press_ganey_ids`, a repeater of `location_press_ganey_id_item` values) import into the location entry's `press_ganey_id` list, one row per ID, in WordPress order and as written. This works the same for a WXR file and the migration API. A location with no ID writes nothing to the field.

**Overwriting replaces the IDs on the entry.** When you overwrite a location, its `press_ganey_id` list becomes the IDs WordPress holds, and is cleared when WordPress holds none, as every other field the import writes is. IDs entered in the Control Panel do not survive: enter them in WordPress, or skip the location rather than overwrite it.

## How providers qualify at a location

A WordPress location's **How can providers here qualify?** choice (`provider_qualification`) imports into the location entry's field of the same name, with the value unchanged: `usual_rules`, `every_provider` or `treatment_team`. A location with no stored choice gets `usual_rules`. So does one holding any other value, which the run reports.

**Overwriting replaces the choice on the entry**, as it does every other field the import writes. A choice a Super Admin made in the Control Panel does not survive: make it in WordPress, or skip the location rather than overwrite it.

## A provider's employment fields

A provider that is published in WordPress imports as a regular UAMS employee, with or without a Workday ID. A clinical profile requires all three values:

| Field | Value written |
| --- | --- |
| `uams_worker_query` | true |
| `uams_worker_subtype` | `employee` |
| `uams_employee_subtype` | `regular` |

These are starting values. Workday corrects them later, and importing the provider again keeps what a published entry already stores in these fields.

A provider with any other status in WordPress gets no employee subtype from the import. Its other two fields come from its Workday IDs and its resident setting, and an inactive provider is never marked as a UAMS worker.

## A provider's clinical role and patient care

A provider that is published in WordPress imports with `clinical_role_query` and `direct_patient_care_query` set to true, whatever its appointment, treatment team and trainee settings say. A clinical profile requires both, and WordPress has no field for either. Trainees are included, and the profile rules leave most of them out by `trainee_type`. Importing the provider again writes both values again, so an answer of no set in the Control Panel is replaced.

A provider with any other status gets the two values only when it takes individual appointments or is a treatment team member.

## Where a provider's terms are read from

WordPress shows a provider's clinical title, boards, professional associations, recognitions and Google Business Profile categories from the terms attached to the post. The import reads each from the field's stored value, which keeps the order an editor chose. When the field has no stored value, the import reads the attached terms instead. A provider's languages, degrees, patient types, hospital affiliations and service line come from the stored value only, as they do in WordPress.

## A provider's professional memberships

Each professional association a provider has in WordPress (`physician_associations`) imports as one row in **Professional Memberships** (`member_of`), when `membership_organizations` has a matching term. WordPress records no level, so a new row gets the level `member`.

Importing the provider again keeps the row for each organization WordPress still names, with the level an editor chose. A row for an organization WordPress does not name is removed, except on an entry made by hand for the provider, which keeps all its rows. Memberships stored as a plain list by an earlier importer become rows.

## Podcast speaker mappings from providers

When a provider has a podcast guest name in WordPress (`physician_podcast_name`), the import also adds a row to the podcast speaker mappings, the global set `uams-web/aether-media-embeds` reads to credit an episode's speakers. The row holds the name as entered in WordPress, is set to *People entry*, and points to the imported person. Several names separated by semicolons get one row each; a comma is part of a name.

The rows are written once, after the last provider of the run is saved, for providers in every status. A provider the run skips adds none. If the run stops before that, no rows are written; import the providers again with **Overwrite matching files** to add them.

| A row with the same name | What the import does |
| --- | --- |
| None | Adds one after the rows already there |
| *Not yet mapped* | Sets it to the imported person |
| *People entry* | Keeps it; when it points to somebody else, the summary lists the provider under `provider_values_to_check` |
| *No entry expected* | Keeps it |

Two providers with the same guest name are the usual reason for that report: the first one imported keeps the row. Rows for other names, and the order of the rows, are kept.

The global set and its site come from the `uams_health_talk.speaker_mappings` configuration of `uams-web/aether-media-embeds`. When that add-on or the global set is missing, the providers still import and the summary says why under `podcast_speaker_mappings_not_written`. A `--verify` run prints how many rows it would add and changes none.

## Two types with their own flow

- [Importing navigation menus](Importing-navigation-menus.md): `nav_menu_item`.
- [Importing MinervaKB articles](Importing-MinervaKB-articles.md): `kb`.
