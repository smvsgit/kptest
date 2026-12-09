# Asset Library - Changelog

## v20.06 - An Agent in the Page (2026-12-09)

F40: the WebMCP browser-agent layer.

- **The bridge (F40).** The portal has offered its tools over MCP since v19,
  but only to a client outside the browser holding a token. F40 asked for the
  other case: an agent running *inside the page*, as the person who is
  already signed in. That is what this is - the same nineteen tools, the same
  server code, no token.

  **The property that matters is that it adds no authority.** Every call goes
  to an ordinary session-authenticated route, so an agent acts with the
  signed-in person's role, department, access policies, approval requirements
  and audit trail. There is no service account, no shared key and nothing in
  the page to steal. An agent that can delete a folder is an agent being
  driven by somebody who could delete that folder by clicking - and a test
  asserts the converse: a Member who cannot create a folder by clicking
  cannot create one through an agent either.

  The audit entry is `webmcp.tool.called`, so the record distinguishes an
  agent acting for somebody from that person acting directly. The action is
  equally theirs; knowing which it was is the kind of thing an audit is for.

- **The registration the review looked for.** On every page load the bundle
  fetches the contract, registers each tool with
  `navigator.modelContext.registerTool(...)` where the browser implements the
  draft API, and sets the marker on `<html>`:

  ```html
  <html data-model-context="asset-library-webmcp" data-model-context-version="1.0">
  ```

  The marker comes from the contract rather than being hardcoded, so it
  cannot be present while the bridge is not.

  The draft API ships in no browser yet, so the bridge has a second half that
  is not really a fallback - it is the part that works today.
  `window.assetLibraryModelContext` carries the same contract and the same
  call path, for an extension, an in-house script or a test harness. Both
  halves are documented with an acceptance recipe in `WEBMCP.md`.

- **Destructive tools ask first.** `delete_folder` and `trash_files` prompt
  before running. The server would allow them - the person is allowed - but
  "the agent was permitted to" and "the person meant it" are different
  claims, and only one of them should be enough to empty a folder.

- **One dispatcher behind two front doors.** Finding a tool, enforcing the
  arguments it declared, running it and turning a refusal into something a
  model can read is the same job whether the call arrived over JSON-RPC with
  a token or from the page with a session. It is in `ToolDispatcher` now
  rather than copied. Two copies would be two places where a required
  argument might stop being checked, and the December review found exactly
  that bug once already (F07).

Full suite 581 tests, all passing.

## v20.05 - Approved Folders, and a Second Way In (2026-12-09)

F27 and F43: scoped connector indexing, and multi-source assets that survive
one source going away.

- **Approved connector folders (F27).** A scope is one folder on a connector
  that somebody approved, written down as an approval. Indexing walks that
  folder and everything inside it and **never climbs above it** - the review
  said in so many words that a whole-account crawl would not do, and a test
  asserts that the walk never asks for a folder outside the scope.

  The index is a catalogue, not a copy: names, paths, ids and sizes, so the
  portal can search and link. The bytes stay where they are, which is what
  reference-only means and also why **withdrawing an approval is one action** -
  the index goes with it and there is nothing else to clean up.

  Search results from approved folders arrive alongside the library's own and
  are labelled as coming from a connector. Three gates have to agree before a
  scope is searched: the scope is switched on and marked for search, the
  portal has connector search enabled - **on by default**, as the extension
  asks - and the searcher's workspace is allowed to use that connector.

  Something deleted at the far end stops being findable here in the next
  indexing run. A run that *failed* deletes nothing: a connector that fell
  over has told us nothing about what is still there, and pruning the index
  on that basis would be wrong.

  Listing a remote folder is the only thing a connector client has to do.
  Everything else - recursion, the caps, the pruning, the search, the
  enforcement - is shared, which is what lets all of it be tested without
  credentials and makes a second connector type a binding rather than a
  branch.

- **Multi-source assets and failover (F43).** An asset can be in several
  places at once: the portal's own storage, the NAS, a Drive reference, a
  YouTube publication. They are one asset with several sources, and the
  useful consequence is that **a broken source need not be a broken asset**.

  Delivery falls over to the best alternative when the usual source cannot be
  reached, and the fallback is audited, so a degraded delivery does not look
  like a normal one in the record. The order is primary, then healthy, then
  unchecked, then broken - an unchecked source is tried before a broken one
  because "we have never looked" and "we looked and it was gone" are
  different, and only one of them is evidence.

  The broken-source report says, per asset, whether anything else still
  works. That is the difference between an inconvenience and a lost asset,
  and it is the first thing somebody repairing references needs to know.

- **The related-asset graph (F43).** What an asset is linked to, and what
  those are linked to - two hops, because one is a list and three is a
  diagram nobody reads. Relations are stored one way and read both ways. The
  graph shows only assets the person could already see: a relation is not a
  way around the policy on the thing at the other end of it.

Full suite 570 tests, all passing.

## v20.04 - Workspaces, and Who May See (2026-12-09)

F25 and F26: the workspace architecture, and the Member / External Member
semantics with explicit sharing.

- **Workspaces (F25).** A workspace is a set of departments with its own
  rules. A workspace owns departments, and everything else reaches its
  workspace through one - an asset's workspace is its department's, a
  person's is their department's. There is deliberately no second hierarchy,
  because two hierarchies can disagree about which rule applies and there is
  no good way to decide which one is right.

  A workspace may answer six questions for itself: required metadata fields,
  the search vocabulary, which AI provider it uses, how long the Recycle Bin
  keeps an item, which connectors it may use, and the access policy a new
  asset starts with. **Anything it does not answer falls back to the
  portal-wide setting**, which is what makes the upgrade invisible: one
  workspace that sets nothing behaves exactly as the portal always has, and a
  second workspace starts by inheriting rather than by being empty.

  The purge now measures each asset against its own workspace rather than
  against one global number, and a workspace that keeps things for ninety
  days keeps them for ninety days even where the portal default is thirty.
  Upload equally: the workspace that will *own* the asset decides which
  fields are required, not the one the uploader happens to sit in.

  Membership is separate from the portal role. A Department Admin may be an
  ordinary member of a workspace they do not run.

- **Member and External Member (F26).** The role picker still offered the
  four roles of v01.00. Member is added as the extension names it - it is
  what Viewer has always been - and Viewer is left in place, because existing
  accounts carry it and renaming a role out from under people is how audit
  history stops matching the people in it.

  **External Member is a subtraction.** An external member reaches nothing by
  department, nothing by policy and nothing by request. Only what has been
  explicitly shared with them. They have no access-request route at all: they
  are shared with, by someone who decided to, and that is the whole of their
  access.

  The four base roles were written out in **four separate places** - the role
  picker, the user endpoint, the role management endpoint and the XLSX import
  - which is why the picker could be out of date while the rest of the portal
  moved on. There is one list now.

- **Explicit sharing (F26).** A share names one file or one folder, and one
  registered person or one group of them. There is no share-by-link, because
  the portal has no way to audit what it cannot name.

  The rules, in full: a folder share reaches everything inside it, however
  deep; the nearest share wins, so a share on a file beats a share on its
  folder and a folder beats its parent; at the same distance the most
  generous wins, because being in two groups must never take access away;
  and **'nothing' is a real permission** - it is how a folder share is
  cancelled for one file inside it, which is clearer than asking someone to
  restructure their folders around a sharing decision.

  A share is not a policy change. Public / Protected / Private still say what
  the library as a whole may see, and the asset is untouched by being shared.
  Viewing and downloading are granted separately, so a view share never
  quietly becomes a download. Sharing is a custody decision, so only a Super
  Admin, the owning department's admin, or the asset's uploader or owner may
  make one.

Full suite 553 tests, all passing.

## v20.03 - The Shape of a Project (2026-12-09)

Two of the December findings that turned out to be one thing seen from both
ends. F28 asked why every project was built folder by folder; F29 asked why an
upload landed blank inside a tree that already knew exactly what it was.

- **Folder templates (F28).** A template is the shape of a project, written
  once. It is a tree of folders; a name may use `{year}`, `{project}`,
  `{department}` and `{azure_id}`, and a node may **repeat over the scenes or
  the stages**, so one row in the editor becomes the whole Scene group, with
  `{scene}` and `{scene_number}` inside it.

  A template node also says what the folder *is* - the project root, a stage,
  a scene - and that is the part that matters beyond the folders themselves.

  The preview runs on the server, through the same code that creates the
  folders, so what an administrator reads before pressing the button is what
  gets made. There is no second implementation to drift. Templates are
  maintained in Settings by a Super Admin; running one is a folder action, so
  it sits in the folder screen next to New folder, and it obeys the folder
  rules - a template is not a way around the department boundary or the naming
  convention.

- **Master-tree duplication (F28).** A folder tree can be copied whole, with
  the roles and the context its folders carry. **Folders travel; assets do
  not.** Someone duplicating a master tree wants the shape, and copying three
  thousand files because they wanted the shape would be a surprise nobody
  asked for. Duplicating a folder into itself is refused rather than attempted.

- **Project context travels down the tree (F29).** A folder can say what it
  contributes to everything inside it: year, project, Azure ID, stage, scene.
  Context resolves by walking from the asset's folder up to the root, merging
  nearest-first, so a scene folder can refine what the project root said.

  An upload inherits only what it was **not** told. Someone who typed a year
  meant that year, and an inheritance that overwrites a deliberate answer is
  worse than no inheritance at all. What the folder filled in comes back with
  the upload and is recorded in the audit entry, so nobody has to wonder where
  the year came from.

  The upload gate reads the folder too. An upload into a project tree is no
  longer refused for a year the folder already knows - which was the whole of
  F29 from the upload end.

  Trees built before templates existed are not left out: a top-level folder
  whose name follows the 7 December convention is read for year, project and
  Azure ID. That is a courtesy for existing trees, not the mechanism - the
  review was explicit that name parsing is not a substitute for stored
  context, and anything a template creates carries its context in the row. An
  existing folder can also be told its context by hand, without being rebuilt.

- **AI providers can hold a key and a browser sign-in at once.** Browser
  sign-in and API key were exclusive; a provider can now be set to **both**.
  The live sign-in is preferred, because it is the one an administrator
  consciously granted and it can be revoked at the provider; the key is the
  standing fallback, so a refresh that fails at two in the morning does not
  take AI tagging down with it. A 401 that cannot be refreshed retries once
  with the key.

Full suite 534 tests, all passing.

## v20.02 - Three Dimensions, and Two Lists (2026-12-09)

The remaining three findings of the 8 December retest that were code rather
than configuration or evidence.

- **The portal can hold a 3D file (F31).** A `.blend` was refused at preflight
  and Browse offered only image, video, audio and document. Underneath that
  were three separate problems, and the smallest one was the extensions.

  The answer to "what kind of file is this" was **copied into five places** -
  two upload controllers, two version controllers and the MCP tools - each with
  its own extension lists, which had already drifted. There is one
  `MediaTypeService` now, and an administrator can regroup an extension in
  settings without a migration.

  There was also a **second hardcoded allowed-extension list**, separate from
  the upload policy an administrator actually edits, used by version
  replacement. So a file could pass preflight and still be refused when
  replacing a version, and the two lists could disagree about anything else
  too. There is one answer now, and it is the configured one.

  And `media_files.type` was `enum('image','video','audio','document')`, so the
  database itself would have refused a model whatever the application said -
  the same shape that made Department Admin unstorable on PostgreSQL in v20.00,
  and for the same reason: `->change()` does not drop a CHECK constraint. The
  column is a plain string now and the PostgreSQL constraint is dropped by
  name.

  3D files are allowed to upload by default: `blend`, `fbx`, `obj`, `stl`,
  `gltf`, `glb`, `dae`, `3ds`, `usdz`, `abc`, `ply`. An installation where an
  administrator has set their own allowed list keeps it exactly - regrouping an
  extension must never quietly widen upload policy, and a test enforces that.
  A 3D file is stored and served like any other asset and deliberately not
  previewed; a viewer is a later phase.

- **New project roots have a convention (F30).** The 7 December addendum sets
  `YYYY_ProjectName_Department_AzureID` for new project roots. The portal now
  recognises it, can build one from its parts for a template, and says so when
  a new top-level folder does not follow it. It advises rather than refuses,
  because the addendum applies to new roots; an administrator can require it or
  switch the advice off. Folders inside a project are not project roots and are
  left alone, and nothing renames a folder that already exists - which the
  addendum is explicit about and a test holds to.

