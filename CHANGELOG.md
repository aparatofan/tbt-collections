# Changelog

## 0.3.0 (28 Nov 2026) — collections as courses

- **One collection per lesson.** The lesson editor's checkbox box is replaced by a **Collection** box (side) with radio buttons: every collection with its lesson count, plus "— none —". In the block editor the core taxonomy panel is hidden and the same box shows in the meta-box area.
- **Guard on every other path.** Bulk Edit, Quick Edit, REST and code: a write that would leave a lesson in more than one collection is undone and the user sees, once, `TBT Collections: "{lesson}" is already in "{collection}". A lesson can be in one collection only — remove it from there first.` (one line per refused lesson). WordPress's Bulk Edit can only add collections, never remove them; use Remove on the collection screen or "— none —" in the lesson editor.
- **Manual lesson order.** Posts → Collections → Edit: new section **Lessons in this collection** — drag to reorder, Remove takes a lesson out, saved with Update. Stored in term meta `tbtcol_order` (array of post IDs). A lesson that joins a collection by any path goes to the end; one that leaves (or is deleted) is dropped.
- **Collections list:** core "Count" column replaced by **Lessons** (published / total). A **Course** column appears when another plugin fills the `tbtcol_course_column` filter (TBT Access 0.6.0).
- **Public API** (used by TBT Access):
  - `tbtcol_lessons( int $term_id, string $status = 'publish' ): int[]` — ordered lesson IDs (`'any'` = every status but trash).
  - `tbtcol_post_collection( int $post_id ): ?WP_Term` — the lesson's collection or null.
- **Clean-up:** activation no longer seeds "Learn from TED"; it only registers the taxonomy and flushes rewrite rules.
- `[tbtcol_count]` unchanged.

## 0.2.0

- `[tbtcol_count]` lesson counter.

## 0.1.0

- `tbt_collection` taxonomy for lessons, archive at `/collection/{slug}/`, Posts list filter.
