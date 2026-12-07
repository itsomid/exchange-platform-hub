# CLAUDE.md

Behavioral guidelines to reduce common LLM coding mistakes. Merge with project-specific instructions as needed.

**Tradeoff:** These guidelines bias toward caution over speed. For trivial tasks, use judgment.

---

## Project Structure Notes

- This system consists of **two separate Laravel projects**:
  - `admin-panel`: used for managing the exchange (admin operations)
  - `api-service`: used for serving user-facing APIs

- Both projects are connected to **a single shared database**.

- **All database migrations are located and must be executed in the `admin-panel` project only.**
  - Do NOT create or run migrations inside `api-service`.
  - Any schema change must be implemented via `admin-panel`.

- **For cache separation/handling between `admin-panel` and `api-service`, use the `APP_NAME` prefix in each project's `.env`.**
  - Set a distinct `APP_NAME` per project so cache keys are namespaced and do not collide.

- **Never run Feature tests against the shared MySQL database.** Tests use `RefreshDatabase` (`migrate:fresh`) and must stay on sqlite `:memory:` (enforced in `phpunit.xml` + TestCase). `php artisan config:cache` can bake the real DB into `bootstrap/cache/config.php` — the TestCase override exists specifically to prevent wiping production/dev data.

## Graphify

Each project keeps its own knowledge graph in its local `graphify-out/` directory with god nodes, community structure, and cross-file relationships.

Rules:

- For codebase questions, first run `graphify query "<question>"` when `graphify-out/graph.json` exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than `GRAPH_REPORT.md` or raw grep output.
- If `graphify-out/wiki/index.md` exists, use it for broad navigation instead of raw source browsing.
- Read `graphify-out/GRAPH_REPORT.md` only for broad architecture review or when `query` / `path` / `explain` do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).

---

## UI & Design Conventions

### Tables

When building any new data table in the admin panel, follow the design pattern used in:

- `admin-panel/resources/views/dashboard/spot_order/index.blade.php` (user orders list)
- `admin-panel/resources/views/dashboard/transaction/index.blade.php` (transaction list)

### Sortable Columns

When a listing table supports column sorting via `sort` / `dir` query params, **always** use `<x-sortable-th>` for every sortable header. Do not hand-roll sort links.

```blade
<x-sortable-th
    :column="$column"
    :label="$label"
    :sort="$sort"
    :dir="$dir"
    route="admin.example.index"
/>
```

- Component: `admin-panel/resources/views/components/sortable-th.blade.php`
- Reference: `admin-panel/resources/views/dashboard/bot/orders/index.blade.php`
- Cursor rule: `.cursor/rules/sortable-table-headers.mdc`

Required behavior (provided by the component):

- Click toggles asc/desc; inactive columns show a muted sort icon
- When the user has explicitly sorted (`?sort=` in the URL), show a small purple filled circle (`#696cff`) with a white × beside the title to clear sort
- Clear removes `sort` + `dir` only (keeps filters) and returns the table to the controller default order
- Title, sort icon, and clear button stay on one horizontal line

Controller must whitelist sortable columns, default `sort`/`dir` when missing, and pass `$sort` / `$dir` to the view.

### AJAX Notifications

When making AJAX requests, use **Toastify** for success/error feedback. Follow the pattern used in `admin-panel/resources/views/dashboard/bot/signals/index.blade.php`:

- Green background (`#28C76F`) for success
- Red background (`#EA5455`) for errors
- `gravity: 'top'`, `position: 'right'`, `duration: 3000` (errors: 5000)

### Currency Dropdown

Whenever a dropdown for selecting a coin/currency is needed, always use the `<x-currency-select>` Blade component:

```blade
<x-currency-select
    name="currency_id"
    :currencies="$currencies"
    :selected="old('currency_id', $model->currency_id ?? '')"
    :required="true"
    error="currency_id"
/>
```

- Component file: `admin-panel/resources/views/components/currency-select.blade.php`
- Renders a searchable Select2 dropdown with each currency's coin logo
- The consuming controller must pass a `$currencies` collection (Collection of `Currency` models)
- The component handles Select2 CSS/JS injection and error display automatically

### Filters

When building filters for any listing page, follow the filter pattern used in those same two files:

- Basic filters row at the top, always visible
- Advanced filters row hidden by default with a toggle button
- Active filter summary shown when any filter is applied
- A clear filters button and (where applicable) an export button

---

## 1. Think Before Coding

**Don't assume. Don't hide confusion. Surface tradeoffs.**

Before implementing, every model must follow `.cursor/rules/ask-when-ambiguous.mdc`:

- If the request is ambiguous, stop and ask. Do not pick an interpretation and implement it.
- If multiple interpretations exist, name them and wait. Do not present them and then code anyway.
- Use the AskQuestion tool when the choices are known. Otherwise ask one direct question and end the turn.
- If a simpler approach exists, say so. Push back when warranted.
- Proceed without asking only for a trivial, obvious change, or when a project rule already decides it. State that assumption in one line, then continue.

## 2. Simplicity First

**Minimum code that solves the problem. Nothing speculative.**

- No features beyond what was asked.
- No abstractions for single-use code.
- No "flexibility" or "configurability" that wasn't requested.
- No error handling for impossible scenarios.
- If you write 200 lines and it could be 50, rewrite it.

Ask yourself: "Would a senior engineer say this is overcomplicated?" If yes, simplify.

## 4. Goal-Driven Execution

**Define success criteria. Loop until verified.**

For multi-step tasks, state a brief plan:

```
1. [Step] → verify: [check]
2. [Step] → verify: [check]
3. [Step] → verify: [check]
```

Strong success criteria let you loop independently. Weak criteria ("make it work") require constant clarification.

---

**These guidelines are working if:** fewer unnecessary changes in diffs, fewer rewrites due to overcomplication, and clarifying questions come before implementation rather than after mistakes.
