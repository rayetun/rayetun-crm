=== RayEtun CRM – Sales Pipeline & Lead Management ===
Contributors:      rayetun
Donate link:       https://wise.com/pay/me/mdrayhanu2
Tags:              crm, sales pipeline, lead management, lead capture, kanban
Requires at least: 6.2
Tested up to:      7.1
Requires PHP:      7.4
Stable tag:        1.2.0
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

A self-hosted WordPress CRM: visual sales pipeline, lead capture from any form, contacts, tasks, email and reports. Your data, no monthly fees.

== Description ==

📇 **RayEtun CRM** turns your WordPress site into a complete, self-hosted CRM: a visual sales pipeline, automatic lead capture, contact management, tasks, email and reporting, **without a monthly SaaS bill and without your customer data ever leaving your server**.

Built for freelancers, consultants, agencies, and small businesses who already run their site on WordPress and want their leads, deals, and customers in one place, managed from a fast, modern admin app that feels like a dedicated product.

Everything lives in your own WordPress database. There is no external account, no per-seat pricing, and no data sent off-site.

= How RayEtun CRM is organised =

* 💾 **Own your data.** Every contact, deal, task, and note is stored in your own database. No third-party cloud, no vendor lock-in, no row-count surcharges.
* 🧲 **Pipeline-first.** A fast, drag-and-drop Kanban board is the heart of the product; see every deal and move it through your stages in seconds.
* 🪶 **Lightweight.** The CRM runs as a self-contained app in wp-admin and adds **zero front-end JavaScript** to your public pages, so your site stays fast.
* 🧩 **Modular.** Turn optional features on or off under **Settings → Modules** to keep the admin lean. Switching a module off hides it everywhere but never deletes your data.
* ♿ **Accessible.** The admin app is keyboard-operable end to end, with managed focus, a focus-trapped and Escape-closable slide-over pattern, visible focus rings, and reduced-motion support.
* 🔌 **Extensible.** A documented hooks and filters layer lets add-ons extend the CRM without editing core.

---

= 👥 Contacts =

* ♾️ **Unlimited contacts** with custom fields, tags, notes, and a full activity timeline
* 📇 **Contacts without an email address**: save a lead with just a company, website, or LinkedIn profile, and find them later with the **Missing email** filter
* 👯 **Duplicate warnings and contact merge**: the CRM points out a likely duplicate (same email, website domain, or company) and merges two records into one, keeping both timelines, tasks, deals, and tags
* 📞 **Log activity done outside WordPress**: record an email, LinkedIn message, call, or meeting in a few clicks, backdate it, and add a follow-up task. Each contact shows when you last contacted them and when they last replied, and a **No reply after 4 days** filter lists who needs a follow-up
* 🏢 Companies, lead status, source, and owner on every record
* ⚡ Fast search, sortable columns, status filters, and **saved filter views**
* 🧮 At-a-glance **summary tiles** on each contact: lead score, status, and lifetime value
* 📬 Per-contact **email subscription status**; sending from the CRM respects an unsubscribed contact
* ☑️ Bulk actions: set status, add tags, delete
* 📥 **CSV import** into standard and custom fields, with column mapping, duplicate matching by email, website, or company, an optional deal for each new contact, and a download of any rows that couldn't be imported
* 📤 CSV export

---

= 📊 Visual sales pipeline =

* 🟦 **Drag-and-drop Kanban board** with colour-coded stages, or open a deal and change its stage from the keyboard
* 🗂️ **Multiple pipelines**, one tab each with its open-deal count. Start a new pipeline with the default stages or a copy of another pipeline's stages
* ✏️ **Edit a pipeline** in one panel: rename it, make it the default, add, rename, recolour, reorder and delete stages, and choose where the deals of a deleted stage go
* 🔀 **Move a deal to another pipeline** from its edit panel; the move is kept on the deal's timeline
* 💼 Deal records with value, currency, expected close date, probability, and linked contacts
* 📈 Per-stage totals and a **pipeline analytics bar**: open value, win rate, average days to close, revenue won this month
* ⏱️ Days-in-stage tracking on every deal card
* 🕘 **Stage history**: every move is recorded on the deal's timeline

---

= 🧲 Lead capture =