- **An empty list says it is empty (F11).** Publication correctly asked for
  Year, Event, City and Language, and the Event and City lists had nothing in
  them, so there was no way to answer it and no sign of why. "Event is missing"
  and "nobody has created any events yet" are different problems, and the
  person being stopped is the only one who cannot tell them apart. Both the
  folder screen and the agent now report which required lists are empty,
  alongside what is missing.

  The values themselves are still the organisation's to supply: seeding
  approved operational master data is not something a portal should invent.

The suite is 519 tests, from 498.

## v20.01 - What the Retest Found (2026-12-09)

The 8 December external retest of the deployed v20.00 portal raised 44 findings.
Ten of them were defects in this codebase rather than configuration, missing
evidence or work nobody has started. These are those ten.

- **The portal is called Asset Library now (F41).** The organisation settled the
  name on 9 December: **Asset Library** as the product, **SMVS Asset Library** as
  the organisation branding, with a department beside it as workspace context -
  "Multimedia - Asset Library" - rather than part of the name. The retest found
  the login page calling itself one thing and the header another, and the cause
  was worth fixing properly: the browser title read `APP_NAME` while every other
  screen read the branding setting, and the old name was written out in fifteen
  separate files. There is one fallback now, in `config/branding.php`, the title
  and the header read the same value, and a test fails if the old name reappears
  anywhere in the source. Nothing was renamed that anyone depends on: the URL,
  the MCP endpoint, its `X-Karyalay-Token` header, logical IDs, links,
  permissions, version history and audit records are all untouched.
- **The upload tray no longer eats the Bulk Edit button (F14).** At 854x690 the
  completed transfer tray sat over the modal footer and swallowed the click on
  Apply Bulk Changes; collapsing it did not help, only closing it. The tray was
  at a higher layer than dialogs. It is ambient status, not a dialog, so it now
  sits above the page and below anything modal - and the layer order is written
  down in the stylesheet and asserted in a test, because this is the second time
  this tray has covered something.
- **File Details says where the asset actually is (F24).** An asset found
  through search gave no clue which folder held it. There is now a full readable
  path and an Open containing folder action, and going there is an ordinary
  visit, so Back returns to the search that found it. Assembling that path for
  every asset in a listing could have been a hundred queries a page; the folder
  service memoises per request instead.
- **An agent now searches the way the library does (F06).** A tag query and a
  Gujarati alias each found assets in Browse and returned nothing at all through
  MCP, because the agent's search matched only name and description. Both now
  call one method that defines what a search matches - name, tags, description,
  the related master names, the configured synonyms and aliases and typo
  tolerance. Parity is not something to remember to maintain; it is that method
  being the only answer.
- **MCP enforces the contract it publishes (F07).** Discovery has always
  declared which arguments each tool requires and nothing checked, so calling
  `get_file` without `file_id` reached PHP and came back as
  `Undefined array key "file_id"`. Required arguments are validated before
  dispatch now, for every tool, and the caller gets a field error rather than an
  internal warning.
- **A PDF opens in the portal (F21).** The endpoint always returned a real PDF;
  the modal showed a document icon and a link to a new tab. It renders in the
  pane now, using the browser's own viewer - nothing new shipped to the client -
  with the link kept as the fallback where there is no viewer.
- **A restored file is named for the version it becomes (F22).** Restoring
  version 1 correctly creates a new version 3, but the file was still called
  `_V1`, so the library, the download and an agent all disagreed with the
  portal. Where a name follows the `YYYY_AzureTicketNumber_AssetName_V#`
  convention the suffix now says which version it is. A name that does not
  follow the convention is left exactly as it is.
- **An agent can finish the job it starts (F44).** MCP uploads land as drafts,
  as browser uploads do, and the fifteen-tool contract had no way to activate
  one - so Upload -> Describe -> Publish stopped halfway for an agent. There are
  nineteen tools now: `publish_files`, `trash_files`, `restore_files` and
  `list_departments`. Publishing refuses an asset that is missing a required
  field and reports which, exactly as the folder screen does. Nothing exposed
  over MCP purges anything permanently, and a test enforces that.
- **The Recycle Bin has a retention period (F32).** It kept everything for ever,
  because `retention_days` shipped as 0. The extension asks for thirty days
  under organisation control and Management approved it on 9 December, so a new
  installation gets thirty days and an existing one is moved to it once. An
  administrator can change it in Settings, 0 included, which switches automatic
  purging off again. The audit trail still has no approved period and still
  prunes nothing.
- **Whichever AI service the organisation chooses (F09, F10).** AI tagging and
  optional AI search each shipped with their own endpoint, model and API key,
  which meant one service per feature, the key sitting in a settings row as
  plain JSON, and no way to change provider without retyping everything. Both
  were found switched off with nothing filled in, and that is the right default
  - but it should be possible to fill in. Providers are now their own thing in
  Settings: add as many as you like, point each feature at one. Nothing is built
  in and no provider is preferred. Two request shapes cover nearly everything in
  use - OpenAI chat completions (which Azure OpenAI, Groq, Together, OpenRouter,
  Ollama, vLLM and most gateways also speak) and Anthropic messages. Authorise
  with an API key, or **sign in through the browser**, the way an editor signs
  you in: the administrator approves on the page of the provider, the portal
  never sees a password, and the token refreshes itself. That is standard OAuth
  2.0 with PKCE, so it works wherever a provider offers it. Several AI services
  issue API keys and do not offer OAuth at all; for those the key is the
  supported path, and the portal supports both so the choice stays with whoever
  is configuring it. Every credential - key, client secret, token - is stored
  encrypted and never comes back out to a screen.

Both features still stay off until someone configures them, and nothing is sent
anywhere until a provider is added and a feature is pointed at it.

The suite is 498 tests, from 473.

## v20.00 - The Move to DB01 (2026-12-07)

- The portal has always shipped with its own MariaDB container. SMVS production does not work that
  way: **DB01** runs PostgreSQL 16 and 18 and has no MariaDB listener at all. This release is the
  work of making the portal run there, measured against the **SMVS New Project Deployment Standard
  v4** rather than against a guess.
- **It turned out the portal never actually required MariaDB.** It required it because the
  repository shipped a MariaDB container and two pieces of code were written in MySQL dialect. Both
  are portable now, and the full suite passes on PostgreSQL 18.6, on MariaDB 11.8.9 and on SQLite -
  459 tests on each. The MariaDB run matters as much as the others: it is the proof that the
  deployment running today does not break.
- **Department Admin and Department Operator could not have existed on PostgreSQL.** `users.role`
  was an ENUM of the four v01.00 roles. The migration that replaced it with a plain string said so
  in its own comment - "role validation moves to the application layer". On MariaDB that drops the
  enumeration. On PostgreSQL an ENUM is a column *and* a CHECK constraint, and `->change()` left
  `users_role_check` behind, still naming only `super-admin / admin / uploader / viewer`. Assigning
  either of the two roles that same migration creates failed outright. In a baseline run it was 219
  errors; in production it would have been the first Department Admin somebody tried to create.
- **A verified backup could not have been restored.** `audit_logs` is append-only in the database,
  not only in the model. Restoring clears every table before writing the archive back - including
  that one - and the trigger refused it. It had passed until now only because a restore had never
  been run against an engine that has the trigger. The two operations allowed to remove audit rows,
  retention pruning and a Super Admin restoring a verified backup, now go through **one** place that
  knows how each engine carries that permission.
- Both of those were invisible on MariaDB and invisible on the SQLite test database. They appeared
  the moment the portal was pointed at a PostgreSQL cluster matching DB01 - which is the argument
  for running the suite against the engine you will actually deploy on, and not only the one that
  is convenient.
- **`FIELD()` is gone.** It ordered search results by relevance and exists only in MySQL and
  MariaDB. Replaced with a portable `CASE` ladder that maps each id to its rank, with ids cast to
  integers rather than interpolated.
- **Thumbnails were user media living in a Docker named volume**, which the standard blocks. They
  are now bound to `/srv/media/projects/karyalayportal/thumbnails`, beside the uploads bind, on all
  three services. Cache, sessions and chunk uploads deliberately stay where they are: the standard
  is equally clear that they should not be pushed onto the NAS.
- **`docker-compose.db01.yml`** is new - the production deployment copy, with no local database
  service, no host ports and no database details defaulted to a guess. `docker-compose.yml` is
  deliberately kept exactly as it was, because it still correctly describes the stack that is
  running today and is the rollback path.
- The image now builds **`pdo_pgsql`** alongside `pdo_mysql`. Without the driver the container could
  not have reached DB01 whatever the environment variables said.
- Verified by running rather than by reading: the production image was built, booted against
  PostgreSQL 18.6 with its real entrypoint in production mode, reported healthy, served `/up` and
  `/login`, and both defects above were proved fixed inside that running container.
- **`DEPLOY_DB01.md`** is the deployment report the standard requires before any deployment, and
  **`DEPLOY_DB01_RUNBOOK.md`** is the host sequence - every command, in order, from proving the NAS
  mount through to post-deploy acceptance. `.env.db01.example` accompanies the production compose;
  `.env.coolify.example` stays with the MariaDB one and now says which is which.
- Nothing in this release changes a single screen. **One thing it deliberately does not do** is
  carry the existing MariaDB data across. The standard is explicit that existing application
  databases are not migrated automatically; that is separate, planned work.

## v19.27 - The Word Lists, Readable (2026-11-30)

- v19.26 filled Settings -> Search with 43 alias groups and 13 synonym groups. They were edited in
  a **150px textarea**, one group per line, words separated by a pipe - fine for the three somebody
  typed by hand, useless for fifty-six. You could not find a group, you could not see where one
  ended, and a stray keystroke dropped a word silently when the text was parsed back on save.
- **Each word is a chip now.** A group is a row; a word is removed on its own; a word is added by
  typing and pressing Enter. Every group can be deleted, and a new one added, without touching a
  pipe character.
- **A search box over the list**, because the first thing anyone does with fifty-six groups is look
  for one of them. Typing "મંદિર" narrows it to the group that holds મંદિર / Mandir / मंदिर.
- The count is stated - "43 groups · 152 words" - and the limits the server enforces are shown
  before they are hit rather than after: 50 groups, 10 words a group, 120 characters a word.
- **Edit as text is still there**, behind a toggle, for pasting a block in or taking one out.
  Nothing that used to be possible stopped being possible.

## v19.26 - The Follow-Ups Nobody Carried Forward (2026-11-30)

- Going back through the whole review ZIP rather than the latest letter in it. The **18 November
  recheck** raised six issues of its own (N01–N06) and left three October defects part-done. The
  24 November consolidated review did not carry any of them forward, so they sat open - and one of
  them, N06, is the 405 redirect a user walked into on 28 November and we only fixed in v19.24.
  These are the rest.
- **Search vocabulary (B05).** The alias mechanism was never broken; the list was empty. Hindi
  "अहमदाबाद" returned nothing because nobody had written it down. Settings → Search now starts with
  **43 alias groups and 13 synonym groups** - prasangs, places, people and media words in Gujarati,
  English transliteration and Devanagari. Groups already configured by hand are **widened, never
  replaced**: "અમદાવાદ / Ahmedabad / Amdavad" gained "अहमदाबाद" rather than gaining a rival group.
  This is deliberately not an AI feature: it is exact, free per search, and an administrator can
  read and correct every line of it.
- **"Showing 1–24 of 24tal files" (N04).** `:to` was being substituted before `:total`, so the
  longer name was half-eaten. Laravel's own translator sorts by length for exactly this reason; the
  frontend copy of it did not. Any string with one placeholder name a prefix of another was at risk.
- **Disabled and Inactive read the same (N05).** The Disabled option in Access Requests was wired
  to the Inactive label, so the selector offered "Active / Inactive / Inactive". There was no
  `status.disabled` string at all; now there is, in both languages.
- **The upload tray covered Apply and Publish (N03).** It is fixed to the bottom-right corner,
  which is where the Describe drawer keeps its buttons, and collapsing it only made it smaller. It
  now measures itself and the page keeps exactly that much room at the bottom.
- **Old failed report runs printed raw SQL (B06).** New failures have been written as a safe
  sentence with a reference since the first fix, but rows that failed *before* it still held the
  raw exception - table names, column names - and the screen was printing them. They are replaced on
  the way out; the stored text is untouched, because it is evidence.
