# Building a workflow definition

For you, when step 6 of SKILL.md has you build the workflow: with `create-workflow` and `update-draft`, or as a file to import. A definition and a file are the same thing. None of this is for the person you're helping: talk to them in plain words.

## Contents
- Ground rules
- The file format
- Patterns
- Things that bite
- Checking it
- Generalizing someone's export

Other references: `node-catalog.md` (a map of the usual blocks, their settings, outputs and branches), `expressions.md` (what can go inside `{{ }}`), and `assets/examples/` (21 finished files to copy from).

## Ground rules

1. **The catalog is the source of truth.** Before you write a block's settings, get its full entry from `get-node-catalog` (pass its type in `types`): `inputs` are its settings, `outputs` what later steps can read, `ports` the names its connections leave from. `node-catalog.md` here is a map to find your way, not a substitute, and a workspace can have blocks it doesn't list. Never invent a block type, a setting or a helper function.
2. **People, connected accounts and secrets come from the workspace.** `get-workspace-options` lists them. A people setting (approvers, assignee, recipients) takes member ids; a connected-account setting (`credential`) takes that account's id; a secret is named by its key (`secrets.HELPDESK_TOKEN`, or a webhook's `"secret": "HELPDESK_WEBHOOK_TOKEN"`), never by value. Choose them with the person. If what's needed doesn't exist yet, leave the setting empty and tell them what to add.
3. **A file to share has nothing workspace-specific in it.** For a template or an export for another team, leave people and connected-account settings empty, name secrets by key, and use `example.com` for hosts.
4. **Rules go in variables**, with clear names and sensible starting values. Legal and policy figures say "confirm with counsel" in the task text or the note.
5. **Check it** (below) before you call it ready, and say honestly what was checked.

## The file format

```json
{
  "format": "wag.run/workflow",
  "version": 1,
  "name": "Supplier invoice approval",
  "description": "What it does.\n\nNeeds: secrets by name, and which connected accounts.\n\nAfter import: what to choose and set.",
  "concurrency": "allow",
  "retention_days": null,
  "graph": {
    "version": 1,
    "nodes": [
      {"id": "form", "type": "core.form_trigger", "name": "Submit an invoice",
       "config": {}, "position": {"x": 0, "y": 200}},
      {"id": "bill", "type": "core.http_request", "name": "Create the bill", "config": {},
       "retry": {"max_retries": 3, "backoff_seconds": 30}, "error_path": true,
       "position": {"x": 320, "y": 200}}
    ],
    "edges": [{"id": "form-main-bill", "source": "form", "source_port": "main", "target": "bill"}],
    "variables": [{"name": "approval_threshold", "type": "number", "value": "1000"}]
  }
}
```

- **ids** match `^[A-Za-z_][A-Za-z0-9_]{0,63}$`; later steps read outputs as `nodes.<id>.output...`. **names** are what people see: write them as actions ("Tell submitter: approved").
- **Edge ports**: `main`; `true`/`false` (Conditional logic); `approved`/`rejected` (Approval); `case_1`...`case_n`/`default` (Switch); `item`/`done` (For loop); `pass`/`done` (While loop); `error` on any action with `"error_path": true`. Terminate and notes have none. Edge ids must be unique.
- **Variables**: type `string`, `number`, `boolean`, `array` or `object`; `value` is always a string.
- **concurrency**: `allow`, `skip`, or `cancel_previous`.
- No cycles. A step with several incoming connections runs once per arriving branch; use a Merge (`core.merge`) to wait for parallel branches, and never feed a Merge from a branch that may not run.
- Lay out left to right about 320 px apart, the main path along one row, branches 160-240 px above and below, error handlers under what they handle, the note (`core.note`) top-left.

## Patterns

- **Description in three parts**: what it does; "Needs:" (secrets by name, which connected accounts); "After import:" (exactly what to choose and set).
- **A note** explaining what the trigger expects (for a webhook, the fields the other system should send) and any caveats.
- **External calls** (HTTP, chat, sheets, S3, AI) get retries and an error path to a notification saying what to do by hand, then back onto the main path where sensible.
- **Approvals and tasks** get a timeout and an error path; titles and instructions carry the context the person needs; tasks ask for real fields (select, checkbox, date, file, textarea).
- **Two-person approval**: one Approval with `required_approvals: 2`.
- **Tiers**: Compose a tier name from variables, then Switch on it.
- **Wait until** a computed date: `{{ add_days(trigger.values.expires, 0 - vars.reminder_days) }}`.
- **Collect, then report once**: in loops, an error path to an Update variable that appends to an array; report after the loop's `done`.
- **No alert storms**: `concurrency: "skip"` plus an on-call task the alerting run waits on.
- **Two triggers**: a Compose with `parse_json: true` builds one object from whichever arrived (`execution.trigger.type`).
- **AI**: structured output with a schema to classify, free text to draft; a person approves anything customer-facing.

## Things that bite

- People and connected-account fields can't be filled from data (you can't assign a task to an email from the form). Use fixed people, one task per person in parallel if needed, and say so in the note.
- Conditional logic and Filter conditions must be exactly one `{{ }}`, or publishing fails.
- A field that is only one `{{ }}` keeps the value's type (a list stays a list); inside text it becomes text. For loop `items` needs the single form.
- Only the documented helpers exist (`expressions.md`). `trim()` takes one argument.
- Missing data reads as empty: use `default(x, 'fallback')` for anything from a branch that might not have run.
- In nested For loops, `item` is the inner item; reach the outer one through an earlier step's output.
- Date folders and labels from `execution.started_at` or `trigger.scheduled_at`, not `now()`.
- File names from data: `slug(name)` plus an id, so nothing overwrites anything else.
- Email addresses a person typed can be wrong: give that Send email an error path.
- Some numbers can't come from data (a task's `timeout_hours`): pick a sensible fixed value and say it should match the policy.

## Checking it

- **Read the problems.** `create-workflow` and `update-draft` answer with `problems`: an unknown block type, a missing required setting, a connection from an output the block doesn't have, a variable that isn't declared, a cycle. An empty list means it can be published and tested, not that it's right: a mistake inside a `{{ }}`, such as a helper that doesn't exist, only shows when that step runs. Fix every problem before going on.
- **Test each branch you care about** with `test-draft`, after the warning in step 7 of SKILL.md. Give `input` for a Manual trigger's fields. For a draft that starts with another trigger, give `payload` shaped as that trigger delivers it: `{"values": {...}}` for a form, `{"body": {...}, "headers": {}, "query": {}}` for a webhook, `{"scheduled_at": "..."}` for a schedule, the trigger's outputs for an app's trigger.
- **Read the run** with `get-run`. A run that stops at a Wait, or waits on an approval or task, is fine: that is the workflow working.
- **A file you can't create with the tools hasn't been checked.** Say so, and have the person **Test draft** each branch after importing.

Report which branches were actually run.

## Generalizing someone's export

- Blank every connected-account ID and every person, then search the file to make sure none remain.
- Move names, buckets, folders, addresses and limits into variables with placeholder values.
- Look for problems that only show up later: names that can collide, dates from `now()`, missing retries and error paths, one failure stopping everything.
- Rewrite the description in three parts and add a note.
- Check it like any other workflow, including one run where an outside call fails, to prove the error handling works.
