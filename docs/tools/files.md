---
title: Task files
parent: Tools
nav_order: 7
description: List, download, upload, and delete files attached to a task.
---

# Task files

Five tools cover attachments on a task. Project files are not included.

| Tool | Description | Example |
| --- | --- | --- |
| `get_task_files` | List files on a task | "List attachments on task #123" |
| `get_task_file` | Read one file's metadata | "Show details for file #9" |
| `download_task_file` | Download file contents as base64 | "Download the design PDF from that task" |
| `create_task_file` | Upload a base64-encoded file | "Attach notes.txt with this content" |
| `delete_task_file` | Remove a file | "Delete the outdated screenshot" |

`get_task_files`, `get_task_file`, and `download_task_file` are read tools. Metadata includes id, task id, filename, size, image flag, date, uploader id, username, and uploader display name. Storage path and etag are omitted.

`create_task_file` and `delete_task_file` need the same access as updating the parent task. A custom role limited to assigned tasks can change files only on tasks assigned to that user.

`create_task_file` requires `task_id`, `filename`, and `blob` (base64). The filename must not contain a slash, backslash, or null byte. The upload is attributed to the token user.

`download_task_file` returns `filename` and `blob`. A storage failure is a tool error.
