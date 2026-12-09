# WebMCP — browser agents and the Asset Library

This answers F40 of the 8 December 2026 review: *"Provide the supported
browser/client, registration contract and permission-preserving WebMCP
invocation evidence."*

---

## What it is

The portal has offered its tools over MCP since v19 — but only to a client
outside the browser, holding a token. F40 asked for the other case: an agent
running **inside the page**, as the person who is already signed in.

That is what the WebMCP bridge is. The same nineteen tools, the same server
code, no token, no new authority.

## The one property that matters

**The bridge adds no permission that the signed-in person does not have.**

Every call goes to `/webmcp/call`, an ordinary session-authenticated route.
`PortalTools` resolves the acting user from the request, exactly as it does
for a token. So the agent gets that person's role, their department, their
access policies, their approval requirements and their audit trail.

There is no service account, no shared key and nothing in the page to steal.
An agent that can delete a folder is an agent being driven by somebody who
could delete that folder by clicking.

The audit entry says `webmcp.tool.called` rather than the ordinary action, so
the record distinguishes an agent acting for someone from that person acting
directly. The action is equally theirs either way; knowing which it was is
the kind of thing an audit is for.

## Registration contract

On every page load the bundle calls `registerWebMcp()`, which:

1. `GET /webmcp/contract` — the tool list with JSON Schemas, the endpoint, and
   who the session says you are.
2. Registers every tool with `navigator.modelContext.registerTool(...)` when
   the browser implements the draft API.
3. Sets `window.assetLibraryModelContext` regardless, so a client that does
   not implement the draft API can still find and call the tools.
4. Sets the registration markers on `<html>`:

   ```html
   <html data-model-context="asset-library-webmcp" data-model-context-version="1.0">
   ```

The review looked for a marker in the dashboard bundle and found none. That
is the marker, and it is set from the contract rather than hardcoded, so it
cannot be present while the bridge is not.

### Reading the contract without a tool call

```
GET /webmcp/contract
```

```json
{
  "bridge": {
    "name": "asset-library",
    "title": "SMVS Asset Library",
    "version": "1.0",
    "protocol": "webmcp-draft",
    "endpoint": "https://kp.divyajivan.com/webmcp/call",
    "authority": "session",
    "acting_as": { "name": "...", "role": "department-admin", "department": "Multimedia" },
    "destructive_tools": ["delete_folder", "trash_files"]
  },
  "tools": [ { "name": "search_files", "inputSchema": { ... }, "annotations": { "readOnlyHint": true } } ]
}
```

An agent can read this and decide whether the page is worth engaging with
before it does anything at all.

### Calling a tool

```
POST /webmcp/call
{ "name": "search_files", "arguments": { "query": "aarti", "limit": 5 } }
```

The answer is the MCP tool-result shape: `isError`, `content`, and
`structuredContent` when it succeeded. A refusal — a missing required
argument, a role that may not do this, an asset the person cannot see — comes
back as `isError: true` with a readable message, not as an HTTP failure,
because a refusal is the portal answering rather than the server breaking.

### From the page

```js
const tools = window.assetLibraryModelContext.listTools();
const result = await window.assetLibraryModelContext.callTool('search_files', { query: 'aarti' });
```

## Destructive tools ask first

`delete_folder` and `trash_files` prompt before they run. The server would
allow them — the person is allowed — but *"the agent was permitted to"* and
*"the person meant it"* are different claims, and only one of them should be
enough to empty a folder.

A page with no `window.confirm` (a headless harness) treats consent as
already given: there is nobody to ask, and the server has already decided the
person is allowed.

## Supported browsers and clients

The draft `navigator.modelContext` API is not yet in any shipping browser.
That is why the bridge has two halves, and why the second one is not a
fallback so much as the part that works today:

| Client | How it reaches the tools | Status |
|---|---|---|
| A browser that implements the WebMCP draft | `navigator.modelContext` | Registered automatically when present |
| A browser extension agent | `window.assetLibraryModelContext` | Works now |
| An in-house script or automation driving the page | `window.assetLibraryModelContext` | Works now |
| A test harness / Playwright | `window.assetLibraryModelContext` | Works now |
| An agent outside the browser | the MCP endpoint at `/mcp` with a token | Unchanged since v19 |

**For acceptance:** open the portal signed in, and in the browser console:

```js
document.documentElement.dataset.modelContext
// "asset-library-webmcp"

window.assetLibraryModelContext.listTools().length
// 19

await window.assetLibraryModelContext.callTool('list_departments', {})
// { isError: false, structuredContent: { ... } }
```

Then sign in as a Viewer or Member and run a write tool. It refuses, with the
same message the screen would give — which is the permission-preserving
evidence the review asked for.

## Where the code is

| | |
|---|---|
| Tool definitions | `app/Mcp/ToolRegistry.php` |
| Tool implementations | `app/Mcp/PortalTools.php` |
| Shared dispatch (arguments, refusals) | `app/Mcp/ToolDispatcher.php` |
| Token endpoint | `app/Http/Controllers/McpController.php` |
| Browser bridge endpoint | `app/Http/Controllers/WebMcpController.php` |
| In-page registration | `resources/js/webmcp.ts` |
| Tests | `tests/Feature/WebMcpTest.php` |

Both front doors share `ToolDispatcher`. Two copies of "check the arguments,
run it, turn a refusal into an answer" would be two places for a check to go
missing, and the December review found exactly that bug once already (F07).
