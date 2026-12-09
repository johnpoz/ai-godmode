=== AI Godmode ===
Contributors: johnpoz
Tags: ai, mcp, abilities api, ai agents, administration
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Gives an AI agent real server-administrator reach over WordPress through the Abilities API. Everything ships switched off. The name is the warning.

== Description ==

AI Godmode registers server-administrator actions as native WordPress Abilities (core since 6.9), so any consumer of the Abilities API, including an MCP client through a bridge, can discover and run them.

It deliberately covers the tier nothing else covers. Content abilities are already handled by other plugins and increasingly by core. This one grants the database, the filesystem, the options table, plugins and themes, users and roles, scheduled events, diagnostics, and arbitrary PHP execution.

**The name is the safety argument.** Everything is off when you install it: a master switch, plus one switch per ability. An ability runs only when the master switch is armed AND its own switch is on. Exposure flags are never the security boundary; every ability enforces a WordPress capability check on every call, whatever the switches say.

= What it can do =

65 abilities across thirteen families, 25 read and 40 that change something, plus a SiteGround cache purge on SiteGround hosting, two Easy MCP AI drawer doors when that plugin is active, and ten Code Snippets abilities when that plugin is active. Every one ships switched off.

* **Options** read, write, list and delete options; get, set and delete transients. Secret and salt names are refused.
* **Database** list and describe tables; capped SELECT queries with secrets scrubbed from results; write statements; a full SQL dump under an unguessable name in a directory that is web-denied on Apache and LiteSpeed.
* **Filesystem** list, read, search, write, patch (exact-match replace), copy, move, delete, chmod, zip and unzip anywhere under the WordPress root. Path escape is refused, writes are atomic, wp-config.php and the plugin's own files are off limits, and replaced files are backed up under unguessable names in a directory that is web-denied on Apache and LiteSpeed.
* **Plugins and themes** list, install from wordpress.org or a zip URL, activate, deactivate, update, delete, switch theme.
* **Users and roles** full user CRUD, role and capability management, application passwords.
* **Scheduled events** list, run, schedule and unschedule cron events.
* **Diagnostics** Site Health, PHP info, defined constants with secrets redacted, a hook inspector, and an error log tail.
* **Site** fetch one of the site's own URLs from the server, purge every page cache found, flush permalinks.
* **Drawer** find and call for this plugin's abilities, wp-find and wp-call for Easy MCP AI's tools, so the connector lists a small core set and the rest are one lookup away.
* **run-php** executes supplied PHP as an administrator, capturing return value, output and thrown errors. This is the literal meaning of Godmode and it subsumes everything above.

= What it refuses to do =

The guardrails are enforced in code, not in documentation, and each one is exercised by the test suite:

* Reading authentication keys and salts. Refused outright.
* Returning database passwords or salts from a config file read. Redacted on the way out, including custom secrets the site added itself.
* Returning password hashes or activation keys from the users table. Redacted.
* Sending anything other than a SELECT to the read-only query ability. Refused.
* Reading by absolute path, or climbing out with `..`. Refused.
* Deleting the WordPress root or other protected directories. Refused.
* Deactivating or deleting AI Godmode itself. Refused.
* Deleting the active theme. Refused.
* Removing the master capability from the administrator role, or deleting the signed-in user. Refused, because both lock everyone out.

= The audit log =

Every execution writes an intent record **before** the action runs, and a completion record afterwards. Records are hash chained with per-site sequence numbers, so gaps and edits are detectable after the fact. Refusals are recorded too, as failures rather than as silence.

A log kept only on this site would be worthless against the thing it exists to record, because this plugin can erase it and `run-php` can delete the logger. So AI Godmode can build an append-only log in **your own Cloudflare account**, and mutations refuse to run when that log cannot record them.

Setting it up takes one pasted Cloudflare token. The plugin creates the storage bucket, puts an append-only endpoint in front of it, applies a retention lock, mints the keys, and then **discards the token permanently**. What stays on your site is an endpoint and a key that can do exactly one thing: append.