- **The header clipped on a phone (B09).** At 390×844 the search box collapsed to 58px and the
  language, profile and logout controls sat outside the viewport. The header wraps now, and its
  grid row grows with it.
- **0-byte assets from before the upload guard (B01).** v19.00 stopped empty files being stored but
  left the existing rows labelled active, where they fail every preview. They are marked failed, like
  any other unreadable asset. Nothing is deleted - replace the file and the asset carries on.
- **A stronger guard on the blank page.** Writing the tray fix I put its hooks below an early
  return and blanked the portal - React error #310, the same white screen as v19.12 by a different
  route, which `tsc` and the existing hook check both pass. There is now a check for that shape too,
  and it was proved against a fixture before being trusted.

## v19.25 - Browse, the Bin, and Names (2026-11-30)

- The rest of the 28 November list, on the owner's decisions.
- **"nava update pachi home page j gayab che."** v19.20 took Browse out of the navigation on F02's
  one-navigation finding, and its absence read as the home page going missing. **Browse is back in
  the sidebar**, under Folders - a second door into the same library, not a second navigation
  structure. The folder workspace stays home and stays first, and the sidebar still carries no
  category tree.
  - The entry would have led nowhere: `switchTab` left Browse's panel off, because an empty panel
    used to mean Browse. Since v19.20 an empty panel means Folders, so clicking Browse would have
    returned to Folders. Every tab names its own panel now.
- **The Recycle Bin is in Folders**, at the foot of the tree where a file manager keeps it, instead
  of four clicks deep in Settings. It lists what you may restore, with Restore beside each item and
  permanent deletion still Super Admin only. **Who may open it has not changed** - a Department
  Admin sees their own department - because that is a security boundary, not a placement.
- **"roles and user na name changebal nathi."** A name typed wrongly on the day an account was made
  stayed wrong for good, and a changed email meant a second account. A Super Admin can now correct
  a person's **name and email**, audited with both the old and new values and refused if the email
  belongs to someone else.
- **A built-in role can be renamed** - the label only. Its slug and base role do not move, and
  nothing in the portal finds a role by its name, so "Viewer" can read "Darshan Viewer" without
  anything about permissions changing. A built-in role still cannot change its base or be switched
  off.
- **New role** sits beside the Role Management heading: name it and it exists, with its base
  defaults, ready to set up on its own card. The long form is still there.
- **Settings → Search stopped lying.** Two lines had said "AI/Semantic search is intentionally not
  active in v02.01" since long before v19.17 shipped it. They now say what is actually true: it is
  off until an administrator configures it, and even then a search only reaches a provider when the
  person searching asks for it.

## v19.24 - The Folder Workspace Does the Work (2026-11-30)

- A week of real use produced a list from a user on 28 November. Most of it was one sentence:
  "folder delete karti vakhate ane rename karti vakhate err ave che".
- **Renaming and deleting a folder always worked, and always said they had failed.** Both actions
  ended in `back()`, a 302. The workspace calls them with `fetch`, and fetch follows a redirect
  with the *same method*, so a rename became `PATCH /` and a delete `DELETE /` - neither is a
  route, so 405 came back and the screen reported a failure for work already done. All three
  folder actions, and the Recycle Bin move, now answer JSON when asked for JSON.
- **And then the screen was stranded.** It kept standing in the folder it had just deleted, so
  every later read asked for a dead id and got *"No query results for model [MediaFolder] 13"* -
  the error in the screenshot. A delete now steps up into the parent, and a folder that has gone
  returns the department root with a note instead of a 404.
- **Moving a file was a puzzle, not a feature.** It opened a `window.prompt` listing every folder
  as "id — name" and asked the person to type the number back. It is now a folder picker: search,
  the tree with its counts, the destination spelled out, and a disabled button until one is chosen.
- **A folder can be moved.** Same picker, with the folder itself and everything beneath it shown
  disabled, because that is the one place it cannot go.
- **A file opens.** Double-clicking one did nothing at all; it now opens the same preview Browse
  uses - the portal has one preview, not two.
- **The file menu is a file menu**: Open, Download, Cut, Copy, Move to…, Copy to…, Rename,
  Describe, Delete. The toolbar carries the same actions for a selection.
- **Copy makes a second asset** - its own id, its own history from version one, and **its own
  bytes on disk**, so replacing one can never quietly destroy the other's current version. The
  duplicate warning will recognise it, which is correct: it is a duplicate, deliberately.
- **An asset can be renamed.** The extension stays whatever the bytes are, because that is what
  the portal decides the media type from and what a download is served as; the name in front of it
  is yours. The search index is updated in the request, not in a queued job.

## v19.23 - The F06 Demonstration, Scripted (2026-11-26)

- F06 gated the rollout on a demonstration, not on an explanation: "Demonstrate search/list/path
  lookup, upload, metadata/tag update, folder actions and version replacement under actual role
  limits, audit and approval rules." v19.21 built the server; this is the demonstration itself,
  written down so it can be run on a screen with the reviewers watching.
- `php artisan karyalay:mcp-demo` mints a token, speaks JSON-RPC 2.0 to `POST /mcp` over real HTTP
  exactly as a connected client would, and prints every call beside **the clause of the acceptance
  sentence it settles**. It ends with a checklist of all twelve clauses and fails if any was not
  shown.
- It reaches around nothing. Every folder, upload, description, version and approval in the run
  goes through a tool call; a test asserts that the script writes to no model directly.
- **The governance clauses are the point.** With `--viewer=<email>` it runs the second half as a
  restricted account: refused a folder, refused a description, shown a protected asset it may not
  download, asking for access, refused permission to approve its own request, and finally able to
  download once the owning department has approved. The audit table printed at the end carries
  **each person's own name**.
- It cleans up after itself - the demonstration files go to the Recycle Bin, the folder is deleted
  over MCP, both tokens are revoked, and the last thing printed is the revoked token being answered
  with 401. `--keep` leaves it all in place; `--json` writes the full transcript as evidence.
- `Karyalay-F06-Demonstration-Runbook.html` is the sheet to run it from, with a tick box per clause
  and a sign-off block for the reviewers.

## v19.22 - The Measurement F10 Asked For (2026-11-26)

- F10 was never a defect. It said the choice between governed administrator configuration and a
  text configuration file was being argued without evidence, and asked for three things to be
  measured first: representative libraries, query latency and administrator saves. So they were
  measured, with `php artisan karyalay:benchmark`, on MariaDB 11.8 at **5,000, 25,000 and 100,000
  files** and on SQLite at 25,000.
- **The answer is to keep governed administrator configuration.** Configuration costs the same
  whatever the library holds - about 19 ms a page at every size - while everything that grows with
  the library is the library itself. A configuration file would have bought roughly a millisecond a
  page over what the portal now does, in exchange for losing the audit trail, per-role governance
  and the ability to change a setting without a deploy.
- **What the measurement did find:** the dashboard asked the database for configuration **thirty
  separate times** in one render. It now reads the whole of it **once per request** - 78 queries a
  render became 49, and configuration fell from 9.6% of the page to 0.6%. A save still flushes the
  map, so a screen that writes a section and re-reads it sees its own change.
- **And one real defect the review had not found.** `media_files` carried eighteen indexes and not
  one covered `folder_id` - the column the folder workspace, the portal's home screen since v19.20,
  navigates by. Every folder's file count was a scan of the whole library. An index on
  `(folder_id, deleted_at)` takes the folder tree from **6.2 seconds to 10.6 ms** at 25,000 files on
  SQLite, and from 227 ms to 64 ms at 100,000 on MariaDB.
- `karyalay:benchmark` stays in the repository so the reviewers can re-run the measurement
  themselves rather than take the numbers on trust, and `ConfigurationArchitectureTest` guards both
  fixes.

## v19.21 - The Portal as an MCP Server (2026-11-26)

- F06 gated rollout on a demonstration and named five things the developer had to supply:
  endpoint, transport, authentication, tool inventory and setup. All five are now answered in code.
- **Endpoint** `POST /mcp`, served by the portal itself - no second service to deploy, no second
  copy of the rules. **Transport** JSON-RPC 2.0 over HTTP POST, which is what a remote client
  connects to.
- **Authentication is a token that is one person.** `mcp_access_tokens` holds a hash and never the
  token; the token is shown once when it is minted. The middleware turns it into that user, so every
  role, permission, department rule, access policy and approval applies exactly as it does on the
  screen, and every change is written to the audit trail **in their name**. A revoked, expired or
  disabled-owner token stops working at once, and each use records when and from where.
- **15 tools**, covering everything the review asked to see demonstrated: search, list folders, list
  a folder's files, get one file, upload, update metadata and tags, create/rename/delete a folder,
  move files, list/add/restore versions, request access and decide a request. Read-only tools are
  annotated as such and `delete_folder` as destructive.
- A refusal comes back as a **tool error the model can read**, not a protocol failure - "this folder
  still holds 1 file(s)" rather than a 500.
- **Setup** lives in Settings -> Security & Access: the endpoint, the transport, how many tools, and
  minting, listing and revoking tokens with their last use and the address they were used from.
- The inventory document handed to the reviewers is generated from the same registry, so the paper
  and the server cannot drift apart.

## v19.20 - One Navigation (2026-11-26)

- The portal had two navigation structures to keep in step: a category tree in the sidebar and a
  folder tree in the workspace, each with its own search, its own expand state and its own idea of
  where a file lives. The review asked for one: "Use one canonical folder tree and breadcrumbs for
  navigation, with category retained only as an optional metadata filter." The owner picked
  option A from the wireframes. (F02.)
- **The folder workspace is home.** The portal opens there, it is first in the navigation, and a
  panel that is out of reach falls back to it rather than to Browse.
- **Browse is where a search lands**, not a place you click. "Browse Files" has left the navigation;
  typing in the header search opens the results page, and clearing the search returns to the
  folders.
- **The sidebar's category tree is gone** - with it its search box, its expand state and its
  add/edit buttons. Categories are still administered in Settings, where they already were.
- **Category is a filter now**, beside Year, Country and the rest in Advanced filters, with
  sub-category narrowing to the chosen one. Filtering by category from a link still works exactly
  as before.
- A filter change keeps you where you are. `panel` used to be cleared on every filter change,
  because an empty panel meant Browse; now an empty panel means the folder workspace, so only an
  explicit move changes screens.

## v19.19 - Fields of Your Own (2026-11-26)

- Metadata settings offered a fixed list of mandatory fields and the master-data lists. The review
  asked for the other half: "Admin defines per-file-type fields, input type, required/default values
  and editable versus locked status. Support adding/retiring fields with validation and migration
  rules. Preserve system timestamps, IDs, checksums and version audit data as immutable." (F09b.)
- **Settings -> Metadata & Master Data** now carries a field builder. A field has a name, a help
  line, an answer type (short text, long text, number, date, one-of-a-list, yes/no), the file types
  it applies to, a default, and two switches: **must be filled** and **locked once set**.
- Values live in `media_files.custom_metadata`, keyed by the definition. Adding a field costs no
  migration and **retiring one destroys no data** - it leaves the forms and every value already
  recorded stays readable. A field may only be deleted while nothing has ever been filed under it;
  the server refuses otherwise and says so.
- **Describe asks for them**, narrowed to the types actually selected: a field for video is not
  asked for a document. Both ways in write them - a selection through bulk edit and a folder
  through the folder endpoint - and both honour the locked rule.
- **The system stays the system.** A field cannot be named after a column the portal keeps for
  itself: id, name, timestamps, checksum, current version, department, folder and the built-in
  metadata are all refused by name. A business date is a field of your own; the upload timestamp is
  not, and nothing here can write it.
- Every value is checked against its definition before it is stored. A number field refuses text, a
  list field refuses a value that is not on its list, and a field that is retired or does not apply
  to the file is dropped rather than written.

## v19.18 - Tag Suggestions, Asked For One at a Time (2026-11-26)

- Describe had a Tags field and add/replace controls but no way to ask for a suggestion. The review
  asked for "an explicit AI tagging button for supported images; process only on request, show
  editable suggestions, let user accept/reject, preserve existing tags... Do not automatically call
  AI on every upload". (F08.)
- **Suggest tags with AI** sits under the Tags field in Describe, for one selected image at a time.
  It is drawn only where an administrator has configured the mode and the role carries the
  permission for it.
- **Nothing is written.** The endpoint returns words; they appear as chips that are tapped to add or
  remove, with Add all and Dismiss beside them. A tag reaches the asset only when the person saves
  Describe, through the same path as a typed one.
