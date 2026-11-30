# Phase 1 contracts (after wave 0-b)

Read with `docs/yafa-phase1-plan.md`. Wave 1 = A, B, C, D, H in parallel; wave 2 = E, F, G in parallel. All work in the same working tree.

## 1. Rules for every agent

- Edit only your files (section 4). Anything else: ask the lead. **Frozen** for everyone: `routes/dashboard.php`, `data/abilities.php`, migrations, `app/Models/{Record,User,ColumnProfile}.php`, `app/Policies/*`, `app/Support/ArabicText.php`, `app/Http/Controllers/Concerns/RecordColumnAccess.php`, `app/Console/Commands/StageReportCommand.php`, `app/Http/Controllers/{User,ColumnProfile,Branch}Controller.php`, `tests/TestCase.php`, `tests/Concerns/AssertsStubRoutes.php`, `tests/Feature/{Phase1Foundation,UserPermissions,UserColumnAccess,Example}Test.php`, `phpunit.xml`, `database/factories/*`, the Kuwaiti module, layouts except `nav`, `public/css/{style,admin-pages,datatableIndex,stickyTable*,kuwaiti}.css`, `CLAUDE.md`, this file.
- `operations-projects-db` is real data: no writes, no seeders, no tinker writes. Ignore `operations-projects-demo`.
- Tests: each agent uses its own database, so parallel runs do not lock each other:
  `mariadb -e "CREATE DATABASE \`operations-projects-a-test\`"`, then `mariadb-dump operations-projects-test | mariadb operations-projects-a-test` (copies schema and the `migrations` rows), then `DB_DATABASE=operations-projects-a-test php -d error_reporting=0 vendor/bin/phpunit`. Use `DatabaseTransactions` only.
- Put new tests in new files named after your feature. When you build a feature, delete your file in `tests/Feature/Stubs/`.
- The tree is shared: a failing test in someone else's file may be their work in progress. Report it, do not fix it.
- New CSS goes in your own file under `public/css/`, linked with `@push('styles')` from your own view or partial.
- No new composer/npm packages. Do not run Pint on existing files. No commit/push.

## 2. Server API (frozen signatures)

### `App\Models\Record`
- Constants: `STAGE_NEW|NOMINATION|DONE|REJECTED|ARCHIVED`, `STAGES` (key => Arabic label), `STAGE_ROUTES` (key => route name), `NOMINATION_SOURCES`, `SOURCE_SECRETARIAT`, `SOURCE_INSTITUTION`, `MANAGEMENT_STATUSES`, `MANAGEMENT_DECISIONS`, `FAMILY_BURDENS` (has `none`), `WORKFLOW_FIELDS`, `FINANCIAL_FIELDS`, `CONSENT_DISK`, `CONSENT_DIRECTORY`.
- Stages: `$r->stage`, `$r->stage_label`, `Record::query()->stage($key)`, `Record::stageSql($table = 'records')`, `Record::stageCounts(?Builder $query = null): array` (all five keys; accepts a filtered/joined query; branch scope applies). Never store a stage.
- Predicates: `isLegacy()`, `hasBranch()`, `branchReplied()`, `managementDecision(): ?string`, `isDone()`, `isArchived()`, `canBeMarkedDone()`, `managementCanDecide()`, `branchCanEdit()`, `isBranchFieldLocked()` (state only, no permissions).
- Labels: `nomination_source_label`, `consent_label` (مرفوع / لم يُرفع).
- Consent: `hasConsent()`, `Record::userCanViewConsent($user)`, `$r->userCanUploadConsent($user)`, `$r->consentRowData($user)` => `consent`, `consent_url`, `consent_upload_url` (all null when not allowed), `$r->replaceConsent($path, $originalName, $userId)`, `deleteConsentFile()`. `consent_path` is hidden from serialisation; deleting a record deletes its file.
- Model events: `creating` fills `nomination_source` when empty (legacy rows exist only from before, or `withoutEvents` in tests); `saving` stamps/clears `done_at`, `done_by` when `done` changes.

