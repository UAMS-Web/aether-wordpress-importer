You want a WordPress menu in Statamic navigation. Menu items (`nav_menu_item`) have their own flow, because a menu links to content that has to be imported first.

## Steps

1. Import the pages and posts the menu links to, from the same export, before the menu. A link to a post type resolves to the imported Statamic entry, so an entry that does not exist yet cannot be linked.
2. Choose `nav_menu_item` as the content type. The command confirms the active primary menu context (in the UAMS themes, a theme label such as "White Bar" or "Primary Navigation Menu").
3. Choose the WordPress menu to import from the menus the export holds. Only items from that menu are imported (`category domain="nav_menu"`).
4. Finish the run. Navigation is imported during finalization, after you answer **no** to importing more content types.

**Warning:** the site's existing navigation is cleared before the menu is imported.

## Items whose target is not imported yet

A menu item that links to content not yet in Statamic is dropped, and the warning summary names it. Nothing is stored for it, so a later run does not add it on its own. Its child items are left out with it, at every depth, and the summary lists their WordPress item ids.

To get them back, import the later content types, then run the menu import again.

**Warning:** running the menu import again rebuilds `primary_navigation`, so hand edits to that menu are lost.

## What is carried across

| WordPress item | In Statamic |
| --- | --- |
| Custom URL (`_menu_item_type: custom`) | A link to the imported entry, or to the address, as [Custom links](#custom-links) says |
| Post type link (`_menu_item_type: post_type`) | A link to the imported entry |
| Taxonomy link (`_menu_item_type: taxonomy`) | Skipped |

Parent and child items and their order are kept (`_menu_item_menu_item_parent`). A collection the menu links into may be enabled on the site when linked entries exist.

## Custom links

A custom link is one typed by hand in WordPress. The root of the WordPress site stands for the root of the Statamic site the menu goes to. The Statamic site's path is read from its own configuration.

| Link typed in WordPress | In Statamic, on a site at `/health/` |
| --- | --- |
| The address of an imported page, from the root (`/clinic/`) or in full | A link to the entry |
| Any other address on the same WordPress site, from the root (`/provider/`) or in full | `/health/provider/`, with its query and fragment |
| An address that already starts with `/health/` | The same path, not doubled |
| Another site, `#section`, `mailto:` or `tel:` | As typed |
| A file under `wp-content`, or a WordPress sign-in or dashboard address | As typed |

- **A link to a condition or a service** holds its old address, such as `/health/condition/stroke/`. See [Links to conditions and services](Command-reference.md#links-to-conditions-and-services).
- **On a Statamic site at the root of its domain**, a link that has no imported entry stays as typed.
- **A link to an imported page with a query or a fragment** keeps an address, because a menu item that links to an entry cannot hold them.
- **On a network, a link typed from the root can lead to another site**, such as `/patients/`. It becomes `/health/patients/` too, and opens once that site is imported there.
- **When the WordPress site lives under a path**, that path is replaced: `/faculty/news/` from the site at `/faculty/` becomes `/health/news/`.

To correct a menu that is already imported, without importing it again, run [`statamic:import:link-imported-entries`](Command-reference.md#linking-imported-entries).

## Reference

- [Content types and destinations](Content-types-and-destinations.md): `nav_menu_item` goes to `primary_navigation`.
- The [technical reference](https://github.com/UAMS-Web/aether-wordpress-importer/blob/main/docs/technical-reference.md) covers `NavigationMenuSelector` and `NavigationMenuImporter`.
