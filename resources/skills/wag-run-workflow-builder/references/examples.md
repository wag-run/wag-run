# Examples to borrow from

Twenty-one workflows built with the method in SKILL.md. Each has the idea it started from, the plain-steps story, and the trick worth borrowing. The finished file for each is in `assets/examples/<file>`: read it, adapt it with the person, and create it with `create-workflow`, or send it to them to import. Each one leaves the people, connected accounts and secrets for them to choose.

## Contents
- Security and IT: incident triage, phishing reports, leaked secrets, vulnerability deadlines, lost devices, temporary admin access, access reviews, policy exceptions, joiners and leavers
- Privacy and compliance: breach assessment, privacy requests, privacy reviews of new projects, vendor reviews, data retention, audit evidence
- Business: support tickets, sales leads, invoices, release announcements
- Operations: website uptime, workflow backups

---

## Security and IT

**Security incident triage** (`security-incident-triage.json`)
Idea: "Incidents come in from staff and from our monitoring tool, and the first hour is chaos."
Story: staff report on a form, or the monitoring tool sends an alert **[Form + Webhook]** → open a ticket **[HTTP call]** → the security lead names an incident lead and proposes a severity **[Task]** → someone confirms the severity **[Approval]** → serious ones get containment work in parallel, the rest get an investigation **[Switch, Tasks, Merge]** → brief stakeholders **[Send email]** → update the ticket **[HTTP call]**.
Borrow: two ways in, combined into one shape first **[Compose]**; if the ticket system is down, tell someone and carry on anyway.

**Phishing report triage** (`phishing-report-triage.json`)
Idea: "People report dodgy emails, and we never tell them what happened."
Story: staff report on a form **[Form]** → if they clicked, alert security at once **[Conditional logic, Send notification]** → an analyst decides malicious, spam, legitimate or a phishing test **[Task]** → if malicious, a second person approves blocking it **[Approval]** → block it **[HTTP call]** → warn others who got it **[Send email]** → thank the reporter, with the verdict **[Send email]**.
Borrow: the urgent part runs at the same time as the slower triage; the thank-you changes with the verdict ("well spotted, that was our test!").

**Leaked secret response** (`leaked-secret-response.json`)
Idea: "When a password or key gets into our code, it must be changed fast."
Story: the scanning tool reports it **[Webhook]** → alert security, tell the person who committed it, and ask the owner to change the key, all at once → check the logs for misuse **[Task]** → misused: open an incident; not misused: close the finding **[Conditional logic, HTTP call]**.
Borrow: a 4-hour deadline on the task is the escalation; nobody has to remember to chase.

**Vulnerability remediation deadline** (`vulnerability-remediation-sla.json`)
Idea: "Fix critical issues in 7 days, high in 30, and know when we miss it."
Story: the scanner reports a finding **[Webhook]** → ignore low ones **[Conditional logic, Terminate]** → work out the due date from the severity **[Compose, Variables]** → open a ticket and tell the owning team **[HTTP call, Send email]** → they fix it or ask for an exception **[Task]** → exceptions need sign-off **[Switch, Approval]** → close the ticket **[HTTP call]**; past the deadline, escalate.
Borrow: the deadlines live in variables, so changing the policy is one edit.

**Lost or stolen device** (`lost-or-stolen-device.json`)
Idea: "Lock it first, ask questions later."
Story: someone reports it **[Form]** → lock the device and sign them out everywhere, both at once **[HTTP calls, Merge]** → IT checks whether it was encrypted and what was on it **[Task]** → if data may be exposed, tell privacy **[Conditional logic, Send notification]**.
Borrow: if a lock fails, someone is told to do it by hand, and the workflow still carries on.

**Just-in-time admin access** (`just-in-time-privileged-access.json`)
Idea: "Engineers need admin rights now and then, but nobody should keep them."
Story: request access for some hours **[Form]** → too long? say so **[Conditional logic]** → the owner approves **[Approval]** → grant it **[HTTP call]** → wait the hours **[Wait]** → take it away **[HTTP call]**; if that fails, an urgent task for IT.
Borrow: **Wait** makes "for 2 hours" real; the run page becomes the record of who had access, when and why.

**Quarterly user access review** (`quarterly-user-access-review.json`)
Idea: "Every quarter, each system owner confirms who should still have access."
Story: start of each quarter **[Schedule]** → fetch the current access lists **[HTTP call]** → each owner reviews their system, at the same time **[Tasks, Merge]** → if anything should go, one task for IT with everything **[Compose, Conditional logic, Task]**.
Borrow: one task per system owner, side by side, because a task goes to a chosen person and can't be addressed from the data.

**Security policy exception** (`security-policy-exception.json`)
Idea: "Exceptions need the risk owner and the CISO, and must not quietly last forever."
Story: request on a form **[Form]** → too long? turn it back **[Conditional logic]** → both must approve **[Approval, 2 of 2]** → wait until two weeks before expiry and remind **[Wait, Send email]** → wait until expiry → fix it or renew **[Wait, Task]**.
Borrow: **Wait until** a date worked out from the form.

**Joiners, movers and leavers** (`joiner-mover-leaver.json`)
Idea: "The HR system knows first; access should follow."
Story: the HR system sends the change **[Webhook]** → by type **[Switch]** → joiners and movers: the manager approves, then IT sets it up **[Approval, Task]**; leavers: disable sign-in at once, then IT removes the rest **[HTTP call, Task]**.
Borrow: urgent paths skip the approval.

## Privacy and compliance

