---
title: Swimlanes
parent: Tools
nav_order: 4
description: List, create, update, and delete Kanboard swimlanes.
---

# Swimlanes

Four tools cover swimlanes. Creating, updating, and deleting them requires a project manager (or an app admin). Listing is a read tool.

| Tool | Description | Example |
| --- | --- | --- |
| `get_swimlanes` | List active swimlanes | "Show me all team swimlanes" |
| `create_swimlane` | Add a swimlane | "Create a Frontend Team swimlane" |
| `update_swimlane` | Rename or change a swimlane | "Rename Mobile Team to Cross-Platform Team" |
| `delete_swimlane` | Remove a swimlane | "Delete the inactive team swimlane" |

`get_swimlanes` lists the active swimlanes, in board order. Set `include_inactive` to `true` to add the disabled ones, for example to find one to rename or delete.
