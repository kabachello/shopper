# Known issues (to investigate later)

Issues found while building the Shopper app, that are not blocking it right now. Most of them concern the MCP servers (beta) or the platform core.

## WorkbenchMCP (`axenox.GenAI.ide_mcp_server`)

### Memory leak of ~15 MB per tool call

DevMan ticket #3600. The stdio server crashes with `MCP transport closed before the tool responded` once PHP `memory_limit` is reached (Fatal error in `vendor/mcp/sdk/src/Server/Transport/StdioTransport.php:185`, written to stderr only - nothing in the workbench log). Memory grows linearly with every tool call, even for identical calls. Suspected cause: workbenches created per call by `McpWorkbenchScope` are kept alive by static caches (e.g. the per-workbench cache in `MetaObjectFactory`).

Workaround: CLI `memory_limit` raised to 1G; reconnect the server after a crash.

### `WriteModelData` does not validate relation values

Creating `exface.Core.DATATYPE` rows with `PROTOTYPE` = `exface/core/DataTypes/IntegerEnumDataType.php` (a non-existing prototype) succeeded. The error only surfaced later when loading an object using the data type: `Datatype "exface/core/DataTypes/IntegerEnumDataType.php" not found in app exface.Core`. Similarly, an attribute was saved with a non-existing `DATATYPE` UID without any error. The tool should validate relation values (at least against the related object) before saving.

### `ReadModelData` returns empty values for unknown expressions

Reading `exface.Core.ATTRIBUTE` with the column `DATATYPE__ALIAS_WITH_NS` returned the column with empty values for every row instead of an error or the actual alias. `DATATYPE__ALIAS` worked. The same happened for `NAME` on `exface.Core.CONNECTION` (not an attribute there). Invalid or non-resolvable expressions should produce a clear error.

### Creating an AI agent silently creates a disabled version

Creating an `axenox.GenAI.AI_AGENT` row automatically adds an empty, disabled version `1.0`. Creating the "real" version `1.0` afterwards resulted in two versions with the same number, and `AiFactory` picked the disabled one: `AI task handler '...' is disabled. Select an enabled version.` The tool description (or the agent object) should mention the auto-created version, so it is updated instead of duplicated - or duplicates of the same version number should be rejected.

### No delete operation

`WriteModelData` only supports `create` and `update`. Removing a duplicate behavior required an ad-hoc DataSheet script. Deleting model records (at least within the app being developed) should be supported - ideally with a confirmation flag.

### `ValidateUxon` does not check attribute aliases of nested data widgets

The default editor of `kabachello.Shopper.offer` with columns and sorters over `CREATED_ON` validated without errors, although the attribute is called `created_on` in this app. The error only showed up when instantiating the widget: `Attribute CREATED_ON specified for widget DataColumn not found`. Unknown property names were detected correctly.

## DevManMCP

- `GET projects/list` fails with HTTP 500: response schema expects `state` as string enum (`"10"`, `"40"`, ...), but integers are returned.
- `PUT tickets/create` fails with `Missing required header "Content-Type"` unless `{"Content-Type": "application/json"}` is passed explicitly in `headers`. The tool could set it automatically for JSON bodies.
- `PUT tickets/create` returns `200` with an empty body - the ID of the new ticket has to be looked up via `tickets/list`.
- `GET tickets/list` with `{"contents": "MCP", "limit": 30}` failed with `ERROR: The HTTP connector could not complete the request` (Log ID `0D4F4A81`), while other `contents` searches worked.

## Platform core

### Base object behaviors created in app `exface.Core`

The behaviors generated for the data source base object `kabachello.Shopper.shopper_base` ("Optimistic locking" TimeStampingBehavior and "Object info" GlobalActionsBehavior) were saved with `APP` = `exface.Core` instead of `kabachello.Shopper`. They would not be exported with the app. Fixed manually for this app.

### OrderingBehavior ignores creates without UID column

`OrderingBehavior` skips data sheets without a UID column ("Cannot order objects with no Uid attribute"). For auto-increment objects, a create sheet built in code without the (empty) `id` column will not get order numbers. Editors in the UI include the UID column, so this mostly affects code. Either document this or let the behavior handle creates without UID columns.

### Saved table setups fail outside of a user session

Reading the data of the `exface.Core.WIDGET_SETUP` table inside the `DataTableConfigurator` of any table fails in a CLI workbench with `Subquery returns more than 1 row - SQL error code 1242` (Log ID `6EB94FA7`). Probably the `WIDGET_SETUP_USER__*` columns are not unique without a real user. Not verified in the browser.

### Installation without `DEFAULT_LLM_CONNECTION`

AI agents shipped without a connection (as recommended for apps) fail with `No connection found for agent ...` if the installation has no `DEFAULT_LLM_CONNECTION` in `config/axenox.GenAI.config.json`. Locally set to `chatgpt_default`. Installation docs of apps with agents should mention this.