* There is no delete route in the endpoint's source, so no key reaches one.
* Writes are conditional on the sequence number, so history cannot be rewritten.
* The key that can read the log is never stored on the site, because a site that can read its own audit log can be made to lie about it.
* A separate page served by the endpoint lets you read the log when the site itself is broken, which is exactly when you will want it.

What this defends against is a capable agent making a catastrophic mistake, leaving a complete and unalterable record right up to the moment it destroyed something. It is tamper evidence, not tamper proofing. Someone with `run-php` and bad intent can stop the site talking; what they cannot do is quietly rewrite what it already said. The heartbeat exists so that going quiet is itself visible.

= Before you install this =

Read this part twice.

* Take a backup you have actually restored from once, not one you assume works.
* Use strong, unique administrator passwords, and two-factor authentication.
* Set up the off-site log before you arm anything destructive.
* Understand that arming this plugin means an AI agent can delete your site, and that you chose that.

= Requires an MCP server =

AI Godmode registers abilities. It does not talk to your AI by itself. A separate MCP server publishes those abilities as tools your assistant can call. If you have no MCP server on the site, installing this will appear to do nothing at all.

= External services =

AI Godmode makes no outside requests unless you set up the off-site audit log, which is optional and off until you do.

* **Cloudflare API (api.cloudflare.com)**, used once during setup. You paste a Cloudflare API token; the plugin uses it to create a storage bucket, an append-only endpoint (a Cloudflare Worker) and keys in your own Cloudflare account, then discards the token. Terms: https://www.cloudflare.com/website-terms/ and https://www.cloudflare.com/terms/ .
* **Your audit endpoint (a workers.dev address in your own account)**, used whenever an action changes something and the log is armed. Each audit record (the ability name, a scrubbed summary of its input and its outcome, and a timestamp) is sent there. Nothing goes to the plugin author or any other third party.

The abilities that fetch a URL or install a plugin or theme from wordpress.org or a zip URL do so only when an administrator runs them, to the address that administrator names.

== Installation ==

1. Upload the `ai-godmode` folder to `wp-content/plugins`, or install the zip through Plugins > Add New > Upload Plugin.
2. Activate it. Nothing is armed and nothing is switched on.
3. Go to Settings > AI Godmode and set up the off-site audit log first.
4. Arm the master switch, then switch on only the abilities you actually need.
5. Reconnect your MCP client so it refreshes its tool list.

== Frequently Asked Questions ==

= Is this safe? =

No. It is careful, which is a different thing. It ships inert, it makes you arm it deliberately, it refuses the handful of actions that would lock you out of your own site, and it writes an off-site record of everything it does before it does it. None of that stops a determined mistake from deleting your content. That is the trade you are making, and the plugin is named so you cannot make it by accident.

= Can the AI switch abilities on by itself? =

Not through the options abilities: the plugin's own settings are on the denylist those refuse to touch. But `run-php`, once armed, can do anything PHP can do, including changing those settings. That is what arbitrary code execution means, and pretending otherwise would be dishonest.

= Which MCP server plugin does it need? =

Any plugin that publishes WordPress Abilities as MCP tools. It is tested with Easy MCP AI and with AI Engine (3.8.3 or later, with Abilities turned on in its MCP settings). The drawer's wp-find and wp-call abilities reach the connected server's own tools: Easy MCP AI's, or AI Engine's when the connector is AI Engine. The WordPress MCP Adapter and other Abilities API bridges work for AI Godmode's own abilities. The tool drawer shortens the tool list of any MCP server plugin that answers through the WordPress REST layer.

= Where is the code? =

https://github.com/johnpoz/ai-godmode

= Does it phone home? =

No. The only outbound request it ever makes is to the audit endpoint in your own Cloudflare account, and only when you have set one up.

= What if the audit log goes down? =

Mutations refuse to run and return an error naming the reason. A caller that genuinely needs to proceed must pass `acknowledge_unlogged`, and that override is itself recorded, then pushed upstream as a gap marker when the log comes back. Reads are unaffected.

= Changes are refused because "the off-site log already holds" this site's next numbers =