* 📝 A native, server-rendered lead form via the `[rayetun_crm_form]` shortcode and a **RayEtun CRM Lead Form** block, with no front-end JavaScript, a spam honeypot, and customisable fields right in the block editor
* 🔗 Automatic UTM/source tracking captured from the landing page
* 🔌 Auto-capture from **Contact Form 7**, **WPForms**, and **Fluent Forms**: submissions become contacts with the message and source recorded

---

= 🔥 Lead scoring, tasks & email =

* 🌡️ **Static lead scoring** from form submissions, with Cold / Warm / Hot / Very Hot heat indicators and a daily score-decay routine
* ✅ **Tasks and reminders** with types, priorities, due dates, contact links, an overdue badge, and a due-today email reminder
* ✉️ **Email logging** (every message to a known contact lands on their timeline) and 1-to-1 **send-from-CRM** with reusable templates and merge tags such as `{{first_name}}`

---

= 📈 Dashboard & reports =

* 📊 A **dashboard** with leads this week, open pipeline value and revenue this month across all your pipelines, hot leads, pipeline value by stage for the pipeline you pick, quick-action shortcuts, and a recent-activity feed
* 🔻 **Funnel report**: how many deals reached each stage and the conversion from the stage before, with won and lost totals. Split it by tag or by a dropdown field (for example, which offer you led with) and filter by the date deals were created
* 📉 **Reports**: contacts added over time, lead-source breakdown, and deals per stage. Every report exports to CSV
* 🖊️ Charts are hand-drawn inline SVG with `role="img"` labels and a text legend; no charting library loaded

---

= 🛒 WooCommerce =

* 🧾 New paid orders create or update the buyer as a contact, tagged **Customer**
* 💳 Purchase history (orders and total spent) shown on the contact record
* 🏆 High-value orders can auto-create a won deal in your pipeline

---

= 🧩 Modular by design =

Under **Settings → Modules** you can switch the Sales pipeline, Lead capture forms, Tasks, Email, and WooCommerce sync on or off. Core areas (Contacts, Dashboard, Reports, and Lead scoring) are always on. Turning a module off suspends its menus, REST routes, and scheduled work, but never deletes your data, so you can turn it back on any time.

---

= 🔒 Roles & permissions =

RayEtun CRM maps onto your **existing WordPress roles**: administrators get full management, editors act as agents. It adds three capabilities to those roles rather than creating new ones, and removes them cleanly on uninstall.

---

= 🚀 Pro (coming soon) =

Everything described above is included and fully functional, with no locked features, usage caps, or upgrade prompts. A separate Pro add-on is planned that would *add* new capabilities not present here (behavioural lead scoring, automation and email sequences, a client portal, multisite management, and an external API), built on the same extension hooks this free plugin exposes. The free plugin bundles no premium SDK.

RayEtun CRM is a CRM, not a bulk email marketing tool. For newsletters and mass campaigns, pair it with a dedicated email plugin.

= Compatible With =

* Contact Form 7, WPForms, and Fluent Forms (lead auto-capture)
* WooCommerce (order sync and purchase history)
* The WordPress block editor (native Lead Form block) and any theme
* Existing WordPress roles; no custom roles created

== Installation ==

1. Upload the plugin to `/wp-content/plugins/`, or install it through the **Plugins** screen in WordPress.
2. Activate the plugin through the **Plugins** screen.
3. Open **RayEtun CRM** from the admin menu. A short welcome walkthrough helps you get started.
4. Add the `[rayetun_crm_form]` shortcode (or the RayEtun CRM Lead Form block) to a page to start capturing leads.

No configuration is required to get started.

== Frequently Asked Questions ==

= 🔒 Does my data leave my server? =

No. All CRM data lives in your own WordPress database, and the plugin makes no external calls of any kind. Nothing is sent to us or to any third party.

= 🔌 Which form plugins are supported? =

Contact Form 7, WPForms, and Fluent Forms are auto-detected; submissions become contacts automatically. There is also a built-in native form (shortcode and block). Any other form can send leads with one line of PHP: see "For developers" under Development. More integrations are added in future updates.

= 👣 Does it track my visitors? =

No. The free plugin adds zero front-end JavaScript to your public pages and does not track anonymous visitors. Lead scoring is based on form submissions only.

= 🛒 Does it work with WooCommerce? =