- **Existing tags are preserved and never re-suggested** - the list is what to add, not a list to
  weed.
- **Cost is governed by a permission.** `ai_tagging` joins the role editor's permission list, on by
  default for the three roles that could already describe assets and removable per role. Every
  request is written to the audit trail with the model used, successful or not.
- Nothing is wired to upload or to a queue. A file that is not a supported image, or whose bytes
  cannot be read, is refused before any provider call.
- Settings -> Metadata & Master Data carries the configuration: endpoint, model, write-only key,
  timeout, a cap on suggestions, and the domain instructions. Off until switched on, and it cannot
  be switched on without an endpoint and a model.
- Tags remain available for every file type; only the button is image-only.

## v19.17 - AI Search, Optional and Off (2026-11-26)

- Search settings said semantic/AI search was deferred, and `hybrid_semantic_enabled` was hard-wired
  to false on every save. The review asked for AI search to exist "as a separately enabled, explicit
  optional mode without slowing or silently replacing native queries". (F07.)
- **Two switches, and neither implies the other.** An administrator configures and enables it in
  Settings -> Search; the person searching then has to ask for it on that query, with a chip beside
  the filters. An ordinary search never reaches a provider, even with the mode switched on.
- **It widens, it does not replace.** The words the user typed are searched natively first and keep
  their order; the AI's extra terms are appended behind them. Exact, fuzzy and tag search are
  untouched and remain the default.
- **No provider is chosen for them.** Endpoint, model, key, timeout, term cap and the domain
  instructions are all the administrator's, and any OpenAI-shaped chat-completions service fits.
  Without an endpoint and a model the mode cannot be switched on at all.
- **A failure is never silent.** Refused, unreachable, timed out or nothing usable returned - the
  native results stand and the screen says the AI did not run. An AI search that quietly degraded
  into a normal one can never be mistaken for an AI result.
- The key is write-only: it is never sent to the screen, never written to the audit trail, and an
  empty box keeps the stored one. Saving the mode needs the Settings -> Search section from v19.14.

## v19.16 - Uploading From the Main Page (2026-11-26)

- Browse offered search, filters and selection but no way to upload: since Batch Upload was retired
  in v19.08, the folder workspace was the only door in. The review asked for the actions back on the
  main page - "but require or show the target folder; do not silently upload into an unrelated
  root". (F04.)
- **Upload files** and **Upload folder** now sit in the Browse toolbar, drawn only for a role that
  may upload. Both open a destination dialog first: department, the folder tree with its file counts,
  and the department root as a destination of its own. The file picker stays **disabled** until
  something is chosen, and the full path is spelled out above it - "Files will go to: Audio Video /
  Annakut 2024 / Photos".
- A folder dropped in keeps its structure underneath the folder that was chosen, rather than beside
  it.
- The upload tray moved up to the Dashboard, so one queue now serves the whole portal instead of one
  per screen. The folder workspace hands its batches to the same tray and refreshes when any
  transfer finishes, wherever it was started.
- A destination in another department is refused outright rather than quietly swapped for a root the
  user can reach - the rule v19.13 put on the server.

## v19.15 - Version Replacement, Retested (2026-11-26)

- F11 was verified on 18 November and the reviewers then declined to count that as current evidence:
  retest it "after the folder and editing fixes". Retested, and the retest found two real gaps.
- **An asset with no version history lost its original when replaced.** `MediaFile::created` records
  version 1, but only for assets created through the model with events firing; anything inserted
  before that hook existed, or imported in bulk, has no row. Replacing such a file left a history of
  one entry - the new one - while the superseded bytes sat on disk with nothing pointing at them,
  beyond the reach of Restore. The version being superseded is now recorded before it is replaced,
  and `2026_11_26_000300_backfill_missing_first_version_rows` writes the missing row for assets that
  already lack one.
- **A replacement renames the asset, but the search index only caught up when the queue worker ran.**
  Every other place that renames or moves an asset already reindexes inside the request; version
  replacement did not, so the library answered to the superseded name until a worker ran - and
  whether one runs on their host is still unconfirmed. Both upload and restore now reindex
  immediately.
- 18 tests covering the acceptance sentence clause by clause: one logical asset with its folder,
  department, category, policy and owner untouched; a version carrying actor, date and change note;
  the current version served by preview and download; version one still listed and still
  downloadable; restore adding a third version rather than removing one; a bulk edit afterwards
  leaving the history alone; and refusals for a stranger, a viewer, a missing change note and a file
  of another type.

## v19.14 - The Settings Console, Section by Section (2026-11-26)

- Until now a role either reached the whole administration console or none of it: the routes sat
  behind one blanket `role:super-admin`, and the screen hid its tabs behind `isSuper`. The review
  asked for it to be divided. (F05.)
- Settings now has fourteen named sections, and a Super Admin sets each role's level per section -
  **none**, **view** or **edit** - from a grid on the role editor. A role granted Metadata & Master
  Data gets that and nothing implied with it.
- The rule holds on the server. A new `settings:<section>` middleware guards 36 routes, so a direct
  request is refused exactly as the hidden tab would suggest. `view` is a real level: the export of
  the user list opens, the import does not.
- Role, department and user-account administration stay Super Admin only, inside their own nested
  group. A role able to edit those could grant itself the rest.
- Nothing widens on the day this ships: every built-in role is seeded with exactly what it could do
  before, and the migration writes that map onto existing roles. Department Admin keeps System,
  Users and Lifecycle; everyone else starts at none.
- A section granted for viewing renders with its controls disabled and says so, rather than offering
  a save that the server would refuse.
- Role simulation may narrow what a Super Admin sees, never widen it.

## v19.13 - What the 24 November Review Found (2026-11-26)

- **Bulk Edit opened on a blank page.** v19.12 inserted `const t=useT()` one line too high in
  `BulkEditModal`, at module scope. Every dialog is `lazy()`-loaded, so the hook threw while the
  chunk was evaluated, with no component mounted - React unmounted the whole page and left a white
  screen recoverable only by reload. My mistake, shipped on 9 November. (Review F09.)
- The four lazily loaded dialogs now sit inside a `ModalErrorBoundary`, so the next failure inside
  one is a dialog that says so rather than an empty portal. A test asserts both that no translation
  hook sits outside a component body and that every `<Suspense>` dialog has its boundary - neither
  `tsc` nor the bundler says a word about either.
- **An upload took its owner department from the uploader.** A Super Admin belongs to no department,
  so their uploads landed in the system "Unassigned" department even when uploaded into a folder
  owned by a real one. The folder pane filters by department, so the file was invisible there -
  "Files (0)" - while the tree still counted it. The destination folder now decides the department,
  on both upload endpoints, and uploading into another department's folder is refused with 403.
  (F03.)
- The folder pane lists what the folder holds instead of filtering by department a second time, so
  the pane and the tree count agree even for assets whose department had already drifted. (F03/F12.)
- A folder that cannot be deleted now says what is in the way - how many files and sub-folders,
  with a note that some may belong to another department and not be listed. Previously it answered
  only "not empty" while the pane showed zero items. (F12.)
- `2026_11_26_000100_repair_folder_department_drift` puts existing assets and sub-folders back in
  the department of the folder they live in. Nothing moves between folders; only rows whose folder
  already says otherwise are touched.
- Closing a preview now pauses the media element, drops its source and reloads it, on close, on a
  change of asset and on unmount, so nothing can be left playing. (F01.)

## v19.12 - The Components the Catalogue Never Reached (2026-11-09)

- v19.04 claimed nothing in the signed-in UI was English. That was wrong. Six components had never
  imported the catalogue at all - the file details dialog, bulk edit, the media card, the floating
  action bar, the category dialog and the full-size image viewer - and BrowsePanel's Advanced
  Filters carried English labels over Gujarati dropdowns.
- All of them translated, plus AccessPanel, FolderInspector and the panel error boundary, which the
  same sweep turned up. 1,551 -> 1,599 interface keys, both catalogues in step.
- Enum values that reached the screen raw are translated too: access policy, lifecycle status,
  source type and source health in the details dialog, role names and permission names in
  AccessPanel.
- Two more module-scope label maps had to go, for the same reason as the six before them: a
  constant outside the component cannot call a hook. `CategoryModal`'s titles and `AccessPanel`'s
  role names now hold catalogue keys and are translated where they are rendered. The panel error
  boundary is a class, so its fallback became a small function component.

## v19.10 - Readable Passwords (2026-11-05)

- Every password field carries a show/hide control: sign in, register, reset password, change
  password and the two-factor disable field. Nine fields, one component. It starts hidden every
  time and is not remembered, so a shared screen does not keep the last one showing.
- The Register screen had never been translated - title, labels, placeholders, role note and both
  buttons. Done now, with the Viewer role name read from the roles catalogue. Profile's Change
  Password button was English too.

## v19.09 - Backend Messages v19.05 Missed (2026-11-05)

- v19.05 claimed the backend messages were done. Its sweep matched `abort(N,'...')`,
  `'message' => '...'`, `with('success','...')` and `withErrors`/`withMessages` - never `abort_if`
  or `abort_unless`, and never a double-quoted string, which is where every interpolated message
  lives. 103 user-facing strings were still English.
- All translated: 77 guard refusals, 21 interpolated messages now carrying placeholders instead of
  concatenation, and the five CSV-import errors an administrator sees. 167 -> 260 message keys.
- Still English on purpose: 56 `RuntimeException` diagnostics inside services, and Laravel's own
  validation and auth catalogues.

## v19.08 - Uploading Lives in the Folder Workspace (2026-11-05)

- Batch Upload retired at the owner's request; the folder workspace does the same job and asks for
  metadata afterwards.
- Removing it found that folder uploads were broken: both upload routes demanded `category_id`,
  which the tray deliberately never sends. Every folder upload had been refused since v19.01. The
  suite missed it because its helper always supplied a category. Required only when
  `defer_metadata` is absent; two tests now post exactly the tray's payload.
- The pre-upload policy and duplicate check moved into the tray rather than retiring with the
  screen, so the "possible duplicate warning" setting still governs something.

## v19.07 - Portal Opens in English (2026-11-05)

- One-time migration resetting `branding.default_language`. A fresh install already defaulted to
  English; this instance read Gujarati because the value had been stored during translation
  testing, and a stored value outranks the code default.
- A reset, not a lock: the setting still works and a later Gujarati choice sticks.

## v19.06 - Describe Everywhere, Language Before Sign-in (2026-11-05)

- The folder and file context menus were never reachable. Each tile set its own menu, the pane
  behind it set the background menu, and nothing stopped the event bubbling - so the pane's
  handler always won. Every right-click produced the background menu, which is why Describe looked
  missing. Five handlers now claim the event.
- Describe and Publish also act on a folder picked in the view, not only a file selection or the
  folder you stand in, and describing a folder no longer navigates into it.
- The sign-in screens gained an English / Gujarati switch, held in a year-long cookie that
  `LocaleResolver` reads after the account preference and before the portal default.

## v19.05 - Gujarati Backend Messages (2026-11-05)

- Server refusals, validation failures and confirmations translated into `lang/*/messages.php`.
- The locale had to move first: `app()->setLocale()` was a side effect of building Inertia's shared
  props, which never runs for a plain JSON endpoint or a guard that aborts in middleware. It now
  lives in `LocaleResolver` with a `SetLocale` middleware applied first of the four appended to the
  web group. Two tests assert the behaviour and fail with that middleware removed.
- Also finished the interface: Profile's help paragraphs and the 16 theme names and descriptions.

## v19.02 - v19.04 - Gujarati Interface, Phases 1-3 (2026-11-03 to 2026-11-05)

- The whole interface translated: sign-in and password screens, navigation, Browse, Batch Upload,
  the folder workspace and its inspector and tray, Access Requests, Profile, then Central
  Administration's thirteen tabs and every admin panel. 1,347 catalogue keys.
- `lang/en/ui.php` is the source and `lang/gu/ui.php` mirrors it; `LocalePreferenceTest` fails if
  they drift, if a `:placeholder` is lost, or if the React tree asks for a key that does not exist.
- A label held in a module-scope constant cannot use a hook; five such tables now hold catalogue
  keys and translate at the point of use.

## v19.01 - Folder Workspace (2026-11-03)

- The Folders screen in the shape of File Explorer, built to the owner's reference screenshot:
  tree, address bar with back/forward/up and breadcrumbs, tiles/list/details views, context menus.
