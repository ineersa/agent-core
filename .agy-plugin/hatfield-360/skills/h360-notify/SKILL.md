---
name: h360-notify
description: Send an explicit notification to the Hatfield 360 desktop app
argument-hint: "<title> | <body>"
disable-model-invocation: true
---

Send an explicit notification to Hatfield 360 using the `hatfield-360_h360` MCP server's `h360_notify` tool.

Arguments: `$ARGUMENTS`

If a `|` separator is present, use the text before `|` as `title` and the text after `|` as `body`; otherwise use a concise title and the full argument as `body`. Report the result concisely.
