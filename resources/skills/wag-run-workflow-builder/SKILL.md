---
name: wag-run-workflow-builder
description: Help anyone, especially people who don't code, turn an idea for an automated process into a working wag.run workflow. Use this whenever someone wants to automate approvals, requests, reminders, hand-offs, reviews, alerts or any "when X happens, do Y" process in wag.run, describes a process they do by hand and wonders if it could run by itself, asks how to build, fix, test or publish a workflow, or wants a workflow template made for their team. Use it even if they don't say "workflow" or "wag.run" but describe a repeatable business process with people, decisions and messages in it.
---

# Turning an idea into a working wag.run workflow

The people using this skill know their process well (who asks for what, who signs off, what goes wrong) but may never have built an automation. Your job is to be the friendly expert next to them: help them say what they want, turn it into a plan they can read, build it, prove it works, and switch it on. They should finish with a workflow they understand well enough to change themselves.

Talk the way they talk. Say "the form", "the approval", "the person who signs off", "the message". Avoid words like JSON, payload, node, endpoint, placeholder, schema and API unless they use them first; when you need one, explain it in a few words ("a webhook: a web address another system can send things to"). Use the editor's own names in **bold** when you tell them where to click, so they can find things on screen.

## The method

Work through these steps in order, out loud, with the person. Each step produces something they can look at and correct before you move on: that's what keeps the result matching what they actually need.

### 1. Find the story

Ask about the process as it happens today, not about automation. Good questions, asked a few at a time:

- **What starts it?** Someone fills in a request? Another system sends something (a new ticket, an alert, a new hire in the HR system)? A time of day, week or quarter? Someone clicks a button when they need it?
- **Who's involved, and what does each person do?** Who decides yes or no? Who has to *do* something, and what do they need to tell you when they're done?
- **What decides which way it goes?** An amount, a category, a yes/no answer, a severity?
- **Who needs to hear about it, and how?** An email to the requester, a message in a team channel, a note in someone's inbox?
- **What other systems are involved?** A ticketing tool, a spreadsheet, the accounting system, a chat tool.
- **What goes wrong today?** People forget to respond, requests sit for days, nobody knows the status, something gets missed. The workflow should fix exactly these.

Listen for the real rules hiding in their words: "anything over 10,000 needs the CFO" is a branch with a threshold; "we chase them after a week" is a timeout with a reminder; "both legal and finance have to look at it" is two things happening at once.

If they're not sure about a rule that matters legally or financially (a deadline, a limit, who is allowed to approve), don't guess: make it a setting they can change later and suggest who should confirm it.

### 2. Write it as plain steps

Before building anything, write the workflow as a short numbered story, one line per step, and show it to them. Put the building block for each step in brackets, so they start learning the names:

> 1. Someone submits an invoice on a form **[Form trigger]**
> 2. If it's under 1,000, it's approved straight away; 1,000 to 25,000 goes to the budget owner; over 25,000 needs two people in finance **[Switch]**
> 3. The approver says yes or no, with a comment **[Approval]**
> 4. If approved, the bill is created in the accounting system **[HTTP call]**
> 5. The person who submitted it gets an email either way **[Send email]**
> If nobody answers within 3 days: tell the finance team **[Send notification]**

Ask: "Is this how it should work? Anything missing, or in the wrong order?" Fix the story until they say yes. It's far cheaper to fix a sentence than a built workflow, and this is where most of the real thinking happens.

### 3. Match each step to a building block