- Folder upload keeping the structure the browser reports, describe-afterwards instead of metadata
  at upload time, folder-wise publishing, and a background upload tray with per-file progress,
  pause and cancel (closes review finding B08).

## v19.00 - Review Fixes and Folder Backend (2026-11-03)

- Functional review defects: zero-byte and unreadable-image guard on upload, version name and
  resolution carried on promote, typo-tolerant database search fallback, a panel hook-order crash,
  and narrow-screen overflow caused by `min-width:auto` on grid items.
- Folder model, path service and workspace endpoints behind the v19.01 screen.

## v18.00 - Role-based Asset Visibility (2026-10-24)

Adds a second dimension to access control alongside Public / Protected / Private.

- An asset can be granted to one or more portal roles. Anyone holding a granted role may see and
  open it wherever they sit in the organisation, without an access request. This is the
  "explicitly authorized users" case the BRD allows next to owner-department access.
- The grant is explicit authorization, so it reaches private assets in other departments. It does
  not override `download_allowed`, and deactivating a role withdraws the grant immediately.
- Roles are picked on the Batch Upload form beneath Access Policy, and can be changed later from
  bulk edit. Only Super Admin and Department Admin may widen visibility; an upload from anyone
  else carries no grants.
- A user assigned a custom portal role is matched on that role, not on their base role.
- The details dialog lists the granted roles, and grant changes are audited.
- New `media_file_role` table. Grants are removed with the asset.

## v17.06 - Compact Details Dialog (2026-10-23)

- The info button now opens details only. A viewable image already has its own full-size viewer,
  reached by clicking the card, so the dialog no longer repeats the picture. A "View image" action
  in the dialog header still opens the viewer.
- Metadata is laid out in two columns on a normal screen and one column under 620px.
- Sources, lifecycle, version history and access policy moved behind a single collapsed disclosure.
  Opening details should answer "what is this file"; those are tools reached for occasionally.
- Together these take the dialog from 1629px of content in a 774px pane to 637px that fits exactly,
  so the common case needs no scrolling at all. The scrolling added in v17.05 remains as the safety
  net for when the disclosure is opened.
- Video, audio and documents keep their media pane, since that is the only place they can be played.

## v17.05 - Scrollable Details Dialog (2026-10-23)

- The details dialog cut its metadata off partway down, so Uploaded By, tags, sources, the access
  policy controls and the Download / Move to Recycle Bin buttons could not be reached. The pane
  already carried `overflow-y:auto`, but a CSS grid item defaults to `min-height:auto`, so the pane
  grew to its full content height instead of scrolling and the dialog's `overflow:hidden` clipped
  it. Constraining the dialog's grid row and letting the panes shrink makes the existing scrolling
  engage.
- Applies to the stacked layout under 1024px too: the picture takes the height it needs and the
  details take the remainder and scroll.

## v17.04 - Image Preview Rework (2026-10-23)

- Fixed the preview pane showing as a black rectangle. v17.00 made the inline preview load the full
  original, so a multi-megabyte image left the dark pane empty for several seconds with no feedback
  and looked broken. The inline pane now uses the generated thumbnail when one exists and falls back
  to the original, and both the inline pane and the full-size viewer show an explicit loading state,
  and an error message instead of staying blank.
- Clicking an image card now opens the picture itself at full size, rather than the details dialog.
- Added an info button beside the download button on every card, which opens the details dialog.
  Cards with no picture to show (video, audio, documents) still open details on click.
- The full-size viewer moved into its own component so it can be opened straight from a card as well
  as from inside the details dialog.

Note: the thumbnail that keeps the inline preview fast is produced by the queued ProcessMediaFile
job. Where the queue worker is not running no thumbnail exists, so the original is used as the
fallback - slower, but now with a visible loading state rather than a blank pane.

## v17.03 - Unified Master Data Pages (2026-10-23)

- Category and Sub-category are now administered alongside the other controlled lists under
  Settings -> Metadata & Master Data, so every controlled value is managed from one place.
  Sub-category is hierarchical: the parent category is chosen first, exactly like Country -> State.
- This is a presentation change only. Categories keep their own `categories` / `subcategories`
  tables and routes; no data was migrated and no foreign key changed.
- Code, aliases and the activate/deactivate action are hidden on the two category tabs, because
  categories do not carry those fields.
- Removed the duplicate Category Management card from Settings -> System for Super Admin, who now
  manages categories in the Master Data tab. Department Admin keeps that card, since the Metadata
  tab is Super Admin only and they would otherwise lose their Settings path to categories.
- The left drawer quick-add, rename and search for categories are unchanged.

## v17.02 - Full-size Image View and Direct Download (2026-10-23)

- Clicking an image in the preview now opens it at full size. The inline preview is still capped so
  the metadata stays readable beside it, but the viewer offers Fit to screen and Actual size, scrolls
  when the image is larger than the window, shows name/resolution/file size, and closes with Escape.
- A single selected file now downloads as itself. Previously every download went through the ZIP
  endpoint, so one image arrived wrapped in an archive that had to be unpacked again.
- Several selected files still download as a ZIP, and the action bar label switches between
  "Download" and "Download ZIP" so it is clear which will happen.
- Added a download button to each card for files the user is allowed to download, so a single asset
  can be saved without opening the preview first.

## v17.01 - Readable Storage Metrics (2026-10-23)

- Dashboards & Reports showed Integration Capacity and Integration Free Space as raw byte counts
  (21,89,20,43,89,888), because the KPI tile only converted a metric whose key contained the word
  "storage". Every `*_bytes` metric is now scaled to the largest sensible unit, so those tiles read
  2.0 TB and 929.9 GB, and hovering a value shows the exact byte count.
- Storage Used no longer forces GB, so small totals read 20.6 MB instead of 0.02 GB.
- Renamed the three byte tiles to Storage Used, Integration Capacity and Integration Free Space;
  the "Bytes" suffix was misleading once the value carries its own unit.
- Added `resources/js/format.ts` as the single place this formatting lives. The portal had six
  separate copies of a byte formatter and this panel had none, which is why the tiles were raw.

## v17.00 - UAT Remediation and Governance Hardening (2026-10-22)

Closes 20 findings from the v16.00 UAT/Go-Live register and executes the 14 rows that had never been run.

### Application defects fixed
- JSON error rendering was limited to `api/*`, so every in-portal `fetch` caller received an HTML redirect instead of a 422/403 body. Failed actions could therefore report success while nothing had been saved - this was the root cause of the "user created but missing from the list" and "2FA not working" reports.
- Bulk department transfer always failed: the exists rule serialised a boolean `false` to an empty string and matched no row.
- User XLSX import read back shared-string indices instead of column text, so every imported row was skipped.
- Protected content was readable by any member of the owning department. Per BR-02 it is now locked until an access request is approved; Super Admin, the owning department's admin and the asset owner keep direct access.
- Images whose thumbnail job had not run showed a broken placeholder; the original file is now served instead.
- The header Sun/Moon control is a real session-level mode override, so opening Profile no longer reverts the theme.

### Category and sub-category management
- Left drawer carries both "Add Main Category" and "Add Sub-Category", plus per-row add and rename actions.
- Sub-category creation asks for the parent main category first and only then enables the name field, so a sub-category cannot exist without a parent.
- Rename for main categories, rename and re-parent for sub-categories, and live search over both. Duplicate names are rejected per parent.

### Administration
- Master Data Management now has a dedicated form per type with parent selection only where the hierarchy requires it, per-type search, inline edit, and parents shown by name.
- Storage quotas are managed per department with live usage, a meter and Within/Near/Reached state; blank follows the default and 0 GB means unlimited.
- A master value missing from a Batch Upload dropdown can be added inline by Super Admin or Department Admin and is selected immediately.
- User groups can be renamed, re-roled and deactivated inline; the member picker filters by name or email.
- Department rows show user and asset counts and block deletion while anything depends on them.
- Batch Upload clears uploaded items and resets shared metadata after a successful batch, keeping failed items for retry.

### Validation and packaging
- Test suite expanded from 98 to 188 tests, all passing; the seven suites that were failing before this release are fixed.
- Added the Laravel per-directory `storage/framework` ignore files that were missing, so a fresh clone no longer fails with "Please provide a valid cache path".
- Network access, user scoping, group roles, mandatory metadata, quotas, the container healthcheck and the two-factor journey now have executable coverage.

### Known gap
- Gujarati interface translation is not implemented. The locale preference, branding default, locale resolution and font loading all work, but there is no translation catalogue, so the UI text remains English.

## v16.00 - Expanded Account Theme Gallery (2026-09-10)

- Expanded personal theme selection from 3 color families to 16 selectable Light/Dark combinations across 8 palettes.
- Added SMVS Teal, Slack Aubergine, Google Blue, Ocean Cyan, Royal Indigo, Forest Green, Rose Coral and Amber Sand; every family has Light and Dark variants.
- Theme selection now previews immediately and saves the complete color+mode preset to the user profile so the same default follows the account on other devices.
- Preserved the top-bar Sun/Moon control as a temporary session/device viewing override without changing the user's saved default.
- Added backward compatibility for existing `smvs`, `slack` and `google` profile values.
- Updated the governed in-portal User Guide to document the expanded theme gallery.
- Preserved v15.01 Coolify healthcheck hardening and the required persistent media bind for app, worker and scheduler.

## 15.01 - 2026-09-10 - Minor

**Release:** Coolify Healthcheck Detection Hardening

- Fixed the Coolify status symptom **Running (no healthcheck) / Healthcheck Not configured** by defining the Laravel `/up` readiness probe both in `docker-compose.yml` and as a Dockerfile `HEALTHCHECK`, covering both Compose-owned and Dockerfile-detected Coolify deployment paths.
- Switched the probe target to `http://127.0.0.1/up` with an explicit four-second curl max-time to avoid hostname/IPv6 ambiguity and hanging checks.
- Added Coolify `exclude_from_hc: true` to worker, scheduler and Meilisearch companion services so the public application health is not made ambiguous by services that do not expose the Laravel web endpoint. MariaDB retains its own healthcheck.
- Preserved all v15.00 identity/role/external-access functionality and the persistent media bind on app/worker/scheduler: `/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads`.
- Runtime Coolify health-state confirmation remains deployment evidence; UAT and Go-Live are not marked complete.

## 15.00 - 2026-09-10 - Major

**Release:** Identity, Role & External Internet Access Management

- Replaced raw JSON configuration blocks in the completion/settings area with administrator-friendly switches, fields, lists and guided controls for maintenance, branding/language, Network/VPN, 2FA, watermark, lifecycle, retention, storage quotas and User Guide governance.
- Added full **Users & Roles** administration: user creation, Department Admin scoped creation, built-in role page-right editing, safe custom roles based on least-privilege base roles, role assignment, status enable/disable, user groups and groupwise role application.
- Added administrator-triggered password-reset email for scoped users plus Super Admin all-user reset-email action; preserved public Forgot Password and user self-service Change Password.
- Added per-user **External Internet Access** entitlement with Allowed/Blocked state, optional start/expiry, reason, approver and request-time expiry enforcement. Default posture remains Internal/VPN Only when Network Policy is enabled.
- Added Super Admin policy switch controlling whether Department Admins may grant/revoke external Internet access for users in their own department. All external-access changes are audited.
- Login/network auditing now records Internal, VPN, External Internet or blocked access source. User-specific external exceptions are checked only after successful credential authentication.
- Added public-registration network restriction when Network Policy is enabled so account creation is limited to approved Internal/VPN sources.
- Added server-side page authorization middleware for governed sidebar modules so hidden/disabled role pages cannot be bypassed by direct protected endpoints.
- Hardened the shared dashboard payload so disabling a governed page also suppresses that page's supporting server-side data (access-request/delegation data, integration-health details, user/role/group administration data, network-policy summary, guide entitlement URLs and settings-only security values). Shared data that is legitimately required by Browse/Upload remains available.
- Tightened Department Admin group management so administrator accounts cannot be added/removed through department groups or accidentally demoted by group-role application; group roles remain limited to Operator/Viewer bases for Department Admin scope.
- Refined Profile UI with personal details, Change Password, network/external-access summary, 2FA/session controls and per-user SMVS/Slack/Google-inspired appearance selection persisted to the user profile.
- Expanded the governed User Guide to 22 logical pages covering Users & Roles, password administration, groups, profile themes and External Internet Access. Full DOCX remains restricted to users entitled to all guide pages.
- Preserved v14.00 persistent upload storage mapping on app/worker/scheduler: `/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads`.
- UAT, real SMTP/provider delivery, real office/VPN/public-IP evidence, production-scale performance, Management policy approvals, backup/restore evidence and final Go-Live remain open gates.