The site lost count of its off-site log, usually because a request timed out after its record was stored. Since 0.8.7 the plugin skips past taken numbers on its own and records that it did. If it still refuses, go to Settings, AI Godmode, the Maintenance tab, and press Send a heartbeat now. If it shows an error, press it again until it says "Heartbeat written to the off-site log." Then retry. Nothing in the log is deleted or rewritten.

== Screenshots ==

1. The settings screen: the master arm switch and the Abilities tab, every ability with its own switch and a READ or WRITE badge.
2. The Tool Drawer tab: one expandable section per family and per plugin, each with a master checkbox and a count of what is listed.
3. One drawer section expanded, showing which tools are listed and which wait in the drawer.
4. Measured on live sites: the tool list sent with every request fell 77 percent, and a five-task benchmark fell 54 to 60 percent with every answer correct.

== Changelog ==

= 0.9.0 =
* Fixed: AI Engine's undo tools stopped working through Connect WP when the compact tool list was on. The relay looks for mcp_list_changes and mcp_undo_change in the site's tool list before calling them, and the compact list could hide them. They, and mcp_ping, now stay listed whatever the saved list says.
* Fixed: godmode/call with no input, or with {}, failed for abilities whose input is an object ("input is not of type object"). An empty input is now passed as an empty object unless the ability's schema has a default.
* New: godmode/find also searches other plugins' abilities (AI Scratchpad, Noptin and the rest) and returns their input schema, READ or WRITE, and whether they are listed, so the AI does not have to guess their arguments.
* Changed: a read through godmode/call or godmode/wp-call (the tool behind the door is read-only) is now treated as a read. No off-site record, no round trip to Cloudflare, and no empty "cannot be undone" entry in AI Engine's change log. Before, every read through a door cost about half a second.
* Changed: through AI Engine, godmode/call runs only abilities AI Engine itself offers that connection. If AI Engine does not list run-php (from AI Engine 3.9.10, unless its Beast Mode is on), call will not run it either. Easy MCP AI is unchanged.
* Fixed: godmode/find marked run-php "(listed)" under AI Engine when AI Engine did not list it. Listed now means listed by the connector.
* Fixed: the off-site log's position counter showed up in Easy MCP AI's change history beside every real change. It is now written without going through WordPress's option hooks.
* Fixed: godmode/fs-search with a path to a single file returned a raw PHP error. It now searches that file.

= 0.8.9 =
* Removed: the on-site activity log. It kept every call, reads included, in one option rewritten twice per call, and plugins that snapshot every changed option (Easy MCP AI's change log, for one) stored two full copies of it per call: hundreds of megabytes on busy sites, carried into every backup. The MCP server plugin that carries the call already logs it on the site. AI Godmode now writes nothing to the site's database for a read, and for a change only updates the off-site log's small position counter when that log is set up.
* Unchanged: the off-site log. When it is set up, every change is still recorded off-site before it runs, and refused if it cannot be.
* Removed: the Activity tab, which showed the on-site log.
* Upgrading: the two old options (godmode_audit_log and godmode_audit_seq) are deleted on first load. No action needed.

= 0.8.8 =
* Changed: readme changelog shortened to the three latest releases, with older entries on GitHub. One third-party hook (AI Engine's tool filter) annotated. No behavior change.

= 0.8.6 =
* Added: under AI Engine, the tool drawer now hides AI Engine's own tools too. wp-find and wp-call reach them, running each one through AI Engine's own call path, so its access level, read-only connections, approvals, undo history and MCP logs all apply as for a direct call. Measured on a test site running AI Engine Pro: 36 tools listed instead of 162.
* Changed: AI Engine's own tools follow the same ticks on the Tool Drawer tab, which now lists them. The shipped defaults keep AI Engine's ping, change list, undo, post list and post edit tools listed. If wp-call is switched off, the connection cannot use it (a read-only connection, for example) or AI Engine is set to drafts only, every AI Engine tool stays listed, as before.
* Note: a site that saved its own drawer ticks under 0.8.5 keeps them, so AI Engine's own tools go in the drawer there unless ticked. Restore defaults or tick the ones you want listed.

Older entries are in the GitHub release notes: https://github.com/johnpoz/ai-godmode/releases
