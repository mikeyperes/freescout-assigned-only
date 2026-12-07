# freescout-assigned-only

A FreeScout module that limits agents to the conversations assigned to them or that they watch, and gives each agent a personal Watching folder. Admins add or remove watchers on any conversation and can audit what an agent can see. It does not change mailbox access itself: an agent still sees only the mailboxes they belong to.

## Identity

- **Kind:** FreeScout module
- **Version:** 1.0.0 (`module.json`)
- **Requires:** FreeScout
- **Installed in:** `Modules/AssignedOnly` of the help desk

## Features

- **Assigned-only permission:** a user permission, "User can only see conversations assigned to them or that they watch". Every new non-admin user gets it. Their folders, counts and conversation access are limited to conversations assigned to them or that they follow. Main file: `Providers/AssignedOnlyServiceProvider.php`.
- **See-all permission:** "UNRESTRICTED — Can see ALL conversations in their mailboxes", which overrides the restriction for that user.
- **Watching folder:** a personal folder in each mailbox's sidebar listing the conversations the user follows.
- **Watcher notifications:** a follower who has assigned-only still gets the "followed conversation updated" notifications that FreeScout would otherwise drop.
- **Watchers line and menu:** a conversation shows its watchers under the subject; admins add or remove watchers from the conversation's action menu.
- **Access audit:** from a user's profile menu, admins open a page listing which conversations that user can see and why. Main file: `Http/Controllers/AssignedOnlyController.php`.

## How it is used

| Action | Path | Who |
| --- | --- | --- |
| Add or remove a watcher | `POST /assignedonly/toggle-follower` (`conversation_id`, `user_id`, `action` = `add` or `remove`) | Admins |
| Access audit for a user | `GET /assignedonly/access-audit/{user_id}` (route `assignedonly.access_audit`) | Admins |

Both need a signed-in user (`web`, `auth`).

## Settings

- The two permissions are set per user in FreeScout under **Manage → Users → Permissions**.

## Stored data

- No tables of its own. Watchers are FreeScout's `followers` rows; the Watching folder is a FreeScout folder of type `42`.
- `Database/Migrations/2026_03_05_000000_add_only_assigned_to_users.php` is kept as an empty migration: it once removed the version 1 `only_assigned` column.

## Extension points

It hooks FreeScout's filters and actions: `user_permissions.list`, `user_permissions.name`, `user.create_save`, `mailbox.folders`, `mailbox.main_folders`, `folder.type_name`, `folder.type_icon`, `folder.conversations_query`, `folder.conversations_order_by`, `folder.update_counters`, `folder.count`, `folder.only_assigned_condition`, `conversation.is_user_assignee`, `subscription.users_to_notify`, `conversation.after_subject`, `conversation.append_action_buttons`, `user.profile.menu.after_profile` and `javascript`.

## Code layout

- `Providers/AssignedOnlyServiceProvider.php`: the permissions, folders, counts and notifications.
- `Http/Controllers/AssignedOnlyController.php` and `Http/routes.php`: the watcher toggle and the access audit.
- `Resources/views/access_audit.blade.php`: the audit page.

## Tests

None in the module.