## 14.00 - 2026-09-09 - Major

**Release:** Governed User Guide & Persistent Storage Verification

- Added a deployable **User Guide Manual** module with 18 logical pages, searchable in-portal navigation, authorized Print/HTML view, and bundled Word manual.
- Added Super Admin User Guide governance by role default, department override, and specific-user override (`0-18` pages). `0` hides the menu/direct guide content; precedence is User > Department > Role; Super Admin retains 18/18 pages for recovery.
- Enforced guide rights server-side. Partial entitlement returns only authorized HTML/UI pages; complete DOCX download requires 18/18 entitlement. Added no-store/nosniff/CSP/referrer protections for the printable HTML response.
- Integrated aggressive connection-audit fixes from the v13.06 stabilization baseline: real 2FA web middleware enforcement with safe mandatory-enrollment path and intended redirect after challenge; branding propagation into auth/shell/reset flows; dedicated lifecycle transition governance/status history; Scheduled Reports UI/API management and scheduler policy wiring.
- Corrected Portal Local storage observability so health/capacity and readiness write/read/delete probes target the actual nested persistent upload bind (`/var/www/html/storage/app/media/uploads`) instead of the parent `app-storage` volume. Integrations & Health now displays the authoritative host, container, and checked/probe paths.
- Kept the required persistent media bind on `app`, `worker`, and `scheduler`: `/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads`. Container-reported host path is fixed to the same literal bind so UI cannot drift from Compose if an unrelated environment value is set.
- Added/expanded regression tests for User Guide access, 2FA enforcement, lifecycle governance, and current version binding.
- Updated the Final BRD to v3.5 / App v14.00 and bundled the complete User Guide DOCX + deployable HTML manual in the full source.
- Integrated UAT, production-scale performance verification, Management policy approvals, backup/restore runtime evidence, and final Go-Live remain open and are not marked Done by this release.

## 13.06 - 2026-09-09 - Minor

**Release:** Sidebar Navigation Blank-Screen Fix

- Fixed the long-standing dashboard navigation failure where selecting a sidebar module could leave the browser on a completely blank/dark React page while the URL remained unchanged; refreshing returned to Browse Files because the selected module existed only in local component state.
- Removed lazy/dynamic imports from the six critical sidebar modules (Batch Upload, Access Requests, Notifications, Dashboards & Reports, Integrations & Health, Settings). These modules are now part of the primary dashboard bundle, so navigation no longer depends on loading a separate JavaScript chunk after the click. Heavy modals remain lazy-loaded.
- Added URL-backed dashboard panel navigation using the `panel` query parameter (`?panel=upload`, `?panel=access`, `?panel=reports`, `?panel=integrations`, `?panel=settings`, `?panel=notifications`). Refresh and browser Back/Forward now restore the selected module instead of silently resetting to Browse Files.
- Added a panel-level React error boundary so an unexpected client-side rendering error is contained inside the affected module and cannot unmount the entire application shell into a blank screen.
- Browse/search/category actions intentionally return to the Browse Files panel and remove the panel query parameter.
- Preserved all existing completed features, database/data architecture, v13.05 Coolify runtime permission fix, and persistent media bind mount for app/worker/scheduler.
- No UAT, Management policy dependency, performance verification, or Go-Live item is marked complete by this bug-fix release.

## 13.05 - 2026-09-08 - Minor

**Release:** Coolify Runtime Cache Permission Fix

- Fixed the post-deployment Laravel health failure where `bootstrap/cache/config.php` was created as a root-only file and Apache (`www-data`) failed with `Permission denied`, followed by `ReflectionException: Class "config" does not exist`.
- Root cause was the v13.04 entrypoint using process-wide `umask 077` while generating the persistent runtime `APP_KEY`; that restrictive umask remained active for later `package:discover`, `config:cache`, `route:cache`, and `view:cache` commands.
- Scoped the private-key `umask 077` to a subshell so it applies only to `.runtime-app-key`, then explicitly restores runtime cache creation to `umask 022`.
- Added post-cache ownership/mode normalization for `bootstrap/cache` and compiled views so Apache can read generated Laravel cache files reliably.
- Preserved the persistent media bind mount for `app`, `worker`, and `scheduler`: `/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads`.
- No business feature, database schema, or stored-media architecture change in this deployment-health release.

## 13.04 - 2026-09-08 - Minor

**Release:** Full Coolify Deployment Fix Bundle

- Full merge-ready source package based on v13.01 with the v13.02 npm/Coolify build fix and v13.04 lucide/Vite import fix applied directly to application source.
- Docker frontend build uses `npm install --no-audit --no-fund --ignore-scripts --legacy-peer-deps` to avoid npm 10.x lockfile peer-resolution failure around optional WASM dependencies.
- `IntegrationsPanel.tsx` now imports `Play as Youtube` from `lucide-react`; the invalid direct `Youtube` export that stopped Vite/Rollup is removed.
- Persistent media bind mount is unchanged and present on `app`, `worker`, and `scheduler`: `/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads`.
- No business feature or database schema change in this deployment-fix release.

## 13.03 - 2026-09-08 - Minor

**Release:** Coolify Vite Icon Hotfix

- Identified the Vite/Rollup build failure caused by an unavailable `Youtube` named export from the resolved `lucide-react` package.
- Superseded by v13.04 because v13.03 patch delivery did not reliably modify the actual source file in the repository.

## 13.02 - 2026-09-08 - Minor

**Release:** Coolify npm Build Hotfix

- Replaced strict Docker-stage `npm ci` with `npm install --legacy-peer-deps` for the production asset stage after npm 10.x rejected cross-platform optional WASM lock metadata.
- Added project `.npmrc` with `legacy-peer-deps=true`, `audit=false`, and `fund=false`.


## 13.01 - 2026-09-08 - Minor

**Release:** Coolify npm-ci Deployment Fix

- Fixed Coolify/Docker frontend build failure where npm 10.9.x rejected the existing lockfile peer metadata for optional WASM dependencies (`@emnapi/*`).
- Added project `.npmrc` with `legacy-peer-deps=true` so the existing `npm ci` production build remains lockfile-driven while avoiding the cross-platform optional peer-resolution conflict.
- Confirmed `npm ci --dry-run` succeeds with npm 10.9.x using the updated project configuration.
- Persistent media bind mount remains configured for `app`, `worker`, and `scheduler` at `/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads`.
- No business feature or database schema change in this patch release.

## 13.00 - 2026-09-08 - Major

**Release:** Remaining Feature Completion

This release completes the remaining **non-UAT application coding backlog**. Acceptance/UAT rows are deliberately not pre-passed; Management policy values that require approval remain explicit readiness dependencies.

### Security, login and administration

- Added Maintenance Mode with Super Admin bypass and a clear user-facing maintenance notice.
- Completed forgot-password/reset-token delivery flow with configurable expiry, single-use tokens, inactive-account rejection, case-insensitive user lookup and session revocation after reset.
- Added TOTP two-factor authentication, recovery codes, setup/confirm/disable/challenge flows and policy controls. Mandatory Super Admin 2FA cannot be enabled until the current Super Admin has enrolled.
- Added centralized IP/CIDR/VPN network policy enforcement for both authenticated requests **and login submission**, including trusted VPN proxy ranges and an explicit emergency Super Admin bypass.
- Added network-policy self-lockout prevention so a Super Admin cannot save a policy that immediately excludes the current administration session unless the configured emergency bypass remains valid.
- Hardened login and password-reset routes with throttling and case-insensitive identity handling.
- Added branding controls for portal name, login text, default language and logo. User-uploaded logos accept raster PNG/JPEG/WEBP only; SVG uploads are rejected and served branding assets use explicit MIME, `nosniff` and restrictive CSP headers.

### Information architecture, metadata and lifecycle

- Added Department-scoped Folder hierarchy with create/edit/enable-disable/delete controls, parent-cycle prevention and non-empty delete protection.
- Added Collections with create/edit/enable-disable/delete plus asset membership management.
- Added Related Assets linking for media/document relationships and Folder assignment from asset workflows.
- Added type-specific required metadata rules and centralized validation before governed lifecycle transitions.
- Completed controlled lifecycle transitions across Draft / Review / Approved / Published / Archived states with status history records and audit context.
- Added image/video derivative thumbnail handling plus generic fallback representation for supported content without a generated derivative.
- Added per-asset/global watermark policy controls and protected preview watermark overlay behavior.

### Reports, retention and storage governance

- Added native XLSX user import/export and report export while preserving CSV and browser Print / Save PDF.
- XLSX parsing is hardened with worksheet/shared-string size limits, row/column limits and decompression-bomb resistance checks.
- Added weekly/monthly Scheduled Reports with enable/pause, manual run, CSV/XLSX output, run history, SHA-256 verification and notification delivery.
- Scheduled report generation re-validates recipient role/status/department at runtime, preventing future delivery after a recipient loses scope.
- Added Audit Retention archive/prune engine with hash-chain verification before pruning, protected MySQL purge context and configurable retention. `0` remains Policy Pending and performs no automated deletion.
- Added Department storage quota and threshold-warning controls. Physical usage accounting includes active media, Recycle Bin content and stored historical-version bytes rather than only current logical rows.
- Added Recycle Bin retention engine with configurable days/max-per-run, daily scheduler, manual approved run, byte cleanup, audit record and search-index removal. Default is `0 / automatic purge OFF` until Management approves retention.
- Go-live readiness now cross-checks Recycle Bin retention policy or a formally accepted Management risk.

### UI/UX, localization and help

- Added Gujarati / English localization foundation with user language preference and localized core shell, Browse/Search, Upload, Access Request and Preview/Download flows.
- Added responsive and accessibility source improvements for critical flows, including clearer labels, focus-visible behavior and mobile/tablet layout handling.
- Added Help / FAQ covering Search, Upload, Access Requests, lifecycle/security and common operational tasks.
- Added remaining operational settings to Central Administration so branding, maintenance, network/VPN, 2FA, watermark, lifecycle, type-required metadata, quotas, report scheduling, Audit Retention and Recycle Bin retention do not require code edits.

### Hardening and regression coverage

- Added dedicated `RemainingFeatureCompletionTest` source coverage for Maintenance, network-login enforcement, password reset, 2FA, Folder/Collection/Related Assets, metadata/lifecycle rules, branding safety, storage quota, Scheduled Reports, localization, XLSX and Recycle Bin retention.
- Scheduled Reports snapshot recipient/department scope and validate current authorization again before every run/download.
- Version expectations and release-bound UAT/readiness tests now target `13.00` through `config('version.current')` where appropriate.
- Application version bumped `12.01 -> 13.00`.

### Development-completion boundary

All remaining non-testing feature coding tracked in the active P0/P1 scope is implemented in v13.00. The overall BRD tracker is intentionally **not** 100% because real staging UAT, production-scale performance validation, final Go-Live approval and Management-approved retention/RPO/RTO values require execution/decisions outside source coding.

### Runtime note

This build environment does not contain Composer `vendor/`, Node `node_modules/`, Docker/MariaDB or a deployed staging environment. PHP/TypeScript/config/package/ZIP static validation can be performed here; PHPUnit, migrations, queue/scheduler, real provider/integration/browser and full UAT execution must be performed against the exact v13.00 staging artifact.


## 12.01 - 2026-09-08 - Minor

**Release:** Pre-Go-Live Stabilization

- Bound UAT execution and sign-off evidence to the exact application release (`executed_app_version` / `approved_app_version`); prior-release approvals no longer satisfy the current readiness gate.
- Readiness snapshots and final go-live review records now capture the application version used for the decision.
- Replaced the hard-coded v12.00 readiness version check with a `VERSION` vs `config/version.php` consistency check so minor stabilization releases are validated correctly.
- Hardened backup readiness: the latest successful backup must also have a current Passed checksum verification.
- A Passed restore-test can no longer be recorded against an unverified backup.
- Go-live restore evidence must be linked to a currently verified backup created by the current application release.
- Backup readiness now cross-checks responsible owner and retention policy; blank/zero controls require explicit Management Risk Accepted status.
- Resolved / Risk Accepted Management dependencies now require a decision/owner/approval-reference note; blank formal decisions are rejected.
- Planned go-live date/time is server-validated as a date.
- UAT UI now prevents Sign Off while result/evidence changes are unsaved and displays execution/sign-off release version.
- UAT/readiness CSV export includes executed/approved release columns and uses the current application version in the filename.
- Added stabilization feature-test source covering release-bound sign-off, formal-risk notes and verified-backup restore evidence.
- Application version bumped `12.00 -> 12.01`; no acceptance criterion is marked Passed/Done by this stabilization release.