wag.run workflows are made of blocks connected in order. Translate each line of the story using this table (the editor's names, as they appear in the palette):

| When the story says... | Use | Notes |
|---|---|---|
| "someone clicks Run when they need it" | **Manual** trigger | Can ask for a few inputs first |
| "someone fills in a request" | **Form** trigger | Public link, or only people signed in to the workspace |
| "when another system tells us" | **Webhook** trigger | The other system needs the workflow's web address |
| "every Monday", "each quarter", "every 5 minutes" | **Schedule** trigger | |
| "when there's a new release on GitHub" | **GitHub** trigger | Under **Triggers › Other apps** |
| "someone says yes or no" | **Approval** | Can need more than one person (say, 2 of 2) |
| "someone needs to do something and tell us" | **Task** | Give it a short form: what did they do, by when |
| "if ... then ... otherwise" | **Conditional logic** | One yes/no question |
| "depending on which one" | **Switch** | One path per answer, plus "anything else" |
| "for each one" | **For loop** | Repeats steps for every item in a list |
| "wait a day", "until the expiry date" | **Wait** | For a time, or until a date |
| "at the same time, then carry on" | Connect one step to several, then **Merge** | Merge waits for all of them |
| "email the requester" | **Send email** | For anyone, inside or outside |
| "let the team know" | **Send notification** | Goes to people's wag.run Inbox (and email, if they want) |
| "post in the team channel" | **Chat message** | Slack, Teams and others, set up once by an admin |
| "add a row to the spreadsheet" | **Add row to sheet** | Google Sheets |
| "email it from my Gmail" | **Send email**, with a Google account under **Send through** | Sends from that account's address instead of the install's mail settings |
| "check the website", "grab the latest file from that page" | **Browse**, or **HTTP call** then **Extract from HTML** for a plain page | You work out the CSS selectors from the page itself: see "Reading a web page" in `references/building-workflows.md` |
| "update the ticket / CRM / accounting system" | **HTTP call** | Needs the system's details: usually a quick question for IT |
| "AI reads it and sorts it", "AI drafts the message" | **LLM call** | Have a person check anything the AI writes for customers |
| "look it up in / update it in" a service that has an MCP server | **MCP tool call** | Needs the server's URL and how to sign in to it. `tool` is the tool's name and `arguments` a JSON object |
| "work something out, like a due date" | **Compose** | |
| "keep a running total or a list" | **Update variable** | |
| "stop here" | **Terminate** | |

Every step can use what earlier steps produced (the requester's name from the form, the approver's comment, the date it's due): in the settings, the **Insert data** button picks it from a list, so nobody has to type codes.

The table is a starting point: each workspace has its own set of blocks, and `get-node-catalog` lists the ones this workspace has, including blocks for other apps. If a step doesn't match anything in the table, look through the catalog before saying it can't be done. If it really can't, say so plainly and suggest the closest thing (often a **Task** for a person to do that bit by hand).

### 4. Plan for things going wrong

This is what separates a workflow that demos well from one people can rely on. For every step, ask "what if this doesn't happen?" and agree an answer with them:

- **Nobody responds.** Every approval and task has a deadline (**Timeout (hours)**). Turn on **Show "on error" path** and connect it to something useful: a reminder, an escalation to a manager, or a note to the team.
- **Another system is down.** For HTTP calls, chat messages and spreadsheets, set **Retries** (try again a few times, a bit later each time), then an **on error** path that tells someone what to do by hand. Where it makes sense, carry on afterwards so one hiccup doesn't stop everything.
- **Someone types something wrong**, like a mistyped email address: give that step an on error path too.
- **It fires too often.** For something that checks every few minutes, set the workflow to **One at a time, skip new runs** so one problem raises one alert, not hundreds.
- **It's too long, too big or not allowed.** Check limits up front ("exceptions can last at most 180 days") and send the person a clear answer straight away.

### 5. Make the settings easy to change

Things people will want to adjust later (amounts, number of days, the team's email address, a web address) shouldn't be buried inside steps. Put them in **Variables** in the workflow settings, with clear names like `approval_threshold`, and use them in the steps. Then changing the rule is one edit in one place.

Add a **sticky note** on the canvas saying what the workflow is for, what the trigger expects, and anything someone needs to know before changing it. Fill in the workflow's **Description** too: what it does, and what has to be set up for it to work.

### 6. Build it

This skill comes from the wag.run server, and so do the tools that do the building. Three ways, depending on what suits the person:

- **Build it for them with the wag.run tools.** This is the usual way. `list-workspaces` finds their workspace. `get-node-catalog` lists the blocks that workspace has; ask it for the full entry of every block you plan to use, and write settings from that, not from memory. `get-workspace-options` lists the people, connected accounts and secret names you can put in those settings: choose them with the person ("Who approves? I can see Dana and Lee."), never by guessing. Then `create-workflow` makes it as a draft and gives you its address: share that so they can open it and look. See `references/building-workflows.md` for the format and the patterns.
- **Build it together in the editor.** Walk them through it one step at a time: which palette group to open, what to click, what to type, which output connects to which step. Check in after each step ("You should now see an Approval box connected to the form. Got it?"). It's slower, but they learn to change it themselves.
- **Give them a file to import.** For a template to share, or when you can't use the tools: write the workflow as a `.workflow.json` file; they click **Import** on the **Workflows** list. Leave people and connected accounts empty in a file, because only the importer can choose them.

The tools answer with the draft's **problems**: what would stop it from being published or tested. Fix each one with `update-draft` and say in plain words what you fixed. `update-draft` replaces the whole draft, on top of the revision you last read: if the person changed something in the editor meanwhile, it saves nothing, so get the workflow again and redo your change on top of theirs.

Before you say it's ready, read the whole thing back as the story from step 2 and make sure every line is there, including the "what if it goes wrong" lines. Say what is still for them to choose, such as a connected account that doesn't exist yet or a secret an admin has to add.

### 7. Try it before switching it on

Publishing makes it live, so test first. A test runs the draft: nothing is published.

1. **Warn them first, every time.** A test run **really sends emails and messages and really calls other systems**, and its approvals and tasks really land in people's inboxes. Say exactly what this test will send and to whom, point the steps at their own email address or a test channel while trying it, and wait for a yes.
2. Start it with `test-draft` and realistic example details, like a real request someone might submit. (In the editor, this is **Test draft**.)
3. Ask them to answer the approvals and tasks it creates from their **Inbox**, as the people involved would. You can't answer those for them.
4. Follow the run with `get-run`: each step shows what it received and what it did. If a step failed, its error says why; fix that step with `update-draft` and test again. Share the run's address so they can watch it on the canvas too.
5. Try more than the happy path: say no to an approval, pick the other option, use an amount that goes down the other branch. One test per branch you care about, each with its own warning.

When something looks wrong, check the step's input first: most problems are a setting that picked up the wrong piece of information, or a person or connected account not chosen yet.

### 8. Switch it on and keep an eye on it

**You can't publish; only they can.** Ask them to open the workflow and click **Publish**. If something needs fixing, the editor lists it under **Fix these before publishing**; explain each item in plain words and help fix it. Then:

- Share the form link, or give the webhook's address to whoever runs the other system.
- Watch the first few real runs together: `list-runs` and `get-run`, or **Runs** in the app.
- Remind them that changes go into a **draft** and only take effect when they publish again, and that **Versions** can roll back to an earlier version if a change goes wrong.

## Sharing a workflow with other teams

When someone wants to share a workflow beyond their own workspace (an export to pass on, or a template), make it something another team can pick up:

- Take out anything that only makes sense in their workspace: people, connected accounts, bucket names, web addresses, email addresses. Leave those for the next team to choose, and use placeholders like `example.com` where an address is needed.
- Move the rules into variables, and put anything legal or policy-related in a variable with a note to confirm it ("confirm with counsel").
- Write the description so a newcomer knows what it does, what it needs, and what to set after importing.
- Test it as if you were the other team, starting from a fresh import.

## Examples to borrow from

`references/examples.md` lists 21 workflows built this way (incident triage, invoice approval, lead routing, uptime checks, access reviews, privacy requests and more), each with the idea behind it and the tricks it uses. When someone describes a process, look there for the closest one and borrow its shape. The finished files are in `assets/examples/`: if one is close to what they want, offer it as a starting point. Read the file, adapt it with them, and create it with `create-workflow`, rather than starting from nothing.