Yes. When WooCommerce is active, paid orders sync the customer into the CRM with their purchase history, and can create a deal automatically. If you don't use WooCommerce, the module stays inactive.

= 🧩 Can I turn features off I don't use? =

Yes. Go to **Settings → Modules** and switch the Sales pipeline, Lead capture forms, Tasks, Email, or WooCommerce sync on or off. Your data is preserved either way.

= ♿ Is it accessible? =

Yes. The admin app is keyboard-operable throughout: the Kanban cards, tables, and slide-over dialogs are reachable and operable with the keyboard, focus is moved into and trapped within dialogs (Escape closes them and returns focus), a visible focus ring is shown, and animations respect `prefers-reduced-motion`.

= ⚡ Will it slow down my site? =

No. The CRM runs in the WordPress admin as a self-contained app; your public pages get only a small stylesheet when you place the native lead form, and no JavaScript.

= ♻️ What happens if I uninstall RayEtun CRM? =

Everything is removed cleanly: all of the plugin's custom database tables are dropped, its options and per-user settings are deleted, and the capabilities it granted to your roles are removed. Deleting the plugin removes your CRM data, so export anything you want to keep first. (Deactivating, as opposed to deleting, leaves your data untouched.)

= 🚀 Is there a Pro version? =

This free plugin is fully functional with no locked features or usage caps. A separate Pro add-on is planned that would add new capabilities: behavioural lead scoring, automation and sequences, a client portal, multisite management, and an external API. It bundles no premium SDK.

= 💬 Get Support =

Post in the [WordPress.org support forum](https://wordpress.org/support/plugin/rayetun-crm/).

== Screenshots ==

1. Dashboard: leads this week, open pipeline, revenue this month, tasks due today, hot leads, pipeline value by stage and recent activity.
2. Pipeline: drag deals between stages, with stage totals, win rate, average days to close and days in stage.
3. Contacts: status, lead score, source, tags, last contacted and last reply, with filters, saved views, bulk actions and CSV import/export.
4. Log activity: record an email, LinkedIn message, call or meeting done outside WordPress, link it to a deal and set a follow-up task.
5. CSV import: "Check file" shows what would be created, skipped or rejected, and lets you choose what happens to values that don't fit a field.
6. Funnel report: the deals that reached each stage, with the conversion from one stage to the next, split by a field.
7. Reports: contacts added over time, lead sources and deals per stage, each exportable to CSV.
8. Lead form on your site (shortcode or block). Contact Form 7, WPForms and Fluent Forms can send leads too.
9. Tasks: due-today, overdue and upcoming follow-ups with priorities, each linked to its contact.
10. On a phone: the dashboard and the pipeline.

== Development ==

RayEtun CRM's admin interface is built the modern WordPress way, with the official [@wordpress/scripts](https://www.npmjs.com/package/@wordpress/scripts) toolchain (webpack). React and other WordPress packages load from core script handles (`wp-element`, `wp-api-fetch`, and friends); no third-party libraries are bundled. The complete, unminified source ships in the plugin's `src/` directory; the compiled assets are in `build/`. Nothing is obfuscated.

To build from source:

`npm install && npm run build`

That regenerates everything in `build/`. No build step is needed to *use* the plugin; the compiled output is included.

= For developers: send leads from your own form =

Any form or code can send a lead into the CRM. Call the function, or fire the action if you don't want a hard dependency on this plugin (the action does nothing when the CRM isn't active). Do it on or after the `init` hook.

`rayetun_crm_capture_lead( array( 'email' => 'jane@example.com', 'first_name' => 'Jane', 'message' => 'I need a new website.', 'source' => 'Contact form', 'tags' => array( 'website-lead' ) ) );`

`do_action( 'rayetun_crm_capture_lead', $lead );`

Only `email` is required. Optional keys: `first_name`, `last_name`, `phone`, `company`, `website`, `linkedin`, `source`, `tags`, `message`, `form`, `landing_page` and `utm`. Add `pipeline_id` (and optionally `stage_id`, `deal_title`, `deal_value`, `deal_currency`) to also create a deal. The function returns the contact ID or a `WP_Error`. A lead sent with the action that can't be saved fires `rayetun_crm_lead_capture_failed` with the error and the lead.

Two hooks with similar names do opposite jobs:

* `rayetun_crm_capture_lead` is a **command**: you fire it to send a lead in.
* `rayetun_crm_lead_captured` is an **event**: the CRM fires it after a lead is saved, with the contact ID, the lead data and the new deal ID (or 0).

Other events you can listen to: `rayetun_crm_contact_created`, `rayetun_crm_contact_updated`, `rayetun_crm_contact_deleted`, `rayetun_crm_contacts_merged`, `rayetun_crm_tag_added`, `rayetun_crm_tag_removed`, `rayetun_crm_deal_created`, `rayetun_crm_deal_stage_changed`, `rayetun_crm_deal_won`, `rayetun_crm_deal_lost`, `rayetun_crm_deal_deleted`, `rayetun_crm_task_completed`, `rayetun_crm_activity_logged`, `rayetun_crm_activity_deleted` and `rayetun_crm_order_synced`.

To change a contact's tags from code, use `Rayetun_CRM_Contacts::add_tags( $contact_id, $names )` and `Rayetun_CRM_Contacts::remove_tags( $contact_id, $names )`. Both return the names that actually changed.

== External Services ==

This plugin does not connect to any external services. All data stays in your own WordPress database and no information is sent off-site. There is no telemetry, no account, and no phone-home.

== Changelog ==

= 1.2.0 =
* New: Pipeline tabs. Each pipeline has a tab with its number of open deals, and the board opens on the pipeline you used last. A link with `&pipeline=ID` opens that pipeline.
* New: "+ New pipeline" (administrators), with the default stages or a copy of another pipeline's stages.
* New: "Edit pipeline" (administrators): rename a pipeline, make it the default, and add, rename, recolour, reorder or delete stages. Each pipeline needs at least one open, one won and one lost stage. When you delete a stage that has deals, you choose the stage they move to.
* New: Delete a pipeline (administrators). Its deals either move to another pipeline, stage by stage, or are deleted with it. The default pipeline and the last pipeline can't be deleted.
* New: Move a deal to another pipeline from its edit panel. The deal lands in the stage you pick (by default the first open stage), and its timeline shows the move.
* New: The dashboard's Open pipeline and Revenue this month figures count every pipeline. The "Pipeline value by stage" card and the "Deals per stage now" report have a pipeline picker.
* New: Developer hook `rayetun_crm_deal_created`, with the deal ID and the deal. It fires for every new deal: from the board, the REST API, lead capture, WooCommerce orders and CSV import.
* New: REST routes to rename, set as default and delete a pipeline (`/pipelines/{id}`) and to save its stages (`/pipelines/{id}/stages`). `GET /pipelines` includes each pipeline's open-deal count, and `/dashboard` and `/reports/pipeline` accept a `pipeline` parameter.
* Changed: Redesigned pipeline board. Columns keep a readable width and the board scrolls sideways, so stage names are no longer cut off when a pipeline has many stages. While you drag a card, holding it near the left or right edge scrolls the board, so a deal can go to any stage. A long column scrolls on its own, each column has a "+" button to add a deal to that stage, and cards show the title, contact, value and days in stage without wrapping mid-word. The pipeline's figures and actions share one compact strip above the board.
* Changed: Amounts with a currency code read "USD 1,500" instead of "USD1,500" on the board and the dashboard.
* Changed: Creating a pipeline through `POST /pipelines` now needs the manage capability (administrators), like the other pipeline settings. Before, the edit capability was enough.
* Changed: Deals moved by deleting a stage or a pipeline go through the normal move, so they get stage history and fire `rayetun_crm_deal_stage_changed` (and `rayetun_crm_deal_won` or `rayetun_crm_deal_lost` for a won or lost stage).
* Fix: Updating a deal with a `pipeline_id` saved it without checking that the pipeline existed or that the deal's stage belonged to it. It now returns an error, and a valid change moves the deal properly.

= 1.1.1 =
* Fix: After updating to 1.1.0, leads sent from forms, `rayetun_crm_capture_lead()` and WooCommerce orders failed with "Could not create the contact." until someone opened wp-admin, because the database update only ran there. It now runs on the first request of any kind, and requests that arrive while it runs wait for it.