### `App\Services\RecordWorkflow` (owner A; signatures frozen, B and F call it)
- `apply(Record $r, array $input, User $user): Record` — the only way to write `WORKFLOW_FIELDS` from a request. Does not save. Do not `fill()` those fields first. Throws `ValidationException` (field => Arabic reason) and leaves the model untouched. Unchanged values are no-ops. Branch users: only `eligible`, `branch_notes` (+ management fields with the ability); others never write those two; management fields need `records.management`; `done` needs `records.done`.
- `markDone($r, $user)`, `unmarkDone($r, $user)` — apply and save; throw `ValidationException`.
- `newRecordAttributes(array $data): array`, `assertNewRecordNotDone(array $data): void` — every create path.
- Static reasons (null = allowed): `markDoneBlock($r)`, `unmarkDoneBlock($r)`, `decisionBlock($r, $target = 'approved')`, `branchReplyBlock($r)`, `branchChangeBlock($r)`. Messages are `REASON_*` constants.
- `saveSummary(Record $r, ?string $previousStage): array` => `record_id`, `stage`, `stage_label`, `stage_url`, `previous_stage`, `moved`. Already merged into the JSON of store, update and management.
- `rowFlags(Record $r, User $u): array` => `stage`, `stage_label`, `can_mark_done`, `can_unmark_done`, `done_block`, `can_decide`, `decision_block`, `can_reply`, `reply_block`, `branch_locked`.

Decisions built into the rules: decision needs the branch reply when there is a branch; no branch => allowed only for legacy records; no decision change while done or archived (notes-only and `pending`/empty are fine); rejection needs notes; a legacy record without branch can be marked done directly unless management rejected it; no done/undone while archived; `nomination_source` cannot be emptied once set; a branch change (before a decision) clears `eligible` and `branch_notes`; once set, a branch cannot be removed except by a super admin (`REASON_BRANCH_CANNOT_BE_REMOVED`).

