# AI buying assistant

The app `kabachello.Shopper` allows to watch offers for products and helps find the best-buy opportunities using Ai agents and the ExFace no-code platform for business web apps. 

## The platform

The platform core is available in `<installation_path>/vendor/exface/core`. All [core instructions](../../../exface/core/.github/copilot-instructions.md) MUST apply to this package as well!

## Global rules

- **Always follow** our [PHP](../../../exface/Core/Docs/developer_docs/code_conventions/PHP/Conventions.md) guidelines when writing PHP code
- **Always follow** [UXON instructions](../../../exface/Core/.github/instructions/uxon.instructions.md) when working with configurable model prototypes.
- **Always follow** [SQL migration instructions](../../../exface/core/.github/instructions/sql-migrations.instructions.md) when creating or changing DB tables, views, etc. in `Install/Sql`. The Workbench MCP cannot run DDL - all DB changes MUST be SQL migrations.
- Ask the **Workbench code reviewer** agent to review your changes and fix issues required for completion before you report your task as done.
- Use local **workbench MCP servers** to access (in particular to write!) model data!

## Testing

Follow the [Core testing instructions](../../../exface/core/.github/instructions/testing.instructions.md),
including targeted tests during implementation and combined affected-suite validation
once the implementation is stable.

