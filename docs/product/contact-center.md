# Customer Success Contact Center

Open **Contact Center** from the staff navigation at `/admin/customer-care/contact-center`. Active Customer Success staff and administrators can access it. The existing admin text log and CRM workspaces retain their own permissions.

## Work a conversation

- Search stored texts by phone number, contact name, or words in any message. Each result shows the latest text. An open conversation stays selected when the inbox is filtered or sorted again so drafts keep their original recipient.
- Select a name to open the linked record in a new tab. Clients open in the Customer Success customer view. Staff without CRM access get a read-only lead or caregiver card scoped to contacts with SMS history.
- Use **Tag contact** or **Edit contact** to name a number, choose a type, or link a matching record. Shared numbers show the possible matches. Verify the sender before disclosing information. Tags apply across LoLo lines and leave user and lead records unchanged. **Use automatic matching** removes a saved choice.
- Review the recipient and LoLo line before sending. The paperclip accepts photos and PDFs. Only the configured texting line can send replies. If delivery is awaiting confirmation, wait for the status to update before retrying.
- Incoming texts appear in **Needs reply** until someone selects **Mark resolved**. This includes historical conversations with incoming texts and no recorded resolution. Reading and replying both leave the status unchanged. New incoming texts reopen a resolved conversation. **Mark needs reply** also returns a conversation to the shared queue.

## Release and verification

The additive migration `2026_12_18_190000_create_contact_center_tables.php` creates the shared tags and thread state. It does not import provider history or rewrite existing messages. The inbox uses the application's stored one-to-one SMS/MMS history, grouped by the LoLo line and external phone number. It requires a database with window functions such as MySQL 8 or current SQLite.

The browser suite uses isolated SQLite files and simulated sending. With the app assets built, run `npx.cmd playwright test --config playwright.contact-center.config.ts` on Windows. The focused feature suites are `ContactCenterTest`, `ContactCenterReplyTest`, `ContactResolverTest` and `ThreadHistoryTest` under `tests/Feature/CustomerCare`.
