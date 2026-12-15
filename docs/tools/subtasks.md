---
title: Subtasks
parent: Tools
nav_order: 6
description: List, create, update, and delete subtasks on a task.
---

# Subtasks

Five tools cover subtasks on a task.

| Tool | Description | Example |
| --- | --- | --- |
| `get_subtasks` | List subtasks on a task | "Show the subtasks for task #123" |
| `get_subtask` | Read one subtask | "Show subtask #45" |
| `create_subtask` | Add a subtask | "Add a subtask called Write tests" |
| `update_subtask` | Change a subtask, including status or assignee | "Mark the Write tests subtask done" |
| `delete_subtask` | Remove a subtask | "Delete the obsolete research subtask" |

`get_subtasks` and `get_subtask` are read tools. They return only subtasks on boards the token user can see. Each subtask includes id, task id, title, assignee id, username, name, status, status name, time estimated, time spent, and position. Timer fields from the browser session are omitted.

`create_subtask`, `update_subtask`, and `delete_subtask` need the same access as updating the parent task. A custom role limited to assigned tasks can change subtasks only on tasks assigned to that user.

`create_subtask` requires `task_id` and `title`. Optional fields are `user_id` (0 or omit for unassigned), `time_estimated`, `time_spent`, and `status` (0 todo, 1 in progress, 2 done). A positive `user_id` must be an assignable project member.

`update_subtask` requires `subtask_id`. Optional fields are `title`, `user_id`, times, `status`, `position`, and `task_id` to move the subtask onto another task the caller can update.