### Runtime note

This build environment still lacks Composer `vendor/`, Node `node_modules/`, Docker/MariaDB and required PHP runtime extensions for Laravel/PHPUnit boot. Real staging UAT remains mandatory.

## 12.00 - 2026-09-07 - Major

**Release:** UAT & Go-Live Readiness

- Added Super Admin `Settings -> UAT / Go-Live` control center with the 11 P0 acceptance cases mapped to AC-01 through AC-14.
- UAT cases support Pending/WIP/Passed/Failed/Blocked, execution notes, evidence references, executor/time and explicit Passed-case sign-off. Changing a signed result clears approval.
- Added automated readiness snapshots with blocking/advisory checks for application version, APP_KEY, database, migrations, media storage, queue failures, scheduler heartbeat, audit hash chain, search availability, integrations/sources, backup/RPO readiness, restore-test evidence, notification configuration, UAT sign-off, Management dependencies and operational owners/change freeze.
- Added scheduler heartbeat plus `php artisan readiness:check` CLI gate; CLI exits non-zero while blocking failures remain.
- Added explicit Management dependency tracking: production backup owner/destination, APP_KEY DR custody, retention, RPO, RTO, max upload size and Recycle Bin retention. Dependencies can be Resolved or formally Risk Accepted; Pending blocks go-live.
- Added go-live operational ownership/configuration: deployment owner, rollback owner, business sign-off owner, smoke-test owner, support contact, planned window, rollback window and change-freeze confirmation.
- Added server-enforced final Go-Live review. Approval creates a fresh readiness snapshot and is refused unless all blocking gates pass.
- Added CSV UAT/readiness evidence export and browser Print/Save PDF support.
- Added UAT/readiness/go-live tables to the encrypted application backup scope.
- Added `UAT_EXECUTION_GUIDE.md` and `GO_LIVE_RUNBOOK.md`.
- Added v12 feature-test source for UAT authorization/evidence/sign-off, dependency updates and blocked go-live approval.
- Bumped application version `11.00 -> 12.00`.

### Important

v12.00 delivers the **UAT/go-live execution and evidence system**. It does not falsely mark acceptance cases Passed. Real staging execution, actual restore/integration/network tests and business usability sign-off are still required before production go-live.

## 11.00 - 2026-09-07 - Major

**Release:** Backup, Restore & Disaster Recovery

- Added `backup_runs` and `restore_verifications` for recoverable backup history, integrity verification and restore-test evidence.
- Added encrypted application-native `.kpbackup` archives for portal DB/metadata, System Settings/configuration and audit/security records.
- Added protected-local or external/NAS filesystem backup destination configuration with public-web-root protection and explicit responsible-owner field.
- Added Super Admin `Settings -> Backup & DR` UI for backup scope, destination, daily/weekly/monthly schedules, retention windows, RPO/RTO targets and external-source backup responsibility.
- Schedules are OFF by default and all retention/RPO/RTO defaults are `0` = Policy Pending, so this release does not invent Management policy.
- Every successful backup is automatically read back, decrypted, payload-checksummed and table-count verified; Super Admin can also manually Verify and Download encrypted backup files.
- Added inner compressed-payload SHA-256 plus outer backup-file SHA-256. Backup archives are encrypted using APP_KEY; APP_KEY itself is intentionally excluded and must be held in separate DR custody.
- Added hourly `backup:scheduled` scheduler scan with due daily/weekly/monthly creation, approved-retention pruning and RPO monitoring. Manual backups are never auto-pruned.
- Added backup-failure and RPO-warning events to the existing Portal/Email/WhatsApp/Text SMS notification routing matrix, with RPO warning throttling.
- Added guarded `backup:restore-file` console restore for a fresh migrated database. Production restore requires maintenance mode, explicit confirmation and `--force-production`.
- Restore inserts only whitelisted portal tables, verifies restored row counts and appends a post-restore audit event.
- Added UI restore-test verification records with result, duration, target environment and evidence notes; DR readiness compares latest backup age against configured RPO and latest passed restore duration against configured RTO.
- Added explicit backup-boundary documentation: NAS/Drive/YouTube source bytes remain owned by source-system backup processes; media bytes require storage-level backup and are not embedded in the metadata archive.
- Added v11 feature-test source covering Super Admin authorization, encrypted backup/integrity verification, fresh-database restore, Policy Pending defaults and RPO/RTO readiness.
- Bumped application version `10.00 -> 11.00`.

### Deployment note

Run migrations, keep the scheduler/queue healthy, open `Settings -> Backup & DR`, choose the approved destination/scope and leave schedule/retention/RPO/RTO values at their Policy Pending defaults until Management/IT approves them. Create and verify a manual backup first, then perform an actual staging restore into a fresh migrated database using the same APP_KEY and record the restore verification evidence before production sign-off.

## 10.00 - 2026-09-07 - Major

**Release:** Integrations & Storage Health

- Added `integration_connections`, `media_sources` and `integration_health_checks` for first-class source/integration tracking.
- Added a default Portal Local Media Storage connection and migrated existing physical file paths into primary media-source records without moving source bytes.
- Added Local/NAS source integration with root-scoped path validation, storage capacity/free-space reporting and protected in-portal file delivery.
- Added Google Drive reference/access/embed support using Drive file IDs/URLs. Public references can be checked without credentials; API key or encrypted access-token modes are supported, with account/quota health when OAuth-style access token is configured.
- Added YouTube reference/embed/stream support using normalized video IDs/URLs and oEmbed availability checks.
- Added multiple sources per logical media asset; an authorized lifecycle manager can add, disable/enable, make primary, remove, retry-check or replace/repair source references from File Details.
- Added reference-only logical asset creation for NAS/Drive/YouTube/Local sources without duplicating the source bytes into portal storage; configured mandatory metadata rules still apply.
- Added source states Active / Inactive / Missing / Broken with Last Check, Last Success and Broken Detected timestamps.
- Added `Integrations & Health` admin dashboard with connection health, source issue queue, storage capacity/used/free metrics, configurable check/sync frequency and storage-warning threshold.
- Added scheduled `integrations:health-check` every 15 minutes; each connection/source is checked only when its configured freshness interval is due.
- Added owner + Super Admin alert routing for newly Missing/Broken sources and connection/storage warnings through the existing Portal/Email/WhatsApp/Text SMS event matrix. Recovery can also generate a file-update notification.
- Added repair/retry/replace workflow and audit events for integration create/update/delete/check and source add/update/check/remove actions.
- Added source type/status data to Meilisearch documents so alternate linked sources participate in source filtering/indexing after Search sync.
- Added Super Admin report-summary metrics for integration count, degraded/unavailable integrations, broken sources and aggregate integration capacity/free space.
- Added focused v10 feature-test source for encrypted integration credentials, source authorization/multiple sources, source disable/missing detection and Department Admin configuration masking.
- Bumped application version `09.00 -> 10.00`.

### Deployment note

Run migrations, keep both queue worker and scheduler healthy, configure connections under `Integrations & Health`, and run `Settings -> Search -> Sync Settings to Meilisearch` once so linked source types/statuses are indexed. Stage-test NAS mounts/permissions, Google Drive credential mode, YouTube embeds, missing/broken detection, notifications and repair workflow before production.


## 09.00 - 2026-09-07 - Major

**Release:** Organization, User Lifecycle & Access Maturity

- Added Active / Disabled / Inactive user lifecycle with status reason/history, session revocation and protected-access transition.
- Added operational asset custodian (`owner_user_id`) separate from immutable upload attribution. Disabling/inactivating or transferring a user with owned assets requires a same-department successor; uploader audit history is preserved.
- Added Department -> Sub-department -> Team hierarchy and per-user organization-unit assignment.
- Added controlled department transfer: approved protected entitlements are revoked, pending/more-info requests are cancelled and operational ownership is transferred before the user moves.
- Added custom Permission Sets that can reduce base-role privileges without escalating beyond the assigned role. Core upload/category/policy/lifecycle/delete routes enforce those reductions.
- Added user access-review administration with role/status/department/unit/permission-set/last-login visibility and CSV export. CSV user import is included; existing-user department/lifecycle changes are deliberately rejected from CSV and must use the controlled UI.
- Added Super Admin one-time temporary password issuance with mandatory change-on-login and immediate session revocation.
- Added failed-login lockout, disabled/inactive login blocking, configurable password minimum and inactivity session timeout under `Settings -> Security & Access`.
- Added Active Sessions visibility, individual session logout, Logout All Other Sessions and Super Admin Logout All User Sessions.
- Added optional temporary protected-access expiry on approval plus scheduled automatic revoke/notification. Default expiry remains `0` (no automatic default) until Management approves a formal duration.
- Added short-lived signed protected-download links, while delivery endpoints still revalidate the active entitlement.
- Added bulk protected access request by Event/Prasang, Category or Sub-category with an Admin-configurable maximum batch size.
- Added time-window delegated approvals: Department Admin can delegate approval authority to an active same-department user; decisions record the delegation used.
- Added notification routing to active delegates for new/resubmitted protected requests.
- Added focused v09 feature-test source for hierarchy, user lifecycle/ownership transfer, controlled department transfer, temporary expiry and delegated approval authorization.
- Bumped application version `08.00 -> 09.00`.

### Deployment note

Run migrations and keep the scheduler service healthy so temporary approvals expire automatically. Review `Settings -> Security & Access` before production. Management has not approved a mandatory protected-access duration, so the default remains `0`; reviewers may still assign explicit expiry hours. Stage-test disabled login, lockout, session timeout, ownership succession, controlled department transfer, bulk access and delegated approvals before rollout.


## 08.00 - 2026-09-07 - Major

**Release:** Notifications, Audit & Reports Completion

- Connected Protected access request/decision events to the Central Admin event-wise channel matrix.
- Added queued external delivery workers for SMTP Email, WhatsApp HTTP/Meta-style endpoints and generic HTTP Text SMS; Portal notifications remain synchronous.
- Added per-user channel/category notification preferences; Central Admin master channel/event switches always take priority.
- Added Notification Center panel with read/unread filters, categories and preference controls.
- Added provider delivery tracking (`queued/sent/skipped/failed`, attempts, recipient, provider, error) and Super Admin delivery report.
- Replaced placeholder notification tests with actual Portal delivery or queued provider test delivery.
- Added configurable pending-access escalation (first delay, repeat interval, max escalations), scheduled every 15 minutes with a dedicated production scheduler service.
- Added file-update notification events for new/restored versions and archive status changes.
- Added role-scoped Dashboards & Reports for Super Admin, Department Admin and users.
- Added Access/Download report and Activity/Security report with authorized CSV exports; browser Print/Save PDF is provided. Excel/server-generated PDF export remains pending.
- Added Notification Delivery report for Super Admin.
- Expanded audit coverage to login/logout/failed login, uploads, profile/password, user role/department, department/category/master-data/settings/font changes, report exports and v08 notification settings.
- Added audit Who/What/When + IP + session + source context.
- Added SHA-256 append-only audit hash chain verification. Production MariaDB/MySQL additionally receives DB triggers rejecting UPDATE/DELETE on `audit_logs`; model-level immutability protects application writes in all environments.
- Added Super Admin Audit Integrity verification UI/report.
- Added focused v08 feature-test source for notification routing/preferences/escalation, audit hash integrity/immutability and role-scoped reports.
- Added `scheduler` service to Docker Compose for escalation/scheduled tasks.
- Bumped application version `07.00 -> 08.00`.

### Deployment note

Run migrations, keep both `worker` and new `scheduler` services healthy, configure/test providers under `Settings -> Notifications`, then validate the Delivery Report before enabling external channels for production events. Audit retention is deliberately not automated until Management approves the retention period.


## 07.00 - 2026-09-07 - Major

**Release:** Upload, Bulk Operations & Integrity Completion