= 1.1.0 =
* New: Contacts without an email address. A contact needs an email, company, website, or LinkedIn profile. A **Missing email** filter finds them.
* New: Duplicate warnings when adding a contact, and contact merge (administrators).
* New: Log activity done outside WordPress (email, LinkedIn, phone, video call, Upwork, or other), with a backdated time and an optional follow-up task. Contacts show "Last contacted" and "Last reply", and a **No reply after 4 days** filter can be saved as a view.
* New: The deal panel has an Activity section, and activity can be logged from a deal.
* New: CSV import into custom fields, a "Full name" column, duplicate matching by website domain or company name, an optional deal for each new contact, and a download of the rows that failed with the reason.
* New: "Check file" before a CSV import shows what would be created, updated, skipped or rejected, and which new tags it would add, without saving anything.
* New: When a value doesn't fit a custom field, choose per field: leave it empty, add it as a new option (administrators), or skip the row. Unmatched columns can be imported as new text fields (administrators), and tags can be split at commas, at semicolons, or not at all.
* New: Stage history on every deal, and a funnel report split by tag or a dropdown field, with a date range and CSV export.
* New: `rayetun_crm_capture_lead()` function and `rayetun_crm_capture_lead` action to send leads from any form or code, optionally with a deal.
* New: Developer hooks: `rayetun_crm_tag_added`, `rayetun_crm_tag_removed`, `rayetun_crm_task_completed`, `rayetun_crm_deal_won`, `rayetun_crm_deal_lost`, `rayetun_crm_contact_deleted`, `rayetun_crm_deal_deleted`, `rayetun_crm_contacts_merged`, `rayetun_crm_activity_logged`, and `rayetun_crm_activity_deleted`. New public method `Rayetun_CRM_Contacts::remove_tags()`.
* Changed: Changing a deal's stage in its edit form now counts as a move, like dragging it on the board. Dropping a deal back into its own column no longer resets its days in stage.
* Changed: Importing with "Update existing" no longer clears a field when the cell in the file is empty.
* Changed: The "Pipeline conversion" report is now called "Deals per stage now", because it counts where deals are today.
* Changed: Redesigned report and dashboard charts. Text stays the same size on every screen, the contacts chart has an axis and shows the exact count on hover or with the arrow keys, lead sources show each share and the total, and stage bars share one style.
* Fix: Deleting a contact or deal now also deletes its tasks, activity, custom field values, and links. Before, some of these rows stayed in the database.
* Fix: Editing a contact's company didn't save.
* Fix: The dashboard's recent-activity feed showed raw type names for some entries.
* Fix: Report CSV downloads now keep accents and curly quotes when opened in Excel.
* Fix: The top menu showed a scrollbar on small screens, the report cards could run off the side of a phone screen, and phones showed a thin gap at the left edge of the CRM.

= 1.0.0 =
* Initial release.
* Contacts with custom fields, tags, notes, activity timeline, saved views, summary tiles, per-contact email subscription status, bulk actions, and CSV import/export.
* Visual drag-and-drop sales pipeline with deals, stage totals, and a pipeline analytics bar.
* Native lead form (shortcode + customisable block) with UTM tracking, plus Contact Form 7, WPForms, and Fluent Forms auto-capture.
* Static lead scoring with heat indicators, tasks and reminders, email logging, and send-from-CRM with templates and merge tags.
* Dashboard with quick actions and CSV-exportable reports (contacts over time, lead sources, pipeline conversion).
* WooCommerce order sync with purchase history and auto-deals.
* Settings → Modules to switch optional features on or off, with always-on core areas.
* Accessibility pass: keyboard-operable Kanban, tables, and dialogs; focus trap and Escape on slide-overs; visible focus rings; reduced-motion support.
* Clean uninstall: drops all custom tables, options, per-user meta, and granted capabilities.

== Upgrade Notice ==

= 1.2.0 =
Pipeline tabs, new and editable pipelines and stages, moving deals between pipelines, and dashboard totals across all pipelines. Creating a pipeline through the REST API now needs administrator rights.

= 1.1.1 =
Fixes lost leads right after updating to 1.1.0: the database update now runs on the first request, not only in wp-admin.

= 1.1.0 =
Contacts without email, activity logging, contact merge, import into custom fields, and a funnel report. The update changes the database, so back up your site first.

= 1.0.0 =
Initial release of RayEtun CRM.
