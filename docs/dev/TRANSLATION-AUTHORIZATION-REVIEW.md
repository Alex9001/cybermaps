# Translation group authorization read review

The user explicitly approved a narrow exception for one line-scoped annotation
on `TranslationRegistry::get_group_members_fresh()` covering
`WordPress.DB.DirectDatabaseQuery.DirectQuery` and
`WordPress.DB.DirectDatabaseQuery.NoCaching`. This exception does not suppress
`PreparedSQL`, input validation, nonce, or output checks, and it does not waive
the official Plugin Check zero-findings requirement. The function-scoped entry
in `docs/dev/security-reviews.json` binds the exact annotation and function body
to this review.

## Why a direct uncached query is required

WordPress provides no Core API for plugin-owned custom tables. Cybermaps stores
network-wide translation relationships in `{$wpdb->base_prefix}cybermaps_translations`,
a shipped custom table whose unique `(site_id, item_id, item_type)` key and
monotonic schema are preserved across upgrades (`8.1.2 -> 8.1.3`).

`TranslationRegistry::get_group_members_fresh()` executes one prepared read:

```sql
SELECT site_id, item_id, lang_code
FROM %i
WHERE group_id = %d
    AND item_type = %s
    AND site_id > 0
    AND item_id > 0
ORDER BY id ASC
```

The table name is constructed solely from `$wpdb->base_prefix . 'cybermaps_translations'`
and bound via `%i`; `$group_id` is a validated positive integer bound via `%d`;
`$object_type` is normalized through `translation_type()` and bound via `%s`.
Neither warning flags unsafe SQL interpolation (`PreparedSQL` produces zero
findings).

Caching this read is inappropriate for both correctness and Plugin Check:

1. WPCS `DirectDatabaseQuerySniff` emits `DirectQuery` independently of object
   caching; adding `wp_cache_*` cannot clear `DirectQuery`.
2. Caching cross-site group membership risks stale-cache authorization bypasses
   (including read-after-invalidation repopulation across sites in a network).
3. Reusing the public `get_translations()` read would break security: it reads
   from a 12-hour transient cache, caps SQL results at `LIMIT 100`, and omits
   rows with invalid language tags.
4. Reusing `get_group_site_ids()` would distort ordinary cache invalidation
   (`SELECT DISTINCT site_id`) and misrepresent its reviewed scope.

## Callers, failure contract, and scope of the guarantee

`TranslationRegistry::get_group_members_fresh()` is invoked by
`InternationalPanel::validate_new_assignment()` from both editor entry points:

- **Classic editor:** `InternationalPanel::save_meta_box_data()`, gated by
  POST, nonce verification, and `edit_post` capability on the target post.
- **Block editor (REST):** `InternationalPanel::handle_editor_update()`, gated
  by authenticated `edit_post` permission checks on the target post.

For any new assignment (`assign` to a group the current post does not already
belong to):

- An empty result or non-empty `$wpdb->last_error` returns `array()` and denies
  the assignment fail-closed (HTTP 404, zero writes).
- Every persisted member with positive `site_id` and `item_id` is evaluated,
  including rows beyond the 100-row public limit and rows whose `lang_code`
  normalizes to an empty string.
- On multisite, the caller must hold `manage_network` or `edit_post` on every
  existing member post on its owning site (`switch_to_blog` / `restore_current_blog`
  in `try/finally`).
- Duplicate normalized languages within the target group are rejected (HTTP 400).
- `create` ignores any client-supplied `group_id` and always creates a fresh
  group (`group_id = 0`). Existing local membership has an explicit early return
  so unchanged saves and local language updates continue to work.

Scope note: validation and persistence (`update_relationship()`) remain separate
database calls. The fresh read establishes authoritative membership at
validation time; serializing concurrent cross-site membership mutations through
commit is outside this point-release scope.

## Verification

- `tests/Core/TranslationRegistryTest.php` verifies type scoping, uncached fresh
  reads against stale public transients, invalid-language member retention, and
  membership beyond the 100-row public limit.
- `tests/Admin/InternationalPanelTest.php` verifies classic and REST rejection
  of unauthorized cross-site joins, partial site access, missing groups,
  duplicate normalized languages, `create` ignoring typed `group_id`, unchanged
  classic saves, and a connected real-registry regression covering warm public
  cache + 101st inaccessible invalid-language member + database read errors with
  zero writes.
- Exact-ZIP validation runs pinned WordPress Plugin Check 2.2.0 in both modes
  (zero findings) and live WordPress 7.1 / 7.1.5 single-site and multisite
  integration matrices.