**Personal data breach assessment** (`personal-data-breach-assessment.json`)
Idea: "When something may be a breach, assess it consistently and record the decision."
Story: start it by hand with the facts **[Manual]** → flag risk signs **[Compose]** → privacy assesses **[Task]** → counsel signs off **[Approval]** → record whether to notify regulators and people **[Task]** → follow-up tasks for each **[Conditional logic, Tasks]** → note it for the register **[Send notification]**.
Borrow: legal deadlines are variables marked "confirm with counsel"; the workflow never decides the law.

**Privacy request (access, correction, deletion)** (`data-subject-request.json`)
Idea: "Requests come by email and we lose track of the deadline."
Story: public form **[Form]** → confirm receipt with the due date **[Compose, Send email]** → check identity **[Task]** → not verified: ask for more **[Conditional logic, Send email]** → each system owner searches, at once **[Tasks, Merge]** → legal reviews **[Approval]** → respond and record it **[Task]**.
Borrow: the due date is worked out once and repeated everywhere.

**Privacy review of new projects** (`privacy-impact-assessment-intake.json`)
Idea: "Teams should check with privacy before they build, without it being a big deal."
Story: the project team fills in a form **[Form]** → privacy screens it **[Task]** → if a full assessment is needed, the team does it and privacy signs off **[Conditional logic, Task, Approval]** → tell the team **[Send email]**.
Borrow: a light first step that decides whether the heavy process is needed.

**Vendor security review** (`vendor-security-review.json`)
Idea: "Before anyone signs with a new vendor, security and privacy look at it."
Story: intake form **[Form]** → security and privacy review at the same time **[Tasks, Merge]** → combine the ratings **[Compose]** → too risky? someone accepts the risk **[Conditional logic, Approval]** → record it in the vendor list **[HTTP call]** → tell the requester **[Send email]**.
Borrow: the "risk appetite" is a variable.

**Monthly data retention review** (`data-retention-review.json`)
Idea: "Delete what we no longer need to keep, with someone signing it off."
Story: first Monday of the month **[Schedule]** → find what's past its retention date **[HTTP call]** → leave out anything on legal hold **[Filter]** → list the rest **[For loop, Compose]** → approve the list **[Approval]** → delete it **[HTTP call]**.
Borrow: **Filter** quietly drops what must never be offered for deletion.

**Audit evidence collection** (`audit-evidence-collection.json`)
Idea: "Every quarter we chase control owners for evidence."
Story: each quarter **[Schedule]** → each owner uploads evidence, at once **[Tasks with a file field, Merge]** → a reviewer approves **[Approval]** → if not, fix and resubmit **[Task]**.
Borrow: a **file** field in a task collects the evidence where the review happens.

## Business

**Support ticket triage with AI** (`support-ticket-triage.json`)
Idea: "Sort tickets as they arrive and get urgent ones in front of someone."
Story: the helpdesk sends each new ticket **[Webhook]** → AI picks category, urgency and mood, and drafts a reply **[LLM call]** → update the ticket, with the draft as an internal note **[HTTP call]** → urgent: post in the support channel and give the lead a task **[Conditional logic, Chat message, Task]**.
Borrow: the AI's draft goes to an agent, never straight to the customer.

**Inbound lead routing** (`inbound-lead-routing.json`)
Idea: "Big prospects should reach a salesperson the same day; small ones get help straight away."
Story: website form **[Form]** → look the company up **[HTTP call]** → big: a task for an account executive; small: an email with resources **[Compose, Conditional logic, Task, Send email]** → log every lead in a spreadsheet **[Add row to sheet]**.
Borrow: if the lookup fails, use what the visitor picked instead of stopping.

**Supplier invoice approval** (`invoice-approval.json`)
Idea: "Small invoices go through; bigger ones need the budget owner; large ones need two people in finance."
Story: form with the invoice attached **[Form]** → which tier **[Compose, Switch]** → the right approval **[Approval, 1 or 2 of 2]** → create the bill **[HTTP call]** → tell the submitter **[Send email]**.
Borrow: tiers from variables, then a **Switch**.

**Release announcement** (`release-announcement.json`)
Idea: "Every release, tell customers what's new, in words they understand."
Story: a new release on GitHub **[GitHub trigger]** → skip test releases **[Conditional logic, Terminate]** → AI rewrites the notes for customers **[LLM call]** → a product manager approves **[Approval]** → post it and email customers **[Chat message, Send email]**.
Borrow: a person approves before anything AI-written goes out.

## Operations

**Website uptime check** (`website-uptime-check.json`)
Idea: "Tell us when the site is down, but not 50 times."
Story: every 5 minutes **[Schedule]** → check the site **[HTTP call]** → down? check again in 2 minutes **[Conditional logic, Wait, HTTP call]** → still down: alert the channel and give on-call a task **[Chat message, Task]** → when it's done, confirm it's back **[HTTP call, Chat message]**.
Borrow: **One at a time, skip new runs**, plus the open task, means one outage raises one alert.

**Weekly workflow backup** (`weekly-workflow-backup.json`)
Idea: "Keep a copy of every workflow somewhere safe." (Started as one team's own workflow, then made shareable.)
Story: every Friday **[Schedule]** → list the workspaces and, for each, its workflows **[List workspaces, For loop, List workflows, For loop]** → save each one **[Upload to S3]** → report anything that failed, once, at the end **[Update variable, Conditional logic, Send notification]**.
Borrow: problems are collected as it goes and reported together, instead of one failure stopping the backup.