- Added Central Admin `Settings -> Upload & Integrity` controls for allowed extensions, application-level max file size, max batch count, simple/chunk threshold, chunk size (5-20 MB), retry count and duplicate-warning controls.
- Upload policy is enforced server-side for direct uploads, resumable uploads and replacement-version uploads; client checks are convenience only.
- Added upload preflight so disallowed file types/sizes are reported before transfer and visible same-name + same-size candidates can be warned without exposing Private metadata.
- Retained real upload progress with transferred bytes / total bytes + percentage for both overall queue and individual files.
- Hardened resumable uploads with per-user manifests, exact expected chunk count, chunk sequence validation, assembled-byte verification and protection against settings/file changes during resume.
- Added Bulk Edit for metadata, free tags, category/subcategory move, Super Admin department ownership transfer, Archive/Unarchive and Public/Protected/Private + download policy changes.
- Bulk operations enforce department ownership server-side; Department Operator cannot bulk archive and only Super Admin can transfer ownership across departments.
- Added hierarchy-safe bulk metadata changes, including automatic descendant clearing when a parent location is cleared and validation that selected State/City/Mandir relationships remain valid.
- Added append-only audit records for every affected asset and batch search re-indexing after bulk operations.
- Refined SHA-256 exact duplicate detection so Central Admin can enable/disable it; exact duplicate matching is department-scoped and never automatically deletes files.
- Added optional pre-upload possible-duplicate warning based on same filename + size, visibility-scoped to the current user.
- Added database indexes supporting bulk scope and possible-duplicate lookup.
- Added v07.00 feature-test source for upload-policy authorization/preflight, department-scoped bulk edit, archive authorization, move hierarchy validation and Super Admin ownership transfer.
- Bumped application version `06.00 -> 07.00`.

### Deployment note

Run normal migrations, then review `Settings -> Upload & Integrity` as Super Admin before production uploads. `0` means no application-level file-size or batch-count limit, but reverse-proxy/PHP/container infrastructure limits may still apply. Stage-test direct upload, resumable upload/resume, replacement-version upload, all Bulk Edit operations and duplicate warnings before production.


## 06.00 - 2026-09-07 - Major

**Release:** Search & Discovery Completion

- Completed structured Browse/Search filters for file type, date range, access policy, department, year, country/state/city/mandir, Event/Prasang, Guruji/Person, language, media type, uploader/owner, source and asset status.
- Added explicit Search Everywhere vs Current Department scope; Current Department is enforced server-side and respects existing Public/Protected/Private visibility rules.
- Added user-owned Saved Searches with create/apply/delete UI and backend ownership protection.
- Added Favorites/Bookmarks with per-user toggle, favorite quick view and count.
- Added Recently Viewed tracking with per-user quick view ordered by latest view time.
- Added active-filter chips, Clear All, advanced filter panel, responsive search/filter layout and improved empty-state guidance.
- Added Recently Updated sort alongside Best Match/Newest/Oldest/Name/Size options.
- Added uploader name and structured metadata aliases to Meilisearch documents; alias text also participates in transliteration indexing.
- Extended Meilisearch filterable attributes with uploader, date range and all structured metadata filters used by the UI.
- Improved database fallback search to cover description, category/subcategory, event, person, location, language and uploader names when the search engine is unavailable.
- Added search-focused database indexes for uploader/date, department/year, event/language and source/status combinations.
- Added v06.00 feature-test source for saved-search ownership, favorite visibility/security and recent-view upsert behavior.
- Preserved both Admin-selectable search modes: Option B Meilisearch and Option E Hybrid; Semantic/AI remains deferred/OFF.
- Bumped application version `05.00 -> 06.00`.

### Deployment note

Run migrations, then open `Settings -> Search` as Super Admin and run `Sync Settings to Meilisearch` once so uploader/alias/filter changes are applied and existing media is re-indexed. Validate Saved Search, Favorites, Recent, Current Department scope and advanced filters in staging before production.

## 05.00 - 2026-09-07 - Major

**Release:** File Lifecycle, Versioning & Recycle Bin

- Added immutable `media_file_versions` history with explicit `current_version` on every logical asset.
- New uploads automatically create version 1 history; existing assets are backfilled as v1 during migration.
- Added Changed By, Changed Date, original filename, checksum and Change Note per version.
- Added large-file version replacement using 10 MB chunked upload with real transferred-size / total-size + percentage progress.
- Restoring a historical version never overwrites history; it creates a NEW current version referencing the restored source version.
- Added authenticated historical-version download for authorized lifecycle managers.
- Normal delete now uses Laravel Soft Deletes and moves assets to `Settings -> Lifecycle / Recycle Bin` without erasing stored bytes.
- Department Admin can restore Recycle Bin items owned by their department; Super Admin can restore any item.
- Permanent delete is restricted to Super Admin, requires prior Recycle Bin state, deletes all stored version bytes and is audited.
- Added Archive / Unarchive actions while preserving the pre-archive asset status; archived assets remain searchable with explicit Archived status.
- Refined duplicate detection by persisting `duplicate_of_id` and showing a user-facing Potential Duplicate warning on media cards/details.
- Added audit events for version create/restore, archive/unarchive, Recycle Bin move/restore and permanent deletion.
- Added v05.00 lifecycle feature tests covering initial history, soft delete, restore, permanent-delete authorization and archive/unarchive behavior.
- Bumped application version `04.00 -> 05.00`.

### Deployment note

Run the normal Laravel migrations. Existing assets are not moved; each current file path is registered as immutable version 1 history. Recycle Bin auto-purge is intentionally disabled until Management approves the retention period. Perform staging UAT for version upload/restore and permanent deletion before production use.

## 04.00 - 2026-09-07 - Major

**Release:** Metadata & Master Data Foundation

- Added controlled `master_data_values` model/table for Country, State, City, Mandir, Event / Prasang, Guruji / Person, Language and Media Type.
- Added Country -> State -> City -> Mandir hierarchy validation.
- Added aliases, code, active/inactive and safe delete behavior for master values.
- Added Super Admin `Settings -> Metadata & Master Data` UI.
- Added UI-configurable required metadata rules and year range.
- Added Year, location hierarchy, event, person, language, media type, description, internal remarks, source type and asset status to media records.
- Added backend mandatory-metadata enforcement to both normal and resumable chunk upload flows.
- Added metadata fields to media preview/details.
- Added structured metadata to search documents and Meilisearch searchable/filterable settings.
- Added exact search field `year` to the managed exact-field list.
- Added notification-channel configuration foundation for Portal, Email, WhatsApp and Text SMS.
- Added Super Admin `Settings -> Notifications` UI with channel ON/OFF, provider settings, encrypted credential storage and per-event channel matrix.
- Provider delivery workers for Email/WhatsApp/SMS are deliberately deferred to the Notifications module; v04.00 only establishes safe configuration and routing foundations.
- Bumped application version `03.00 -> 04.00`.

### Deployment note

Run migrations, then configure official master lists under `Settings -> Metadata & Master Data`. Existing files keep nullable structured metadata and are not invalidated. New uploads follow the configured mandatory rules. Open `Settings -> Search` and run `Sync Settings to Meilisearch` once so new metadata attributes are applied. Configure notification providers under `Settings -> Notifications`; leave Email/WhatsApp/SMS OFF until credentials/provider delivery are validated in staging.

## 03.00 - 2026-09-07 - Major

**Release:** Core Access Policies & Protected Approval Workflow

- Added Public / Protected / Private access policy fields to media files; existing media defaults to Public during migration.
- Added separate per-file `download_allowed` control.
- Added upload UI access-policy selection with policy guidance.
- Added owner-side per-file policy editing from the file preview/details modal.
- Added centralized `MediaAccessService` so browse/search visibility, thumbnail, preview/streaming, single download and bulk ZIP use the same backend authorization rules.
- Private files are hidden from other departments, including database fallback search and visibility-scoped category/stat counts.
- Protected files show metadata but withhold real thumbnail/preview/download until access is approved.
- Added View Only and View + Download protected-access requests.
- Added owner Department Admin / Super Admin Approve, Reject and More Information actions.
- Added requester resubmission flow after More Information/Reject and download-upgrade requests after prior view-only approval.
- Added in-app portal notifications with unread counter and mark-read/mark-all-read actions.
- Added `media_access_requests`, `portal_notifications`, and append-only application `audit_logs` foundation tables.
- Added audit events for access requests/decisions, media policy changes, authorized previews/downloads and bulk ZIP downloads.
- Added access-policy filter in Browse and access badges/locked-state UI on media cards.
- Added Meilisearch `access_policy` document/filter support so search indexing can respect private visibility.
- Added v03.00 feature tests for protected/private access rules and owner-department approval boundaries.

### Deployment note

Run normal migrations. Then Super Admin should open `Settings -> Search` and run `Sync Settings to Meilisearch` once so the new `access_policy` filterable attribute is applied and existing media is re-indexed. Existing files are migrated as Public to preserve current availability; owners can change policy from the file detail modal.

## 02.01 - 2026-09-06 - Minor

**Release:** UI/UX, Font Management & Advanced Search Foundation

- Bumped application version from `02.00` to `02.01`; System Information continues to show current, previous, release type/date and release name.
- Added Super Admin `Settings -> Appearance -> Fonts` control center.
- Added UI-configurable Global, English, Hindi and Gujarati font assignments.
- Kept Hind Vadodara as the default Global/Gujarati font.
- Added self-hosted Fontsource package definitions for Hind Vadodara, Noto Sans Gujarati, Hind, Noto Sans Devanagari, Inter and Roboto.
- Added secure custom font upload/activate/deactivate/delete support for WOFF2/WOFF/TTF/OTF, including signature validation and live previews.
- Removed runtime Google Fonts and Unsplash dependencies from the application UI.
- Added lazy loading/code splitting for heavy dashboard panels and modals.
- Removed browser-side JSZip bulk packaging; bulk ZIP requests are now server-controlled.
- Routed local media preview/download/thumbnail traffic through authenticated delivery routes, preparing v03.00 access-policy enforcement.
- Moved the Docker media bind mount to a private media disk and explicitly deny legacy `/storage/uploads` web access, while keeping the same host uploads directory.
- Added HTTP Range support for media preview streaming.
- Reworked upload progress to show real transferred size and percent at batch and file level.
- Added resumable 10 MB chunk uploads, server status lookup, retry, cancel/cleanup and user-isolated chunk sessions.
- Increased resumable chunk ceiling to support very large AV files.
- Added background queue worker processing for SHA-256 checksum, duplicate candidate metadata, thumbnails, image dimensions, ffprobe media metadata and search indexing.
- Added database indexes and removed category/subcategory per-row count queries by using eager `withCount`.
- Added Super Admin `Settings -> Search` control center with guides/examples and feature toggles.
- Added Option B Meilisearch and Option E Hybrid (non-AI in this release).
- Added fuzzy/typo-tolerant search, search-as-you-type, filters, best-match behavior, synonyms, cross-language aliases and transliteration indexing.
- Added UI-managed exact-field list for disabling fuzzy matching on strict indexed attributes.
- Added search engine pipeline ON/OFF, global search UI ON/OFF and department-filter ON/OFF controls.
- Added Meilisearch service and persistent index volume to Docker Compose, plus database queue worker.
- Semantic/vector AI search remains deliberately OFF/deferred as approved.

### Deployment note

Run normal migrations. Docker/Coolify must be able to install the new Fontsource npm dependencies and pull the Meilisearch image. After deployment, Super Admin should open `Settings -> Search` and run `Sync Settings to Meilisearch` once to apply settings and re-index existing media.

## 02.00 - 2026-09-06 - Major

**Release:** Security, Roles & Department Foundation

- Established project versioning with baseline `01.00` and current release `02.00`.
- Added `config/version.php` and root `VERSION` source markers.
- Added Admin/Settings **System Information** card showing application version, release type, release date, release name and previous version.
- Added Department data model and database table.
- Added protected `Unassigned` system department for migrated/non-admin users.
- Renamed legacy application roles:
  - `admin` -> `department-admin`
  - `uploader` -> `department-operator`
- Added department assignment to users and Super Admin department management.
- Added department ownership to media files; existing files migrate to the protected `Unassigned` department.
- Department Admin bulk deletion is restricted to files owned by that admin's department.
- Added server-side role middleware to upload, delete, category, role and department mutation routes.
- Restricted role simulation endpoint to Super Admin.
- Prevented self-role changes from the admin console.
- Prevented non-Super Admin users from receiving the complete user directory in dashboard props.
- New registrations default to Viewer and are assigned to the system `Unassigned` department.

### Deployment note

Run the normal Laravel migrations after deploying this release. Existing `admin` and `uploader` users are automatically migrated to the BRD-aligned role names.