### Other shared classes
- `App\Support\RecordRules` (owner B, F consumes): `for(?Record)`, `forNew()`, `forLegacy()`, `only($rules, $fields)`, `attributes()`, `messages()`, `REQUIRED`. The current form still uses `forLegacy()` everywhere; B switches it to `for($record)`.
- `App\Support\ArabicText`: `normalize()`, `squish()`, `sqlNormalize($column)`.
- `App\Models\Doctor` (owner C): `cleanName()`, `normalize()`, `variants()`, `lookup()`, `findByName()`, `findOrCreateByName($name, $userId)`, `canonicalName($raw, $lookup = null)`, `usageCounts()`, `$d->mergeInto($target)`. Columns: `name`, `name_normalized` (set on save), `aliases`, `created_by`.
- `App\Models\Financier` (owner H): `suggestedNumber()`, `recordsCountFor($n)`, `numberExists($n)`, `$f->isNumberLocked()`; `archive` defaults to 0 on create.
- `App\Services\RecordSearch` (owner G; A's controller calls it): `applyTerm($query, $term, callable $columnAllowed)`, `like($query, $column, $expression, $term, $boolean = 'and')`. All general search and "contains" filters pass through these two.
- `App\Services\RecordLanding` (owner A; D calls it): `url(User $user): string`.
- Trait `RecordColumnAccess`: `allowedColumns()`, `columnAllowed($key)`, `deniedFinancialFields()`, `hiddenColumns()`, `stripRows($rows)`, `authorizeArchive($int)`, `denyBranchUser($request)`.
- Abilities: `records.done|consent|statistics` (`$user->can('done', Record::class)` ...), `doctors.view|create|update|delete` (`DoctorPolicy`).
- Columns `nomination_source` and `consent` exist in `ColumnProfile::COLUMNS`; branch users never get `consent`.

## 3. Front end (records page)

`index.blade.php` receives `$page` (`index`|`archived`) and passes `RecordsPage.config`: `page`, `archived`, `userId`, `isBranchUser`, `csrf`, `languageUrl`, `defaultHidden`, `allowedColumns?`, `canFinancial`, `can{update,delete,archived,management,done}`, `urls{index,filterOptions,destroy,archivedRow,management,markDone,unmarkDone}`; `config.form.urls{create,store,edit,update}` from `partials/form-assets`. Add feature config in your own assets partial as `RecordsPage.config.<feature>` (build the array in `@php`; `@json` takes no multi-line arrays).

Script order: records-table.js, core.js, config, table.js, stages.js, form.js, consent.js, import.js, search.js. Table init runs on document ready, so register columns and listeners at load time.

`window.RecordsPage` (core.js): `config`, `table`, `params` (sent with table, filter-option and export requests; preset from `?focus=ID`), `on(event, fn)`, `run(event, payload)` (returns a promise over the handlers' results), `registerColumn(slot, factory(config))`, `slotColumns(slot)`, `url(template, id)`, `reload()`, `formatNumber()`.

| Event | Payload | Raised by | Used by |
|---|---|---|---|
| `form:filled` | `{mode: 'create'\|'edit', record}` (server JSON) | B form.js, before the modal opens | E |
| `record:saved` | server JSON incl. `saveSummary` | B form.js after a successful save | A (move notice), E |
| `done:before` | `{id, row}` | **A must raise it** in stages.js and continue only when the promise resolves | E |
| `rec:state` (jQuery event on `#records-table`) | filter state `{year, q, filters, ...}` | records-table.js on every filter/search change | G |

`RecordsTable.init` options added: `startOnLastPage: false`, `params` (object or function). `managementColumn({..., showServerError: true})`.

Server `focus=<id>`: the listing, totals, export and print restrict to that record inside the current page and branch scope (A keeps it in `filteredRecordsQuery` and `filtersRequest`).

Row JSON already includes: `nomination_source`, `nomination_source_label`, `consent`, `consent_url`, `consent_upload_url`. Edit JSON already includes the three consent keys. Row keys `edit`, `archived`, `delete` are the record id (`archived` overrides the attribute).

Partials in `records/partials/` (all pre-included): `toolbar`, `table`, `dialogs`, `tabs`, `done-modal` (A); `form-modal`, `form-assets` (B); `consent-th`, `consent-tf` (table, after management), `consent-form` (in editModal), `consent-done` (inside done-modal), `consent-assets` (E); `import-nav` (toolbar), `import-modal`, `import-form-button` (editModal foot), `import-assets` (F); `search-panel` (above table), `search-assets` (G). Keep other owners' `@include` lines.

## 4. Ownership

### A — workflow and pages
Files: `RecordController`, `RecordStageController`, `RecordWorkflow`, `RecordLanding`, `RecordObserver`, `RecordsExport`, `reports/{basic,mali}`, `layouts/partials/nav`, `records/{index,_th-filter}.blade.php`, A partials, `js/records-table.js`, `js/records/{core,table,stages}.js`, `css/records.css`; tests `RecordPermissionsTest`, `RecordStageTest`, `RecordWorkflowTest`, `Stubs/WorkflowStubsTest`.
Routes: `records.index|nomination|done|rejected|archived` (`index`, `nomination`, `done`, `rejected`, `archived`), `records.stageCounts` (`stageCounts`), `records.filterOptions`, `records.print`, `records.export`, `records.destroy`; stage controller: `records.archivedRow` (`archivedRow`), `records.management` (`management`), `records.markDone` (POST, `markDone`), `records.unmarkDone` (DELETE, `unmarkDone`).
Also: per-page `storageKey`; nomination-source column, filter and export; export column «الإقرار» from row key `consent`; call `RecordWorkflow::rowFlags` for row controls; doctors nav link (`doctors.index`, `@can('view', Doctor::class)`); first page per user in `RecordLanding`. `RecordPermissionsTest` and some tests use done records on `records.index`: adjust yours when that page becomes «جديد» only (`Phase1FoundationTest` already uses new-stage records).

### B — form
Files: `RecordFormController`, `RecordLookupController`, `RecordRules`, `records/editModal`, B partials, `js/records/form.js`, new form requests/CSS, `resources/views/components/form/*`; tests `RecordEditDataLossTest`, `Concerns/BuildsRecordRequests` (add helpers, keep existing signatures), `Stubs/FormStubsTest`.
Routes: `records.create|store|edit|update`; `records.checkDuplicate` (`duplicate`), `records.doctorOptions` (`doctors`), `records.organisations.index` (`organisations`), `records.organisations.store` (`storeOrganisation`), `records.organisations.checkNumber` (`checkFinancierNumber`).
Must keep: `formData()` rule (only enabled inputs in `#editForm`), `form:filled`/`record:saved`, `saveSummary` in responses, consent keys in edit JSON, the two foreign `@include`s in editModal, workflow fields only via `apply()`. Add `nomination_source` to `RECORD_FIELDS` and the JS `record` object; never preselect it for a legacy record. Datalist variables (`$names`, `$financiers`, ...) come from A's controller; query anything new inside your own partial or endpoint. Save a new doctor name with `Doctor::findOrCreateByName`. Tests that post `requiredPayload()` to non-legacy records need `strictPayload()` once rules are strict; if a case in `RecordWorkflowTest` breaks for that reason, tell A.

### C — doctors
Files: `DoctorController`, `Doctor`, `views/dashboard/doctors/*`, `database/seeders/DoctorSeeder.php`, own JS/CSS; test `Stubs/DoctorStubsTest`.
Routes: `doctors.index|create|store|edit|update|destroy`, `doctors.merge` (POST). The seeder must be rerunnable (`findByName` first; add aliases, do not duplicate).

### D — statistics
Files: `HomeController`, new `app/Services/RecordStatistics.php`, `views/dashboard/home.blade.php`, `css/home.css`, own JS.
Routes: `dashboard` (`index`), `dashboard.statistics` (GET `/statistics`, `statistics`). Use `stageCounts`, `stageSql`, `Doctor::lookup/canonicalName`, `RecordLanding::url`; test `Stubs/StatisticsStubsTest`.

### H — financiers
Files: `FinancierController`, `Financier`, `views/dashboard/financiers/*`, `reports/{financier,financiers}`, new export class, `public/js/financiers/*`, `css/financiers.css`; tests `FinancierPermissionsTest`, `Stubs/FinancierStubsTest`.
Routes: `financiers.index|create|store|edit|update|destroy`, `financiers.filterOptions`, `financiers.export` (POST), `financiers.orphans` (GET), `financiers.orphans.store` (POST), `financiers.checkNumber`, `financiers.print`, `financiers.archive`.
Use `records-table.js` and `dashboard.records._th-filter` unchanged (ask A for changes). The component expects `#records-table`, `#records-search-reset`, and for export/print `#exportExcelForm` and `#printReport form`.

### E — consent (wave 2)
Files: `RecordConsentController` (`show`, `store`), consent partials, `js/records/consent.js`, `css/records-consent.css`, `public/.user.ini`; test `Stubs/ConsentStubsTest`.
Routes: `records.consent.show` (GET), `records.consent.store` (POST). Column: `registerColumn('consent', ...)` plus `consent-th`/`consent-tf` under the same condition. For a new record upload after `record:saved` using `record_id`.

### F — import (wave 2)
Files: `RecordImportController`, new import service/export/views, `RecordsImport` (delete), import partials, `js/records/import.js`, `public/files/records_template*.xlsx` (delete), `css/records-import.css`; tests `RecordImportTest`, `Stubs/ImportStubsTest`.
Routes: `records.import.page` (GET, `page`), `records.import.template` (`template`), `records.import.preview` (POST, `preview`), `records.import.confirm` (POST, `confirm`); the old `records.import` (POST, `import`) stays routed: once the new page works, make `import()` redirect to it (no route edit). Use `RecordRules::forNew()`, `newRecordAttributes()`, `Doctor::findOrCreateByName`, `Financier`.

### G — search (wave 2)
Files: `RecordSearchController` (`index`), `RecordSearch`, search partials, `js/records/search.js`, `css/records-search.css`; test `Stubs/SearchStubsTest`.
Route: `records.search` (GET). Respect branch scope, `columnAllowed`, and `records.archive`. Jump with `route(Record::STAGE_ROUTES[$stage], ['focus' => $id])`; the cancel button reloads the page without `focus` (or deletes `RecordsPage.params.focus` and reloads).
